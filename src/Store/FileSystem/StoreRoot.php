<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store\FileSystem;

use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;

/**
 * The root directory of a local store, and the one place that answers whether
 * a path is still under it once symlinks are resolved.
 *
 * @internal
 */
final readonly class StoreRoot
{
    /**
     * @param non-empty-string $name The store's name, for messages.
     * @param non-empty-string $path Absolute, symlink-resolved.
     */
    public function __construct(
        public string $name,
        public string $path,
        public int $directoryMode,
    ) {}

    /**
     * @param non-empty-string $relativePath
     *
     * @return non-empty-string|null Absolute path, or null when missing or outside the root.
     */
    public function resolve(string $relativePath): ?string
    {
        $candidate = $this->path . '/' . (new StoredObjectId($relativePath))->relativePath;
        $resolved = realpath($candidate);

        if ($resolved === false || !$this->isContained($resolved)) {
            return null;
        }

        return $resolved;
    }

    /**
     * @throws StoreException
     */
    public function assertContained(string $absolute): void
    {
        $resolved = realpath($absolute);
        if ($resolved === false || !$this->isContained($resolved)) {
            throw new StoreException(
                "Resolved path \"{$absolute}\" escapes the root of store \"{$this->name}\"",
            );
        }
    }

    public function isContained(string $resolved): bool
    {
        return $resolved === $this->path
            || str_starts_with($resolved, $this->path . \DIRECTORY_SEPARATOR);
    }
}
