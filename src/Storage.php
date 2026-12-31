<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\Exception\AddException;
use Rasuvaeff\Yii3Filestorage\Exception\ContentTooLargeException;
use Rasuvaeff\Yii3Filestorage\Exception\FileNotRemovedException;
use Rasuvaeff\Yii3Filestorage\Exception\RemoveException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadFailedException;
use Rasuvaeff\Yii3Filestorage\Id\IdGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Mime\MimeTypeDetectorInterface;
use Rasuvaeff\Yii3Filestorage\Path\PathGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Repository\RepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobId;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobRecord;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Store\StoreUrlProviderInterface;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlAwareStorageInterface;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlGeneratorInterface;
use RuntimeException;
use Throwable;

/**
 * The non-sharing implementation: every successful `add()` owns one unique object.
 *
 * That is what makes the failure handling here simple enough to be correct. A
 * failed metadata save may delete the object it just wrote, because no other
 * row can possibly point at it. Content-addressed sharing has a different
 * lifecycle — references, reservations, leased collection — and lives in
 * `rasuvaeff/yii3-filestorage-db` rather than being switched on by a flag here.
 *
 * @api
 */
final readonly class Storage implements ProxyUrlAwareStorageInterface
{
    private const string NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';
    private const int CHUNK = 262_144;

    /** Stands in for the store's answer while the caller's fields are validated. */
    private const string DRAFT_PATH = 'pending';

    /** @var non-empty-string */
    private string $defaultGroup;

    /**
     * @param int $maxInlineBytes Cap for {@see self::content()}. Must not be negative.
     * @param int $integrityHashMaxBytes Opt-in: 0 leaves `contentHash` null.
     *        A hash costs a second full read of every upload, so it is not
     *        charged to consumers that do not need one. It is computed in its
     *        own pass *before* the copy: a source that changes in between — a
     *        `fromPath()` file still being written — stores bytes the hash
     *        does not describe, which `filestorage:verify --deep` later reports
     *        as corruption. Hand over sources that are complete.
     * @param ProxyUrlGeneratorInterface|null $proxyUrls Supplied by
     *        `rasuvaeff/yii3-filestorage-web`; null when no proxy route exists.
     * @param BlobLedgerInterface|null $ledger Bound where deduplication is installed. With it,
     *        {@see remove()} refuses a file whose bytes the ledger shares between rows: this
     *        facade deletes the object outright, and only the deduplicating storage knows
     *        how to give up one reference.
     */
    public function __construct(
        private StoreRegistry $stores,
        private RepositoryInterface $repository,
        private PathGeneratorInterface $pathGenerator,
        private MimeTypeDetectorInterface $mimeTypeDetector,
        private IdGeneratorInterface $idGenerator,
        private PolicyRegistry $policies,
        private DeliveryPolicyRegistry $deliveryPolicies,
        private ClockInterface $clock,
        private DateInterval $defaultUrlTtl,
        string $defaultGroup = 'common',
        private int $maxInlineBytes = 8_388_608,
        private int $integrityHashMaxBytes = 0,
        private ?ProxyUrlGeneratorInterface $proxyUrls = null,
        private ?BlobLedgerInterface $ledger = null,
    ) {
        if ($defaultGroup === '' || preg_match(self::NAME_PATTERN, $defaultGroup) !== 1) {
            throw new InvalidArgumentException("Invalid default group \"{$defaultGroup}\"");
        }
        if ($maxInlineBytes < 0) {
            throw new InvalidArgumentException('maxInlineBytes must not be negative');
        }
        if ($integrityHashMaxBytes < 0) {
            throw new InvalidArgumentException('integrityHashMaxBytes must not be negative');
        }

        $this->defaultGroup = $defaultGroup;
    }

    /**
     * The same facade minting proxy URLs through another generator. The
     * shared one reads the tenant from the current request; a URL minted
     * outside it — a queue job, a mail — needs one pinned to the tenant the
     * file belongs to, e.g. `-web`'s `HmacProxyUrlGenerator::forScope()`
     * (review 1.0 pass 2, flysystem-web-images N10). Null leaves the facade
     * with no proxy route. Everything else — stores, repository, policies —
     * is shared with this instance.
     */
    #[Override]
    public function withProxyUrls(?ProxyUrlGeneratorInterface $proxyUrls): self
    {
        return new self(
            stores: $this->stores,
            repository: $this->repository,
            pathGenerator: $this->pathGenerator,
            mimeTypeDetector: $this->mimeTypeDetector,
            idGenerator: $this->idGenerator,
            policies: $this->policies,
            deliveryPolicies: $this->deliveryPolicies,
            clock: $this->clock,
            defaultUrlTtl: $this->defaultUrlTtl,
            defaultGroup: $this->defaultGroup,
            maxInlineBytes: $this->maxInlineBytes,
            integrityHashMaxBytes: $this->integrityHashMaxBytes,
            proxyUrls: $proxyUrls,
            ledger: $this->ledger,
        );
    }

    #[Override]
    public function add(
        Upload $upload,
        ?string $groupName = null,
        ?string $storeName = null,
        ?string $description = null,
        array $metadata = [],
    ): File {
        $groupName ??= $this->defaultGroup;
        if (preg_match(self::NAME_PATTERN, $groupName) !== 1) {
            throw new InvalidArgumentException("Invalid group name \"{$groupName}\"");
        }

        $store = $this->stores->get($storeName);
        $policy = $this->policies->for($groupName);
        $mimeType = $this->mimeTypeDetector->detect($upload);

        // Everything knowable without touching the store is checked first, so a
        // rejected upload writes nothing at all: the policy, then every field
        // the caller supplied — metadata, description, the client's name —
        // together with the id and the clock, by building the row with a
        // placeholder path before the write (review 1.0 A2). Only what the
        // store answers is left to validate afterwards.
        $policy->assertAcceptable($upload, $mimeType);

        $contentHash = $this->hashWithinLimit($upload);

        $draft = File::create(
            id: $this->idGenerator->generate(),
            storeName: $store->name(),
            groupName: $groupName,
            relativePath: self::DRAFT_PATH,
            originalName: $upload->originalName,
            size: 0,
            createdAt: $this->clock->now(),
            mimeType: $mimeType,
            description: $description,
            contentHash: $contentHash,
            metadata: $metadata,
        );

        $result = $store->write(
            upload: $upload,
            groupName: $groupName,
            pathGenerator: $this->pathGenerator,
            mediaType: $mimeType,
            maxBytes: $policy->maxBytes,
        );

        try {
            $file = File::create(
                id: $draft->id,
                storeName: $draft->storeName,
                groupName: $draft->groupName,
                relativePath: $result->relativePath,
                originalName: $draft->originalName,
                size: $result->size,
                createdAt: $draft->createdAt,
                externalId: $result->externalId,
                mimeType: $draft->mimeType,
                description: $draft->description,
                contentHash: $draft->contentHash,
                metadata: $draft->metadata,
            );
        } catch (InvalidArgumentException $e) {
            // Without a valid File there is nothing to hand delete(): the
            // object stays for `filestorage:gc`, and the caller still gets the
            // exception add() promises.
            throw new AddException(
                "Store \"{$draft->storeName}\" returned a result that is not a valid file "
                . "(\"{$result->relativePath}\"); the written object is left for filestorage:gc",
                0,
                $e,
            );
        }

        try {
            $this->repository->save($file);
        } catch (Throwable $e) {
            $this->undoAdd($store, $file);

            throw new AddException(
                "Failed to persist metadata for \"{$file->relativePath}\" in store \"{$file->storeName}\"",
                0,
                $e,
            );
        }

        return $file;
    }

    #[Override]
    public function find(string $id): ?File
    {
        return $this->repository->find($id);
    }

    #[Override]
    public function remove(string $id): bool
    {
        try {
            $file = $this->repository->find($id);
            if (!$file instanceof \Rasuvaeff\Yii3Filestorage\File) {
                return false;
            }

            $shared = $this->ledger?->find(BlobId::create($file->storeName, $file->relativePath));
        } catch (Throwable $e) {
            throw new FileNotRemovedException("File \"{$id}\" could not be looked up, nothing was removed", 0, $e);
        }

        // Before anything is deleted: a path the ledger knows is a blob other
        // rows may point at, and deleting it here would leave them with
        // nothing behind them.
        if ($shared instanceof BlobRecord) {
            throw new FileNotRemovedException(
                "File \"{$id}\" shares its bytes with other files through the blob ledger. Remove it through the "
                . 'deduplicating storage bound to ' . StorageInterface::class . ', which releases one reference; this '
                . 'facade would delete the bytes of every file that shares them',
            );
        }

        // Metadata goes first: the recoverable failure is an unreferenced
        // object, not a row promising bytes that are already gone.
        try {
            $deleted = $this->repository->delete($id);
        } catch (Throwable $e) {
            throw $this->failedRowDeletion($file, $e);
        }

        if (!$deleted) {
            return false;
        }

        try {
            $this->stores->get($file->storeName)->delete($file);
        } catch (Throwable $e) {
            throw new RemoveException(
                "Removed metadata for \"{$id}\" but could not delete \"{$file->relativePath}\" "
                . "from store \"{$file->storeName}\"; it is now an orphan for filestorage:gc",
                0,
                $e,
            );
        }

        return true;
    }

    #[Override]
    public function exists(File $file): bool
    {
        return $this->stores->get($file->storeName)->exists($file);
    }

    #[Override]
    public function url(File $file): ?string
    {
        $store = $this->stores->get($file->storeName);

        return $store instanceof StoreUrlProviderInterface ? $store->publicUrl($file) : null;
    }

    #[Override]
    public function temporaryUrl(File $file, DateTimeImmutable $expiresAt): ?string
    {
        $store = $this->stores->get($file->storeName);

        return $store instanceof StoreUrlProviderInterface
            ? $store->temporaryUrl(
                file: $file,
                expiresAt: $expiresAt,
                options: $this->deliveryPolicies->optionsFor($file),
            )
            : null;
    }

    #[Override]
    public function urlFor(File $file, ?DateTimeImmutable $expiresAt = null): ?string
    {
        $expiresAt ??= $this->clock->now()->add($this->defaultUrlTtl);

        if ($this->deliveryPolicies->for($file->groupName)->allowDirectPublicUrl) {
            $public = $this->url($file);
            if ($public !== null) {
                return $public;
            }
        }

        return $this->temporaryUrl($file, $expiresAt) ?? $this->proxyUrls?->url($file, $expiresAt);
    }

    #[Override]
    public function stream(File $file): ?StreamInterface
    {
        return $this->stores->get($file->storeName)->stream($file);
    }

    #[Override]
    public function content(File $file): ?string
    {
        $stream = $this->stream($file);
        if (!$stream instanceof \Psr\Http\Message\StreamInterface) {
            return null;
        }

        // The persisted size is a hint, not the boundary: an object can be
        // corrupted or replaced outside this package, so the cap is enforced
        // against what the stream actually produces. getContents() is never
        // called — it has no upper bound by definition.
        $contents = '';
        while (!$stream->eof()) {
            $chunk = $stream->read(self::CHUNK);
            if ($chunk === '') {
                if ($stream->eof()) {
                    break;
                }

                throw new StoreException("Could not read file \"{$file->id}\" before EOF");
            }

            $contents .= $chunk;
            if (\strlen($contents) > $this->maxInlineBytes) {
                throw new ContentTooLargeException(
                    "\"{$file->id}\" exceeds the {$this->maxInlineBytes} byte inline cap; use stream() instead",
                );
            }
        }

        return $contents;
    }

    /**
     * @return non-empty-string|null Null when hashing is off or the stream
     *         crossed the limit, in which case the file is simply stored unhashed.
     */
    private function hashWithinLimit(Upload $upload): ?string
    {
        if ($this->integrityHashMaxBytes <= 0) {
            return null;
        }

        try {
            return $this->hash($upload);
        } catch (UploadFailedException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new UploadFailedException('Could not hash upload: the stream cannot be read', 0, $e);
        }
    }

    /**
     * @return non-empty-string|null
     *
     * @throws RuntimeException When the stream does.
     */
    private function hash(Upload $upload): ?string
    {
        $stream = $upload->stream();
        $context = hash_init('sha256');
        $read = 0;

        while (!$stream->eof()) {
            $chunk = $stream->read(self::CHUNK);
            if ($chunk === '') {
                if ($stream->eof()) {
                    break;
                }

                throw new UploadFailedException('Could not hash upload: the stream returned no bytes before EOF');
            }

            $read += \strlen($chunk);
            if ($read > $this->integrityHashMaxBytes) {
                $stream->rewind();

                return null;
            }

            hash_update($context, $chunk);
        }

        $stream->rewind();

        return hash_final($context);
    }

    /**
     * A failed save may have saved the row: a connection can drop after the
     * commit. The row goes first, and the object only when no row points at
     * it: an orphan is reclaimed by `filestorage:gc`, a row without its bytes
     * by nothing. A row of the same id with another path is somebody else's.
     */
    private function undoAdd(StoreInterface $store, File $file): void
    {
        try {
            $row = $this->repository->find($file->id);
            if ($row?->storeName === $file->storeName && $row->relativePath === $file->relativePath) {
                $this->repository->delete($file->id);
            }

            $store->delete($file);
        } catch (Throwable) {
            // The caller is already being handed the original failure.
        }
    }

    /**
     * The deletion of the row may have happened although it failed, so the
     * row itself tells which of the two outcomes this is. When it cannot be
     * read either, nobody knows, and the failure is passed on as it is.
     */
    private function failedRowDeletion(File $file, Throwable $failure): Throwable
    {
        try {
            $row = $this->repository->find($file->id);
        } catch (Throwable) {
            return $failure;
        }

        return $row instanceof File
            ? new FileNotRemovedException("Could not remove metadata for \"{$file->id}\", nothing was removed", 0, $failure)
            : new RemoveException(
                "Removed metadata for \"{$file->id}\", but the repository failed after it: \"{$file->relativePath}\" "
                . "in store \"{$file->storeName}\" is now an orphan for filestorage:gc",
                0,
                $failure,
            );
    }
}
