<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceCheckerInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobLease;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The part of {@see GcCommand} that deletes shared blobs the ledger holds
 * unreferenced.
 *
 * @internal
 */
final readonly class BlobCollection
{
    public function __construct(
        private ClockInterface $clock,
        private ?BlobLedgerInterface $ledger,
        private ?ReferenceCheckerInterface $references,
        private DateInterval $leaseTtl,
        private DateInterval $gracePeriod,
        private GcLookups $lookups,
    ) {}

    /**
     * @return array{collected: int|null, unpurged: int} `collected` is null when nothing was
     *         counted, which is not the same claim as zero: a dry run cannot know how many
     *         blobs are collectable without claiming them. `unpurged` of them are still in
     *         the quarantine because the store failed.
     */
    public function collect(SymfonyStyle $io, bool $apply, int $limit): array
    {
        if (!$this->ledger instanceof BlobLedgerInterface) {
            $io->text('No blob ledger is bound, so there are no shared blobs to collect.');

            return ['collected' => null, 'unpurged' => 0];
        }

        if (!$apply) {
            // Nothing here runs under a dry run, sweeping included. The sweep
            // writes: it deletes reservation rows and schedules what they held
            // with a fresh grace period, so a dry run would postpone by an hour
            // exactly the blobs the operator is about to collect for real.
            // Claiming writes too, and would take a lease nobody releases.
            $io->text('Dry run: blobs are neither swept nor claimed, so none can be counted here.');

            return ['collected' => null, 'unpurged' => 0];
        }

        $now = $this->clock->now();

        // Abandoned writer claims first: a blob still holding one is invisible
        // to the collection pass, so skipping this leaks every crashed upload.
        $swept = $this->ledger->expireReservations($now, $now->add($this->gracePeriod));
        if ($swept !== 0) {
            $io->text(sprintf('Swept %d expired reservation%s.', $swept, $swept === 1 ? '' : 's'));
        }

        $collected = 0;
        $unpurged = 0;
        $attempts = 0;

        // Bounded by attempts, not by successes. A store that is down makes
        // every delete fail, and counting only successes turned `--limit=10`
        // into a claim-and-abandon round trip for every collectable blob in
        // the ledger.
        while ($attempts < $limit) {
            $attempts++;
            $lease = $this->ledger->claimForDeletion($this->clock->now(), $this->clock->now()->add($this->leaseTtl));
            if (!$lease instanceof BlobLease) {
                break;
            }

            $store = $this->lookups->storeFor($lease->blob->storeName);
            if (!$store instanceof MaintenanceStoreInterface) {
                $this->ledger->abandonDeletion($lease, $this->clock->now()->add($this->gracePeriod));
                $this->lookups->warnOnce($io, $lease->blob->storeName, 'cannot-collect', sprintf(
                    'Store "%s" cannot delete objects (%s is not implemented or is not configured), so its '
                    . 'blobs cannot be collected.',
                    $lease->blob->storeName,
                    MaintenanceStoreInterface::class,
                ));

                // Not `break`: blobs belonging to other, perfectly collectable
                // stores are still waiting, and one unusable store must not
                // stop the pass for all of them.
                continue;
            }

            // A lease with little time left is likely to be stolen before the
            // commit below; giving it back now is cheaper than quarantining and
            // restoring. Correctness no longer depends on this check.
            $now = $this->clock->now();
            if (!$this->leaseIsFresh($lease, $now)) {
                $this->ledger->abandonDeletion($lease, $now);
                $io->warning(sprintf(
                    'Skipped "%s": less than half of its lease was left before the delete, so another collector may '
                    . 'already have taken it over. It stays queued.',
                    $lease->blob->key(),
                ));

                continue;
            }

            // No row references the blob, but the application may: a URL put
            // back into a text since the row was released.
            if ($this->lookups->referencedByApplication($lease->blob->storeName, [$lease->blob->object]) !== []) {
                $this->ledger->abandonDeletion($lease, $now->add($this->gracePeriod));
                $io->warning(sprintf(
                    'Kept "%s": the application references it although no file row does. Adopt it into a row.',
                    $lease->blob->key(),
                ));

                continue;
            }

            try {
                $entry = $store->quarantine($store->layout()->deletion($lease->blob->object), $now);
            } catch (StoreException|\InvalidArgumentException $e) {
                // Back to the queue with a delay rather than dropped: the store
                // being briefly unavailable is not a reason to leak the object.
                // A key the layout refuses (review 1.0 A1/C22: a flat key under
                // DirectoryLayout) is kept the same way, never deleted with its
                // fan-out neighbours.
                $this->ledger->abandonDeletion($lease, $this->clock->now()->add($this->gracePeriod));
                $io->warning(sprintf('Could not delete "%s": %s', $lease->blob->key(), $e->getMessage()));

                continue;
            }

            // The point of no return, and only if nothing referenced the blob in
            // the meantime and the lease is still ours. Refused: the bytes go
            // back, and a writer's re-publication of them is kept.
            if (!$this->ledger->completeDeletion($lease)) {
                if ($entry instanceof QuarantinedObject) {
                    try {
                        $store->restore($entry);
                    } catch (StoreException $e) {
                        // The ledger still knows the blob, so the next run's
                        // quarantine sweep restores it (review 1.0 B7).
                        $io->warning(sprintf(
                            'Could not restore "%s"; the next run restores it: %s',
                            $lease->blob->key(),
                            $e->getMessage(),
                        ));
                    }
                }

                continue;
            }

            $collected++;

            // Where the application owns references, a row released by a
            // checker that was wrong is the mistake the retention exists for,
            // and a blob is where such a row's bytes end up. The entry stays:
            // the quarantine sweep restores it as soon as it is referenced
            // again and purges it once the retention has passed.
            if ($this->references instanceof ReferenceCheckerInterface) {
                continue;
            }

            if ($entry instanceof QuarantinedObject) {
                try {
                    $store->purge($entry);
                } catch (StoreException $e) {
                    // Committed; the quarantine sweep purges it after the retention.
                    $unpurged++;
                    $io->warning(sprintf('Could not purge "%s": %s', $lease->blob->key(), $e->getMessage()));
                }
            }
        }

        return ['collected' => $collected, 'unpurged' => $unpurged];
    }

    /**
     * Whether at least half of the lease's time to live is still ahead. The
     * half is measured against {@see self::$leaseTtl} through a reference date,
     * so a calendar interval such as `P1D` converts like a fixed one.
     */
    private function leaseIsFresh(BlobLease $lease, DateTimeImmutable $now): bool
    {
        $reference = new DateTimeImmutable('@0');
        $halfTtl = intdiv($reference->add($this->leaseTtl)->getTimestamp() - $reference->getTimestamp(), 2);

        return $lease->expiresAt->getTimestamp() - $now->getTimestamp() >= $halfTtl;
    }
}
