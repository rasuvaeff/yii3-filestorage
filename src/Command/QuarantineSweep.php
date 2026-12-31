<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerBatchLookupInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobRecord;
use Rasuvaeff\Yii3Filestorage\Store\BlobState;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\FileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\PublicFileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectLayoutInterface;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The first job of {@see GcCommand}: settles what earlier runs left in the
 * quarantines of the stores.
 *
 * @internal
 */
final readonly class QuarantineSweep
{
    public function __construct(
        private StoreRegistry $stores,
        private MaintenanceRepositoryInterface $repository,
        private ClockInterface $clock,
        private ?BlobLedgerInterface $ledger,
        private ?FileScopeProviderInterface $scopes,
        private GcLookups $lookups,
    ) {}

    /**
     * Finishes what earlier runs left in the quarantines.
     *
     * An entry the ledger still knows is a blob whose deletion was never
     * committed — its collector crashed or was refused — and goes back, unless
     * another collector holds a live lease on it right now. Every other entry
     * is checked against the rows — matched through the layout, as the orphan
     * sweep matches — and the application's checker: one that something
     * references is restored on this run, whatever its age (review 1.0 B5, and
     * pass 2 N1 — a release interrupted between quarantine and row deletion
     * leaves a live row over quarantined bytes, and waiting for the retention
     * made that file a 404 for a week). An unreferenced entry is purged once it
     * is older than the retention.
     *
     * Under a bound {@see FileScopeProviderInterface} with a current scope the
     * rows are one tenant's: a hit still restores, but a miss proves nothing,
     * so nothing is purged — purge from an entry point that leaves the
     * provider unbound or answers no scope (`-db`'s `globalMaintenanceAccess`).
     *
     * One entry that cannot be restored or purged is counted and skipped; it
     * must not stop the entries after it (review 1.0 B6).
     *
     * A quarantine that cannot be listed is reported by the name of its store:
     * the bytes of a live row may be in it. A store without a quarantine is
     * not one of them, `filestorage:check` tells about it.
     *
     * @return array{counts: array{restored: int, purged: int, kept: int, failed: int}, unlisted: list<non-empty-string>}
     */
    public function sweep(SymfonyStyle $io, bool $apply, DateInterval $retention): array
    {
        $now = $this->clock->now();
        $cutoff = $now->sub($retention);
        $counts = ['restored' => 0, 'purged' => 0, 'kept' => 0, 'failed' => 0];
        $unlisted = [];

        foreach ($this->stores->names() as $name) {
            $store = $this->lookups->storeFor($name);
            if (!$store instanceof MaintenanceStoreInterface) {
                continue;
            }

            $after = null;

            try {
                while (($page = iterator_to_array($store->quarantined($after, GcLookups::PAGE), preserve_keys: false)) !== []) {
                    // One ledger lookup (where the ledger can batch), one row
                    // lookup and one checker call per page, not per entry: an
                    // orphan sweep leaves one entry per object (review 1.0
                    // pass 2, N7).
                    $records = $this->ledgerRecords($name, $page);
                    $decisions = [];
                    $unowned = [];
                    foreach ($page as $entry) {
                        $decisions[$entry->token] = $this->quarantineDecision($entry, $records, $now);
                        if ($decisions[$entry->token] === null) {
                            $unowned[] = $entry;
                        }
                    }
                    $referenced = $this->referencedEntries($name, $store->layout(), $unowned);

                    foreach ($page as $entry) {
                        $after = $entry->token;
                        $referencedAgain = isset($referenced[$entry->token]);
                        $decision = $decisions[$entry->token] ?? match (true) {
                            $referencedAgain => 'restored',
                            $entry->quarantinedAt > $cutoff => 'kept',
                            $this->scopes?->currentScopeId() !== null => $this->keptUnderTenancy($io, $name),
                            default => 'purged',
                        };

                        $this->settleQuarantined($io, $apply, $name, $store, $entry, $decision, $referencedAgain, $counts);
                    }
                }
            } catch (StoreException $e) {
                if (self::hasQuarantine($store)) {
                    $unlisted[] = $name;
                }

                $this->lookups->warnOnce($io, $name, 'quarantine-listing', sprintf(
                    'Quarantine of store "%s" could not be swept: %s',
                    $name,
                    $e->getMessage(),
                ));
            }
        }

        return ['counts' => $counts, 'unlisted' => $unlisted];
    }

    /**
     * The local stores answer {@see MaintenanceStoreInterface::quarantineProblem()}
     * for a quarantine they have and cannot read, too.
     */
    private static function hasQuarantine(MaintenanceStoreInterface $store): bool
    {
        return $store instanceof FileSystemStore || $store instanceof PublicFileSystemStore
            ? $store->quarantinePath() !== null
            : $store->quarantineProblem() === null;
    }

    /**
     * @param non-empty-string $storeName
     *
     * @return 'kept'
     */
    private function keptUnderTenancy(SymfonyStyle $io, string $storeName): string
    {
        $this->lookups->warnOnce($io, $storeName, 'quarantine-tenancy', sprintf(
            'Quarantine entries of store "%s" past the retention are not purged: a FileScopeProviderInterface is '
            . 'bound and answers a scope, so the rows seen here are one tenant\'s and cannot prove an entry '
            . 'unreferenced. Run filestorage:gc from a maintenance entry point that leaves the provider unbound '
            . '(or answering no scope) to purge them.',
            $storeName,
        ));

        return 'kept';
    }

    /**
     * @param non-empty-string $storeName
     * @param 'restored'|'purged'|'kept' $decision
     * @param array{restored: int, purged: int, kept: int, failed: int} $counts
     */
    private function settleQuarantined(
        SymfonyStyle $io,
        bool $apply,
        string $storeName,
        MaintenanceStoreInterface $store,
        QuarantinedObject $entry,
        string $decision,
        bool $referencedAgain,
        array &$counts,
    ): void {
        if ($decision === 'kept') {
            $counts['kept']++;

            return;
        }

        if ($referencedAgain) {
            $io->warning(sprintf(
                'Restoring quarantined "%s" (%s): a row or the application references it again.',
                $entry->objects[0]->relativePath,
                $entry->token,
            ));
        }

        $io->text(sprintf(
            '  %s quarantined %s',
            $apply ? ($decision === 'restored' ? 'restoring' : 'purging') : 'would ' . ($decision === 'restored' ? 'restore' : 'purge'),
            $entry->objects[0]->relativePath,
        ));

        if ($apply) {
            try {
                $decision === 'restored' ? $store->restore($entry) : $store->purge($entry);
            } catch (StoreException $e) {
                $counts['failed']++;
                $io->warning(sprintf(
                    'Could not %s quarantine entry "%s" of store "%s": %s',
                    $decision === 'restored' ? 'restore' : 'purge',
                    $entry->token,
                    $storeName,
                    $e->getMessage(),
                ));

                return;
            }
        }

        $counts[$decision]++;
    }

    /**
     * The entries a row — matched through the layout, as the orphan sweep
     * matches — or the application points at again.
     *
     * Under a tenant-scoped repository the rows are only the current scope's;
     * a hit is still a hit, and {@see self::sweep()} purges nothing.
     *
     * @param non-empty-string $storeName
     * @param list<QuarantinedObject> $entries
     *
     * @return array<string, true> Tokens.
     */
    private function referencedEntries(string $storeName, ObjectLayoutInterface $layout, array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $objects = array_merge(...array_map(static fn(QuarantinedObject $entry): array => $entry->objects, $entries));
        $directories = array_values(array_unique(array_map(
            static fn(StoredObjectId $object): string => $object->directory(),
            $objects,
        )));
        sort($directories, SORT_STRING);

        $owners = [];
        foreach ($this->repository->referencedPaths($storeName, $directories) as $path) {
            $owners[$layout->ownerOf(new StoredObjectId($path))] = true;
        }
        $byApplication = $this->lookups->referencedByApplication($storeName, $objects);

        $referenced = [];
        foreach ($entries as $entry) {
            foreach ($entry->objects as $object) {
                if (isset($owners[$layout->ownerOf($object)]) || isset($byApplication[$object->relativePath])) {
                    $referenced[$entry->token] = true;

                    break;
                }
            }
        }

        return $referenced;
    }

    /**
     * What the ledger says about an entry, or null when it knows none of the
     * entry's objects — then the rows decide.
     *
     * @param array<string, BlobRecord> $records By relative path.
     *
     * @return 'restored'|'kept'|null
     */
    private function quarantineDecision(QuarantinedObject $entry, array $records, DateTimeImmutable $now): ?string
    {
        foreach ($entry->objects as $object) {
            $record = $records[$object->relativePath] ?? null;
            if (!$record instanceof BlobRecord) {
                continue;
            }

            // Another collector between its quarantine and its commit.
            $busy = $record->state === BlobState::Deleting
                && $record->leaseExpiresAt instanceof DateTimeImmutable
                && $record->leaseExpiresAt > $now;

            return $busy ? 'kept' : 'restored';
        }

        return null;
    }

    /**
     * The ledger's records for every object of a page of entries, in one call
     * when the ledger can batch.
     *
     * @param non-empty-string $storeName
     * @param list<QuarantinedObject> $entries
     *
     * @return array<string, BlobRecord> By relative path.
     */
    private function ledgerRecords(string $storeName, array $entries): array
    {
        if (!$this->ledger instanceof BlobLedgerInterface) {
            return [];
        }

        $ids = [];
        foreach ($entries as $entry) {
            foreach ($entry->objects as $object) {
                $ids[$object->relativePath] = BlobId::create($storeName, $object->relativePath);
            }
        }

        $records = [];
        if ($this->ledger instanceof BlobLedgerBatchLookupInterface) {
            $found = $this->ledger->findMany(array_values($ids));
            foreach ($ids as $path => $id) {
                if (isset($found[$id->key()])) {
                    $records[$path] = $found[$id->key()];
                }
            }

            return $records;
        }

        foreach ($ids as $path => $id) {
            $record = $this->ledger->find($id);
            if ($record instanceof BlobRecord) {
                $records[$path] = $record;
            }
        }

        return $records;
    }
}
