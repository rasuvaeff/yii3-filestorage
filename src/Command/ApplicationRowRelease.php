<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use DateInterval;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceAuthority;
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceCheckerInterface;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The part of {@see GcCommand} that releases rows of application-owned groups.
 *
 * @internal
 */
final readonly class ApplicationRowRelease
{
    public function __construct(
        private MaintenanceRepositoryInterface $repository,
        private ClockInterface $clock,
        private ?BlobLedgerInterface $ledger,
        private ?ReferenceCheckerInterface $references,
        private ?PolicyRegistry $policies,
        private DateInterval $gracePeriod,
        private GcLookups $lookups,
    ) {}

    /**
     * Releases rows of application-owned groups that the application no longer
     * references and that are older than `$minAge`.
     *
     * @return int|null Null when no checker or no policy registry is bound.
     */
    public function release(SymfonyStyle $io, bool $apply, int $limit, DateInterval $minAge): ?int
    {
        if (!$this->references instanceof ReferenceCheckerInterface || !$this->policies instanceof PolicyRegistry) {
            return null;
        }

        $released = 0;
        $after = null;
        $groups = $this->policies->applicationOwnedGroups();
        if ($groups === []) {
            return 0;
        }

        while ($released < $limit) {
            $page = iterator_to_array($this->repository->files($after, GcLookups::PAGE, $groups), preserve_keys: false);
            if ($page === []) {
                break;
            }

            $cutoff = $this->clock->now()->sub($minAge);

            /** @var array<non-empty-string, list<File>> $candidates */
            $candidates = [];
            foreach ($page as $file) {
                $after = $file->id;
                if (
                    $this->policies->for($file->groupName)->referencesOwnedBy === ReferenceAuthority::Application
                    && $file->createdAt < $cutoff
                ) {
                    $candidates[$file->storeName][] = $file;
                }
            }

            foreach ($candidates as $storeName => $files) {
                $referenced = $this->lookups->referencedByApplication($storeName, array_map(
                    static fn(File $file): StoredObjectId => new StoredObjectId($file->relativePath),
                    $files,
                ));

                foreach ($files as $file) {
                    if (isset($referenced[$file->relativePath])) {
                        continue;
                    }

                    $io->text(sprintf('  %s %s (%s)', $apply ? 'releasing' : 'would release', $file->id, $file->relativePath));
                    // Counted only when it happened (review 1.0 C16): a row
                    // left in place must not spend --limit or inflate the report.
                    if (!$apply || $this->releaseRow($io, $file)) {
                        $released++;
                    }

                    if ($released >= $limit) {
                        return $released;
                    }
                }
            }
        }

        return $released;
    }

    /**
     * A shared blob is the ledger's to schedule. A unique object goes to the
     * quarantine *before* its row is removed, and comes back if removing the
     * row fails: a row must never point at bytes the retention will purge.
     *
     * @return bool Whether the row was released.
     */
    private function releaseRow(SymfonyStyle $io, File $file): bool
    {
        $now = $this->clock->now();
        if ($this->ledger instanceof BlobLedgerInterface && $this->lookups->ledgerKnows($file->storeName, $file->relativePath)) {
            $this->ledger->releaseFile($file->id, $now->add($this->gracePeriod));

            return true;
        }

        $store = $this->lookups->storeFor($file->storeName);
        if (!$store instanceof MaintenanceStoreInterface) {
            $this->lookups->warnOnce($io, $file->storeName, 'cannot-release', sprintf(
                'Store "%s" cannot quarantine objects (%s is not implemented or is not configured), so its rows are '
                . 'not released.',
                $file->storeName,
                MaintenanceStoreInterface::class,
            ));

            return false;
        }

        try {
            $entry = $store->quarantine($store->layout()->deletion(new StoredObjectId($file->relativePath)), $now);
        } catch (StoreException|\InvalidArgumentException $e) {
            // InvalidArgumentException: the row's path does not fit the
            // store's layout (review 1.0 C22) — a configuration mistake, and
            // one row of it must not end the run.
            $io->warning(sprintf('Could not release "%s": %s', $file->id, $e->getMessage()));

            return false;
        }

        try {
            $this->ledger instanceof BlobLedgerInterface
                ? $this->ledger->releaseFile($file->id, $now->add($this->gracePeriod))
                : $this->repository->delete($file->id);
        } catch (\Throwable $e) {
            if ($entry instanceof QuarantinedObject) {
                // The row still points at these bytes, so the next run's
                // quarantine sweep sees the row and restores them even if this
                // fails (review 1.0 B5/B7, pass 2 N1). The original failure is
                // what to report.
                try {
                    $store->restore($entry);
                } catch (StoreException $restore) {
                    $io->warning(sprintf(
                        'Could not restore "%s" after its row failed to release; the next run restores it while the '
                        . 'row still references it: %s',
                        $file->id,
                        $restore->getMessage(),
                    ));
                }
            }

            throw $e;
        }

        return true;
    }
}
