<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store\FileSystem;

use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadSizeException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Path\PathGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Store\AbandonedPartialsInterface;
use Rasuvaeff\Yii3Filestorage\Store\ContentAddressableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\DerivativeAwareStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\DerivativeDescriptor;
use Rasuvaeff\Yii3Filestorage\Store\DerivativeObject;
use Rasuvaeff\Yii3Filestorage\Store\Layout\DirectoryLayout;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectLayoutInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\RangeReadableStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreResult;
use Rasuvaeff\Yii3Filestorage\Stream\LimitedStream;
use Rasuvaeff\Yii3Filestorage\Upload;
use RuntimeException;
use Yiisoft\Files\FileHelper;

/**
 * Objects on a local filesystem, private by default.
 *
 * Publishing is atomic: bytes go to a `.part` sibling inside the freshly
 * created key directory and are renamed into place only once the whole copy
 * succeeded, so a reader never sees a half-written file and a crash leaves an
 * orphan nobody references rather than a corrupt object somebody does.
 *
 * Staging inside the destination directory rather than in a shared temporary
 * directory is deliberate: `rename()` is only atomic within one filesystem, a
 * shared staging path is a predictable location a local attacker can aim at,
 * and the key directory here is freshly created under 128 bits of randomness,
 * so nothing can address the `.part` file before it is gone.
 *
 * Every path that is read is resolved with `realpath()` and checked to still be
 * under the root afterwards. A symlink planted inside the tree therefore cannot
 * be used to read `/etc/passwd` through a store operation, even though the
 * relative path itself was already validated.
 *
 * Garbage collection deletes through a quarantine directory: objects are
 * `rename()`d to `<quarantine>/<token>/<relative path>` and purged or restored
 * once the decision is committed. The quarantine must be outside the root —
 * so it is never listed — and outside anything the web server serves, which
 * this class cannot see: it checks the root only, and
 * {@see PublicFileSystemStore} checks its `webRoot` when given one. And on
 * the same filesystem, or the move is a copy. Without one, garbage collection
 * cannot delete from this store, and `filestorage:check` says so.
 *
 * Content-addressed writes ({@see self::putIfAbsent()}, what deduplication in
 * `rasuvaeff/yii3-filestorage-db` uses) stage under a random `.part` name and
 * publish with `link()`, which refuses an existing target: put-if-absent,
 * atomic on one filesystem. Two writers of the same content both succeed; a
 * crash leaves a `.part` that nothing lists or reuses. `gc --orphans` removes
 * such leftovers by age alone ({@see self::sweepAbandonedPartials()}): no row
 * can point at a `.part`, and its owner under a flat layout is a live blob.
 *
 * **The inventory is what the store owns, not everything under the root.**
 * `objects()` — what `gc --orphans` sweeps — never lists a hidden entry (a
 * name starting with `.`: `.htaccess`, `.well-known/`), which no generator
 * emits. Beyond that, the root belongs to the store: a directory the
 * application keeps there (`banners/`, generated cards) has no rows, so the
 * orphan sweep would quarantine and then purge it. When the root is shared —
 * typically a web root such as `public/uploads` — pass `ownedPrefixes`: the
 * inventory is then the listed top-level subtrees only, and a write outside
 * them is refused, so nothing the store creates escapes its own sweep.
 *
 * @api
 */
final readonly class FileSystemStore implements
    AbandonedPartialsInterface,
    ContentAddressableStoreInterface,
    DerivativeAwareStoreInterface,
    MaintenanceStoreInterface,
    RangeReadableStoreInterface
{
    private const string NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';

    private StoreRoot $root;

    private ObjectLayoutInterface $layout;

    private StagingFile $staging;

    private ObjectInventory $inventory;

    private LocalQuarantine $quarantine;

    /**
     * @param string $rootPath Created when missing.
     * @param string|null $quarantinePath Created when missing. Outside the root,
     *        on the same filesystem. Null leaves the store without a quarantine,
     *        which garbage collection refuses to delete from.
     * @param ObjectLayoutInterface|null $layout Null is {@see DirectoryLayout},
     *        the default. Chosen once for the lifetime of the data.
     * @param list<string> $ownedPrefixes The subtrees of the root this store
     *        owns — the first segments its path and key generators produce
     *        (group names, `blobs`). Empty: the whole root. See the class
     *        docblock.
     *
     * @throws StoreException
     * @throws InvalidArgumentException
     */
    public function __construct(
        string $name,
        string $rootPath,
        private StreamFactoryInterface $streamFactory,
        int $directoryMode = 0o775,
        ?string $quarantinePath = null,
        ?ObjectLayoutInterface $layout = null,
        array $ownedPrefixes = [],
    ) {
        if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Invalid store name \"{$name}\"");
        }

        if (!is_dir($rootPath)) {
            try {
                FileHelper::ensureDirectory($rootPath, $directoryMode);
            } catch (\Throwable $e) {
                throw new StoreException(
                    "Store \"{$name}\" root \"{$rootPath}\" does not exist and could not be created. "
                    . 'Create it and make it writable by the web server user',
                    0,
                    $e,
                );
            }
        }

        $resolved = realpath($rootPath);
        if ($resolved === false) {
            throw new StoreException("Store \"{$name}\" root \"{$rootPath}\" could not be resolved");
        }

        $walk = new InventoryWalk(StagingFile::SUFFIX);
        $this->root = new StoreRoot(name: $name, path: $resolved, directoryMode: $directoryMode);
        $this->layout = $layout ?? new DirectoryLayout();
        $this->staging = new StagingFile($name);
        $this->inventory = new ObjectInventory(root: $this->root, walk: $walk, ownedPrefixes: $ownedPrefixes);
        $this->quarantine = new LocalQuarantine(
            root: $this->root,
            inventory: $this->inventory,
            walk: $walk,
            layout: $this->layout,
            path: $quarantinePath,
        );
    }

    #[Override]
    public function layout(): ObjectLayoutInterface
    {
        return $this->layout;
    }

    /**
     * The resolved quarantine directory, or null when none is configured.
     *
     * @return non-empty-string|null
     */
    public function quarantinePath(): ?string
    {
        return $this->quarantine->path;
    }

    /**
     * The subtrees the inventory is limited to; empty when the store owns
     * its whole root.
     *
     * @return list<non-empty-string>
     */
    public function ownedPrefixes(): array
    {
        return $this->inventory->ownedPrefixes;
    }

    #[Override]
    public function name(): string
    {
        return $this->root->name;
    }

    #[Override]
    public function write(
        Upload $upload,
        string $groupName,
        PathGeneratorInterface $pathGenerator,
        ?string $mediaType = null,
        int $maxBytes = 0,
    ): StoreResult {
        $relativePath = $pathGenerator->generate($groupName, $mediaType);
        $object = new StoredObjectId($relativePath);
        $this->inventory->assertOwned($object);
        $this->staging->assertNotStagingName($object->relativePath);
        $target = $this->root->path . '/' . $object->relativePath;

        if (file_exists($target)) {
            // Never treat this as sharing: the caller asked for a new object,
            // and silently returning somebody else's would tie two logical
            // files to bytes only one of them owns.
            throw new StoreException(
                "Generated path \"{$object->relativePath}\" already exists in store \"{$this->root->name}\"",
            );
        }

        $directory = \dirname($target);

        try {
            FileHelper::ensureDirectory($directory, $this->root->directoryMode);
        } catch (\Throwable $e) {
            throw new StoreException("Could not create \"{$directory}\" in store \"{$this->root->name}\"", 0, $e);
        }
        $this->root->assertContained($directory);

        $partial = $target . StagingFile::SUFFIX;
        $written = $this->staging->copy($upload->stream(), $partial, $maxBytes, $object->relativePath);

        if (!@rename($partial, $target)) {
            @unlink($partial);

            throw new StoreException(
                "Could not publish \"{$object->relativePath}\" in store \"{$this->root->name}\"",
            );
        }

        return new StoreResult(relativePath: $object->relativePath, size: $written);
    }

    /**
     * Publishes the upload at a content-addressed key, or reuses the bytes
     * already there after a size check — the key is the content hash, so a
     * matching length is the same content, and a different one means
     * something outside this convention wrote the key: a hard error.
     */
    #[Override]
    public function putIfAbsent(
        Upload $upload,
        StoredObjectId $object,
        ?string $mediaType = null,
        int $maxBytes = 0,
    ): StoreResult {
        $this->inventory->assertOwned($object);
        $this->staging->assertNotStagingName($object->relativePath);
        $target = $this->root->path . '/' . $object->relativePath;
        $declared = $upload->size();
        if ($maxBytes > 0 && $declared !== null && $declared > $maxBytes) {
            throw new UploadSizeException("Upload of {$declared} bytes exceeds the {$maxBytes} byte limit");
        }

        if (file_exists($target) || is_link($target)) {
            return $this->reuse($upload, $object, $maxBytes);
        }

        $directory = \dirname($target);

        try {
            FileHelper::ensureDirectory($directory, $this->root->directoryMode);
        } catch (\Throwable $e) {
            throw new StoreException("Could not create \"{$directory}\" in store \"{$this->root->name}\"", 0, $e);
        }
        $this->root->assertContained($directory);

        // A random staging name, unlike write(): two writers of the same
        // content must both succeed, and link() below decides which copy wins.
        $partial = $target . '.' . bin2hex(random_bytes(8)) . StagingFile::SUFFIX;
        $written = $this->staging->copy($upload->stream(), $partial, $maxBytes, $object->relativePath);

        if (@link($partial, $target)) {
            @unlink($partial);

            return new StoreResult(relativePath: $object->relativePath, size: $written);
        }

        if (file_exists($target)) {
            @unlink($partial);

            return $this->reuse($upload, $object, $maxBytes);
        }

        // No hard links on this filesystem. rename() replaces a target that
        // appeared meanwhile, which for a content-addressed key is the same
        // bytes — still atomic for a reader.
        if (!@rename($partial, $target)) {
            @unlink($partial);

            throw new StoreException("Could not publish \"{$object->relativePath}\" in store \"{$this->root->name}\"");
        }

        return new StoreResult(relativePath: $object->relativePath, size: $written);
    }

    #[Override]
    public function delete(File $file): void
    {
        try {
            $set = $this->layout->deletion(new StoredObjectId($file->relativePath));
        } catch (InvalidArgumentException $e) {
            throw new StoreException($e->getMessage(), 0, $e);
        }

        if (!$set->isTree()) {
            foreach ($this->inventory->members($set) as $member) {
                $this->deleteObject(new StoredObjectId($member));
            }

            return;
        }

        $path = $this->root->resolve($set->path);
        if ($path === null) {
            return;
        }

        try {
            if (is_dir($path)) {
                FileHelper::removeDirectory($path);
            } else {
                FileHelper::unlink($path);
            }
        } catch (\Throwable $e) {
            throw new StoreException(
                "Could not delete \"{$set->path}\" from store \"{$this->root->name}\"",
                0,
                $e,
            );
        }
    }

    #[Override]
    public function exists(File $file): bool
    {
        return $this->root->resolve($file->relativePath) !== null;
    }

    #[Override]
    public function size(File $file): ?int
    {
        $path = $this->root->resolve($file->relativePath);
        if ($path === null) {
            return null;
        }

        $size = @filesize($path);

        return $size === false ? null : max(0, $size);
    }

    #[Override]
    public function lastModified(File $file): ?DateTimeImmutable
    {
        $path = $this->root->resolve($file->relativePath);
        if ($path === null) {
            return null;
        }

        $timestamp = @filemtime($path);

        return $timestamp === false ? null : new DateTimeImmutable('@' . $timestamp);
    }

    #[Override]
    public function stream(File $file): ?StreamInterface
    {
        $path = $this->root->resolve($file->relativePath);

        return $path === null ? null : $this->streamFactory->createStreamFromFile($path, 'rb');
    }

    #[Override]
    public function streamRange(File $file, int $offset, int $length): ?StreamInterface
    {
        $path = $this->root->resolve($file->relativePath);
        if ($path === null) {
            return null;
        }

        $size = @filesize($path);
        if ($size === false || $offset >= $size) {
            return null;
        }

        return new LimitedStream(
            stream: $this->streamFactory->createStreamFromFile($path, 'rb'),
            offset: $offset,
            length: max(0, min($length, $size - $offset)),
        );
    }

    #[Override]
    public function hasDerivative(File $file, DerivativeDescriptor $derivative): bool
    {
        return $this->root->resolve($this->derivativePath($file, $derivative)) !== null;
    }

    #[Override]
    public function derivativeStream(File $file, DerivativeDescriptor $derivative): ?StreamInterface
    {
        $path = $this->root->resolve($this->derivativePath($file, $derivative));

        return $path === null ? null : $this->streamFactory->createStreamFromFile($path, 'rb');
    }

    #[Override]
    public function writeDerivative(
        File $file,
        DerivativeDescriptor $derivative,
        StreamInterface $contents,
        int $maxBytes = 0,
    ): DerivativeObject {
        $relativePath = $this->derivativePath($file, $derivative);
        $this->staging->assertNotStagingName($relativePath);
        $target = $this->root->path . '/' . (new StoredObjectId($relativePath))->relativePath;

        $directory = \dirname($target);

        try {
            FileHelper::ensureDirectory($directory, $this->root->directoryMode);
        } catch (\Throwable $e) {
            throw new StoreException("Could not create \"{$directory}\" in store \"{$this->root->name}\"", 0, $e);
        }
        $this->root->assertContained($directory);

        $partial = $target . StagingFile::SUFFIX;
        $written = $this->staging->copy($contents, $partial, $maxBytes, $relativePath);

        if (!@rename($partial, $target)) {
            @unlink($partial);

            throw new StoreException("Could not publish derivative \"{$relativePath}\" in store \"{$this->root->name}\"");
        }

        return new DerivativeObject(
            relativePath: $relativePath,
            size: $written,
            mediaType: $derivative->mediaType,
        );
    }

    #[Override]
    public function objects(?string $afterPath = null, int $limit = 1000): iterable
    {
        return $this->inventory->objects($afterPath, $limit);
    }

    /**
     * Idempotent: an object already gone is a success.
     *
     * @throws StoreException
     */
    private function deleteObject(StoredObjectId $object): void
    {
        $path = $this->root->resolve($object->relativePath);
        if ($path === null) {
            // Already gone. A retried garbage collection has to converge, not fail.
            return;
        }

        try {
            FileHelper::unlink($path);
        } catch (\Throwable $e) {
            throw new StoreException(
                "Could not delete \"{$object->relativePath}\" from store \"{$this->root->name}\"",
                0,
                $e,
            );
        }
    }

    #[Override]
    public function quarantine(ObjectSet $objects, DateTimeImmutable $now): ?QuarantinedObject
    {
        return $this->quarantine->quarantine($objects, $now);
    }

    #[Override]
    public function restore(QuarantinedObject $entry): void
    {
        $this->quarantine->restore($entry);
    }

    #[Override]
    public function purge(QuarantinedObject $entry): void
    {
        $this->quarantine->purge($entry);
    }

    #[Override]
    public function quarantined(?string $afterToken = null, int $limit = 1000): iterable
    {
        return $this->quarantine->quarantined($afterToken, $limit);
    }

    /**
     * A `.part` is never an object, so the inventory skips it; this walk is
     * the one that looks for nothing else. Hidden entries and symlinks are
     * skipped as in the inventory, and only the owned prefixes are walked.
     */
    #[Override]
    public function sweepAbandonedPartials(DateTimeImmutable $modifiedBefore, bool $apply, int $limit): array
    {
        return $this->inventory->sweepAbandonedPartials($modifiedBefore, $apply, $limit);
    }

    #[Override]
    public function quarantineProblem(): ?string
    {
        return $this->quarantine->problem();
    }

    /**
     * @throws StoreException
     * @throws UploadSizeException
     */
    private function reuse(Upload $upload, StoredObjectId $object, int $maxBytes): StoreResult
    {
        $path = $this->root->resolve($object->relativePath);
        if ($path === null || !is_file($path)) {
            throw new StoreException(
                "Content-addressed key \"{$object->relativePath}\" in store \"{$this->root->name}\" is not a regular file",
            );
        }

        $existing = max(0, (int) @filesize($path));
        $actual = $upload->size() ?? $this->measure($upload);
        if ($existing !== $actual) {
            throw new StoreException(
                "Content-addressed object \"{$object->relativePath}\" holds {$existing} bytes but the upload is "
                . "{$actual}. Something outside this package wrote that key",
            );
        }

        // The cap is about what this caller may store, however the bytes got
        // there: reusing past it would bypass a group's limit through a laxer one.
        if ($maxBytes > 0 && $existing > $maxBytes) {
            throw new UploadSizeException("Upload of {$existing} bytes exceeds the {$maxBytes} byte limit");
        }

        return new StoreResult(relativePath: $object->relativePath, size: $existing, created: false);
    }

    /**
     * @return int<0, max>
     *
     * @throws StoreException
     */
    private function measure(Upload $upload): int
    {
        $stream = $upload->stream();
        $counted = 0;
        while (!$stream->eof()) {
            try {
                $chunk = $stream->read(StagingFile::CHUNK);
            } catch (RuntimeException $e) {
                throw new StoreException("Could not read an upload for store \"{$this->root->name}\"", 0, $e);
            }

            if ($chunk === '') {
                break;
            }

            $counted += \strlen($chunk);
        }
        $stream->rewind();

        return $counted;
    }

    /**
     * A path the layout refuses is a store error, so callers that handle
     * {@see \Rasuvaeff\Yii3Filestorage\Exception\FilestorageException} (a
     * download action answering 404) keep working for such a row.
     *
     * @return non-empty-string
     *
     * @throws StoreException
     */
    private function derivativePath(File $file, DerivativeDescriptor $derivative): string
    {
        try {
            return $this->layout->derivativePath(new StoredObjectId($file->relativePath), $derivative);
        } catch (InvalidArgumentException $e) {
            throw new StoreException($e->getMessage(), 0, $e);
        }
    }
}
