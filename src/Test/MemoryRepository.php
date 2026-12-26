<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Test;

use Override;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Repository\BatchRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;

/**
 * Metadata in an array, for tests and for a first run with no backend installed.
 *
 * Not for production: an application binding this loses every file record when
 * the process ends. It exists so `composer require rasuvaeff/yii3-filestorage`
 * plus five lines of config gives a working upload, and so consumers can test
 * their own upload flows without a database.
 *
 * @api
 */
final class MemoryRepository implements MaintenanceRepositoryInterface, BatchRepositoryInterface
{
    /** @var array<non-empty-string, File> */
    private array $files = [];

    #[Override]
    public function find(string $id): ?File
    {
        return $this->files[$id] ?? null;
    }

    #[Override]
    public function save(File $file): void
    {
        $this->files[$file->id] = $file;
    }

    #[Override]
    public function delete(string $id): bool
    {
        if (!isset($this->files[$id])) {
            return false;
        }

        unset($this->files[$id]);

        return true;
    }

    #[Override]
    public function findMany(array $ids): array
    {
        $files = [];
        foreach (array_unique($ids) as $id) {
            if (isset($this->files[$id])) {
                $files[] = $this->files[$id];
            }
        }

        return $files;
    }

    #[Override]
    public function files(?string $afterId = null, int $limit = 1000, ?array $groupNames = null): iterable
    {
        // Cast back to string: PHP turns a numeric-looking array key into an
        // int, so a repository holding ids like "42" would hand strcmp() an
        // integer and page in numeric order — which is not the order the
        // cursor was issued in. `-db` keeps ids as strings; the double has to
        // behave the same or it hides paging bugs rather than surfacing them.
        $ids = array_map(strval(...), array_keys($this->files));
        sort($ids, SORT_STRING);

        $yielded = 0;
        foreach ($ids as $id) {
            \assert($id !== '');
            if ($afterId !== null && strcmp($id, $afterId) <= 0) {
                continue;
            }
            if ($groupNames !== null && !\in_array($this->files[$id]->groupName, $groupNames, strict: true)) {
                continue;
            }

            yield $this->files[$id];

            if (++$yielded >= $limit) {
                return;
            }
        }
    }

    #[Override]
    public function referencedPaths(string $storeName, array $directories): array
    {
        $wanted = array_fill_keys($directories, value: true);
        $paths = [];
        foreach ($this->files as $file) {
            if ($file->storeName === $storeName && isset($wanted[$file->directory()])) {
                $paths[] = $file->relativePath;
            }
        }

        return $paths;
    }

    #[Override]
    public function updateContentHash(string $id, string $contentHash): bool
    {
        $file = $this->files[$id] ?? null;
        if ($file === null) {
            return false;
        }

        $this->files[$id] = File::create(
            id: $file->id,
            storeName: $file->storeName,
            groupName: $file->groupName,
            relativePath: $file->relativePath,
            originalName: $file->originalName,
            size: $file->size,
            createdAt: $file->createdAt,
            externalId: $file->externalId,
            mimeType: $file->mimeType,
            description: $file->description,
            contentHash: $contentHash,
            metadata: $file->metadata,
            updatedAt: $file->updatedAt,
        );

        return true;
    }

    /**
     * @return int<0, max>
     */
    public function count(): int
    {
        return \count($this->files);
    }

    /**
     * @return list<File>
     */
    public function all(): array
    {
        return array_values($this->files);
    }

    public function clear(): void
    {
        $this->files = [];
    }
}
