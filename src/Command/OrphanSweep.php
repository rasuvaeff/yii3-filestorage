<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\AbandonedPartialsInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectLayoutInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoredObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The part of {@see GcCommand} that looks for objects without a metadata row,
 * and for what crashed writes left.
 *
 * @internal
 */
final readonly class OrphanSweep
{
    public function __construct(
        private StoreRegistry $stores,
        private MaintenanceRepositoryInterface $repository,
        private ClockInterface $clock,
        private GcLookups $lookups,
    ) {}

    /**
     * An object is an orphan when *no* row anywhere points at it. The rows come
     * from a scoped repository and the objects from an unscoped physical
     * listing, so under tenancy the sweep compares one tenant's rows against
     * every tenant's bytes — and deletes the difference. There is no scope value
     * that fixes it: no single tenant's view can prove an object unreferenced.
     *
     * @param non-empty-string|null $storeName
     * @param non-empty-string|null $after
     *
     * @return array{found: int, tooNew: int, undated: int, scanned: int, nextCursor: array{store: string, after: string}|null, skipped: bool, partials: int}
     */
    public function sweep(
        SymfonyStyle $io,
        bool $apply,
        int $limit,
        ?string $storeName,
        ?string $after,
        int $maxScan,
        DateInterval $minAge,
    ): array {
        // Without --store, every configured store. Walking only the default one
        // and reporting a total would say "no orphans" about stores nobody
        // looked at.
        $names = $storeName === null ? $this->stores->names() : [$storeName];
        if ($limit <= 0) {
            // Nothing was examined: reporting "0 orphans" would claim a
            // result nobody looked for (review 1.0 C14).
            return [
                'found' => 0,
                'tooNew' => 0,
                'undated' => 0,
                'scanned' => 0,
                'nextCursor' => $storeName !== null && $after !== null ? ['store' => $storeName, 'after' => $after] : null,
                'skipped' => true,
                'partials' => 0,
            ];
        }

        $result = ['found' => 0, 'tooNew' => 0, 'undated' => 0, 'scanned' => 0, 'nextCursor' => null];

        foreach ($names as $name) {
            $result = $this->sweepStore($io, $apply, $limit, $name, $after, $maxScan, $minAge, $result);
            $after = null;
            if ($result['nextCursor'] !== null) {
                break;
            }
        }

        $partials = $result['nextCursor'] === null && $result['found'] < $limit
            ? $this->sweepPartials($io, $apply, max(1, $limit - $result['found']), $names, $minAge)
            : 0;

        return $result + ['skipped' => false, 'partials' => $partials];
    }

    /**
     * What crashed writes left: `.part` files no write has touched for
     * `--min-age` (review 1.0 pass 2, maintenance N4). Once the walk of
     * objects is complete, and inside what is left of `--limit`.
     *
     * @param list<non-empty-string> $names
     * @param int<1, max> $limit
     */
    private function sweepPartials(SymfonyStyle $io, bool $apply, int $limit, array $names, DateInterval $minAge): int
    {
        $removed = 0;
        foreach ($names as $name) {
            $store = $this->lookups->storeFor($name);
            if (!$store instanceof AbandonedPartialsInterface || $removed >= $limit) {
                continue;
            }

            try {
                $paths = $store->sweepAbandonedPartials($this->clock->now()->sub($minAge), $apply, max(1, $limit - $removed));
            } catch (StoreException $e) {
                $io->warning(sprintf('Could not remove abandoned partial writes of store "%s": %s', $name, $e->getMessage()));

                continue;
            }

            foreach ($paths as $path) {
                $io->text(sprintf('  %s abandoned partial write %s', $apply ? 'removing' : 'would remove', $path));
            }
            $removed += \count($paths);
        }

        return $removed;
    }

    /**
     * @param non-empty-string $storeName
     * @param non-empty-string|null $after
     * @param array{found: int, tooNew: int, undated: int, scanned: int, nextCursor: array{store: string, after: string}|null} $result
     *
     * @return array{found: int, tooNew: int, undated: int, scanned: int, nextCursor: array{store: string, after: string}|null}
     */
    private function sweepStore(
        SymfonyStyle $io,
        bool $apply,
        int $limit,
        string $storeName,
        ?string $after,
        int $maxScan,
        DateInterval $minAge,
        array $result,
    ): array {
        $store = $this->stores->get($storeName);
        if (!$store instanceof MaintenanceStoreInterface) {
            $io->warning(sprintf('Store "%s" cannot be walked, so its orphans cannot be found.', $store->name()));

            return $result;
        }

        $io->text(sprintf('Walking store "%s".', $store->name()));
        $layout = $store->layout();

        while (true) {
            if ($result['found'] >= $limit || ($maxScan > 0 && $result['scanned'] >= $maxScan)) {
                if ($after !== null) {
                    $result['nextCursor'] = ['store' => $storeName, 'after' => $after];
                }

                return $result;
            }

            $size = $maxScan > 0 ? max(1, min(GcLookups::PAGE, $maxScan - $result['scanned'])) : GcLookups::PAGE;
            /** @var list<StoredObject> $page */
            $page = iterator_to_array($store->objects($after, $size), preserve_keys: false);
            if ($page === []) {
                return $result;
            }

            // After the listing, never before it: a row saved for an object of
            // this page is visible here unless it was saved after this moment,
            // and then the object is younger than the cutoff below.
            $checkedAt = $this->clock->now();
            $cutoff = $checkedAt->sub($minAge);
            $owners = $this->referencedOwners($storeName, $layout, $page);

            /** @var array<string, StoredObject> $candidates */
            $candidates = [];
            foreach ($page as $object) {
                if (
                    !isset($owners[$layout->ownerOf($object->id)])
                    && $object->lastModified instanceof DateTimeImmutable
                    && $object->lastModified < $cutoff
                    && !$this->lookups->ledgerKnows($storeName, $object->id->relativePath)
                ) {
                    $candidates[$object->id->relativePath] = $object;
                }
            }

            $kept = $candidates === [] ? [] : $this->lookups->referencedByApplication(
                $storeName,
                array_values(array_map(static fn(StoredObject $o): StoredObjectId => $o->id, $candidates)),
            );

            foreach ($page as $object) {
                $path = $object->id->relativePath;
                $after = $path;
                $result['scanned']++;

                if (!isset($candidates[$path]) || isset($kept[$path])) {
                    $unowned = !isset($owners[$layout->ownerOf($object->id)]) && !isset($kept[$path]);
                    if ($unowned && !$object->lastModified instanceof DateTimeImmutable) {
                        $result['undated']++;
                    } elseif ($unowned && $object->lastModified >= $cutoff) {
                        $result['tooNew']++;
                    }
                } else {
                    $result['found']++;
                    $io->text(sprintf('  %s %s', $apply ? 'deleting' : 'would delete', $path));
                    if ($apply) {
                        $this->quarantineOrphan($io, $store, $object->id, $checkedAt);
                    }
                }

                if ($result['found'] >= $limit || ($maxScan > 0 && $result['scanned'] >= $maxScan)) {
                    break;
                }
            }
        }
    }

    /**
     * @param non-empty-string $storeName
     * @param non-empty-list<StoredObject> $page
     *
     * @return array<string, true> Owner keys some row of this store has.
     */
    private function referencedOwners(string $storeName, ObjectLayoutInterface $layout, array $page): array
    {
        $directories = array_values(array_unique(array_map(
            static fn(StoredObject $object): string => $object->id->directory(),
            $page,
        )));

        $owners = [];
        foreach ($this->repository->referencedPaths($storeName, $directories) as $path) {
            $owners[$layout->ownerOf(new StoredObjectId($path))] = true;
        }

        return $owners;
    }

    private function quarantineOrphan(
        SymfonyStyle $io,
        MaintenanceStoreInterface $store,
        StoredObjectId $object,
        DateTimeImmutable $now,
    ): void {
        try {
            $store->quarantine(ObjectSet::tree($object), $now);
        } catch (StoreException $e) {
            // One permission-denied object must not end the sweep and lose the
            // counts already accumulated — the blob path takes the same care.
            $io->warning(sprintf('Could not delete "%s": %s', $object->relativePath, $e->getMessage()));
        }
    }
}
