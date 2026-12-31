<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceCheckerInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobRecord;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * What every part of {@see GcCommand} asks: the stores, the ledger, the
 * application's own references. One instance per run, because it remembers
 * which warnings the run has printed.
 *
 * @internal
 */
final class GcLookups
{
    public const int PAGE = 500;

    /** @var array<string, true> Store and warning kind pairs already reported in this run. */
    private array $warned = [];

    public function __construct(
        private readonly StoreRegistry $stores,
        private readonly ?BlobLedgerInterface $ledger,
        private readonly ?ReferenceCheckerInterface $references,
    ) {}

    /**
     * A blob or a row can name a store configuration no longer has.
     *
     * @param non-empty-string $storeName
     */
    public function storeFor(string $storeName): ?StoreInterface
    {
        try {
            return $this->stores->get($storeName);
        } catch (InvalidConfigException) {
            return null;
        }
    }

    /**
     * Whether the blob ledger has anything to say about these bytes, in any
     * state. Only asked about objects that already look unreferenced, so the
     * per-object lookup costs a query for the candidates rather than for the
     * whole store.
     */
    public function ledgerKnows(string $storeName, string $relativePath): bool
    {
        return $this->ledgerRecord($storeName, $relativePath) instanceof BlobRecord;
    }

    /**
     * @param non-empty-string $storeName
     * @param list<StoredObjectId> $objects
     *
     * @return array<string, true> Paths the application still references.
     */
    public function referencedByApplication(string $storeName, array $objects): array
    {
        if (!$this->references instanceof ReferenceCheckerInterface || $objects === []) {
            return [];
        }

        // In path order, whatever order the caller collected them in: entries
        // of one quarantine page may come from several processes (review 1.0
        // pass 2, N5).
        usort($objects, static fn(StoredObjectId $a, StoredObjectId $b): int => strcmp($a->relativePath, $b->relativePath));

        $referenced = [];
        foreach ($this->references->referenced($storeName, $objects) as $object) {
            $referenced[$object->relativePath] = true;
        }

        return $referenced;
    }

    /**
     * Once per store *and kind*: a first warning of one sort must not hide a
     * later one of another for the same store (review 1.0 C17).
     */
    public function warnOnce(SymfonyStyle $io, string $storeName, string $kind, string $message): void
    {
        $key = $storeName . "\0" . $kind;
        if (!isset($this->warned[$key])) {
            $this->warned[$key] = true;
            $io->warning($message);
        }
    }

    private function ledgerRecord(string $storeName, string $relativePath): ?BlobRecord
    {
        if (!$this->ledger instanceof BlobLedgerInterface) {
            return null;
        }

        try {
            return $this->ledger->find(BlobId::create($storeName, $relativePath));
        } catch (\InvalidArgumentException) {
            // Not a content-addressed path at all, so the ledger could never
            // own it.
            return null;
        }
    }
}
