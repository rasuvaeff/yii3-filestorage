<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store\FileSystem;

use ArrayObject;
use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectLayoutInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Yiisoft\Files\FileHelper;

/**
 * The directory a local store moves objects into instead of deleting them.
 *
 * One instance per store, for the store's whole life: it remembers the key
 * directories a quarantine left half-empty. Without a path it still answers
 * {@see self::problem()}, and every operation throws.
 *
 * @internal
 */
final readonly class LocalQuarantine
{
    /**
     * Seconds an entry without a file is left alone. A concurrent gc creates
     * the directories of its entry and only then moves the file in.
     */
    private const int EMPTY_ENTRY_AGE = 3600;

    /** @var non-empty-string|null Absolute, symlink-resolved. */
    public ?string $path;

    /**
     * Key directories whose owning file this instance moved into the
     * quarantine while other files were still inside. The only state here,
     * and only a hint: {@see self::removeOwnedDirectory()}.
     *
     * @var ArrayObject<string, true>
     */
    private ArrayObject $releasedKeyDirectories;

    /**
     * @throws StoreException
     * @throws InvalidArgumentException
     */
    public function __construct(
        private StoreRoot $root,
        private ObjectInventory $inventory,
        private InventoryWalk $walk,
        private ObjectLayoutInterface $layout,
        ?string $path,
    ) {
        $this->path = $path === null ? null : $this->resolveQuarantine($path);
        $this->releasedKeyDirectories = new ArrayObject();
    }

    public function quarantine(ObjectSet $objects, DateTimeImmutable $now): ?QuarantinedObject
    {
        $quarantine = $this->requireQuarantine();
        $members = $this->inventory->members($objects);
        if ($members === []) {
            return null;
        }

        $token = QuarantinedObject::newToken($now);
        $moved = [];

        foreach ($members as $member) {
            $source = $this->root->resolve($member);
            if ($source === null || !is_file($source)) {
                continue;
            }

            $target = $quarantine . '/' . $token . '/' . $member;

            try {
                FileHelper::ensureDirectory(\dirname($target), $this->root->directoryMode);
                if (!@rename($source, $target)) {
                    throw new StoreException("Could not quarantine \"{$member}\" in store \"{$this->root->name}\"");
                }
            } catch (\Throwable $e) {
                // All or nothing (review 1.0 B8): a half-moved set whose row
                // stays would have its original purged by the retention.
                throw new StoreException(
                    "Could not quarantine \"{$member}\" in store \"{$this->root->name}\""
                    . $this->rollBack($quarantine . '/' . $token, $moved),
                    0,
                    $e,
                );
            }

            $moved[] = new StoredObjectId($member);
        }

        if ($objects->isTree()) {
            $this->removeEmptyDirectories($this->root->path . '/' . $objects->path);
            $this->removeOwnedDirectory($objects->path);
        }

        if ($moved === []) {
            @rmdir($quarantine . '/' . $token);

            return null;
        }

        return new QuarantinedObject($token, $moved);
    }

    /**
     * Puts already moved members back after a failed quarantine.
     *
     * @param list<StoredObjectId> $moved
     *
     * @return string Appended to the failure message: what could not go back.
     */
    private function rollBack(string $entry, array $moved): string
    {
        $stuck = [];
        foreach ($moved as $object) {
            $target = $this->root->path . '/' . $object->relativePath;
            if (!is_dir(\dirname($target))) {
                @mkdir(\dirname($target), $this->root->directoryMode, recursive: true);
            }
            if (file_exists($target) || !@rename($entry . '/' . $object->relativePath, $target)) {
                $stuck[] = $object->relativePath;
            }
        }

        if ($stuck === []) {
            if (is_dir($entry)) {
                FileHelper::removeDirectory($entry);
            }

            return '; nothing was moved';
        }

        return '; left in the quarantine, restored by the next gc run while a row references them: ' . implode(', ', $stuck);
    }

    public function restore(QuarantinedObject $entry): void
    {
        $base = $this->requireQuarantine() . '/' . $entry->token;

        foreach ($entry->objects as $object) {
            $held = $base . '/' . $object->relativePath;
            if (!is_file($held)) {
                continue;
            }

            $target = $this->root->path . '/' . $object->relativePath;
            $directory = \dirname($target);

            try {
                FileHelper::ensureDirectory($directory, $this->root->directoryMode);
            } catch (\Throwable $e) {
                throw new StoreException(
                    "Could not restore \"{$object->relativePath}\" in store \"{$this->root->name}\"",
                    0,
                    $e,
                );
            }
            $this->root->assertContained($directory);

            // link() refuses an existing target where rename() would replace
            // it: put-if-absent. A target that exists already is a writer's
            // re-publication of the same content, and keeping it is correct.
            if (!file_exists($target) && !@link($held, $target) && !file_exists($target) && !@rename($held, $target)) {
                throw new StoreException(
                    "Could not restore \"{$object->relativePath}\" in store \"{$this->root->name}\"",
                );
            }

            @unlink($held);
        }

        $this->purge($entry);
    }

    public function purge(QuarantinedObject $entry): void
    {
        $base = $this->requireQuarantine() . '/' . $entry->token;
        if (!is_dir($base)) {
            return;
        }

        try {
            FileHelper::removeDirectory($base);
        } catch (\Throwable $e) {
            throw new StoreException(
                "Could not purge quarantine entry \"{$entry->token}\" of store \"{$this->root->name}\"",
                0,
                $e,
            );
        }
    }

    /**
     * @return iterable<int, QuarantinedObject>
     */
    public function quarantined(?string $afterToken, int $limit): iterable
    {
        $quarantine = $this->requireQuarantine();
        $tokens = @scandir($quarantine);
        if ($tokens === false) {
            throw new StoreException("Could not list the quarantine \"{$quarantine}\" of store \"{$this->root->name}\"");
        }

        $yielded = 0;
        foreach ($tokens as $token) {
            if (!QuarantinedObject::isToken($token) || ($afterToken !== null && strcmp($token, $afterToken) <= 0)) {
                continue;
            }

            $objects = [];
            foreach ($this->walk->paths($quarantine . '/' . $token, '') as $relativePath) {
                $objects[] = new StoredObjectId($relativePath);
            }
            if ($objects === []) {
                $this->removeAbandonedEntry($quarantine . '/' . $token);

                continue;
            }

            yield new QuarantinedObject($token, $objects);

            if (++$yielded >= $limit) {
                return;
            }
        }
    }

    /**
     * An entry without a file, directories only: a gc was killed before it
     * moved the file in, or while it purged the entry.
     */
    private function removeAbandonedEntry(string $entry): void
    {
        $modified = @filemtime($entry);
        if ($modified !== false && $modified <= time() - self::EMPTY_ENTRY_AGE) {
            $this->removeEmptyDirectories($entry);
        }
    }

    /**
     * @return non-empty-string|null Why nothing can be quarantined, or null.
     */
    public function problem(): ?string
    {
        if ($this->path === null) {
            return "Store \"{$this->root->name}\" has no quarantine directory, so filestorage:gc cannot delete from it. "
                . 'Pass quarantinePath: a directory outside the root and outside any web root, on the same filesystem';
        }

        $root = @stat($this->root->path);
        $quarantine = @stat($this->path);
        if ($root === false || $quarantine === false) {
            return "Store \"{$this->root->name}\": the root or the quarantine \"{$this->path}\" cannot be read";
        }
        if ($root['dev'] !== $quarantine['dev']) {
            return "Store \"{$this->root->name}\": the quarantine \"{$this->path}\" is on a different filesystem "
                . 'than the root, so moving an object into it is a copy rather than an atomic rename';
        }

        return null;
    }

    /**
     * After a tree rooted at a *file* — what the orphan sweep quarantines —
     * the file's directory goes too when the layout says that one file owns
     * it: a `DirectoryLayout` key directory (review 1.0 pass 2, maintenance
     * N11). Never a fan-out directory: a writer creates one and then opens its
     * file inside, and removing it in between fails the upload.
     *
     * The sweep quarantines every orphan as an entry of its own, and a
     * derivative named after `original.*` (`thumb-v1.webp`) leaves last. By
     * its name alone its directory cannot be told from a fan-out one, so the
     * key directories whose owner already left are remembered for as long as
     * this instance lives — one `gc` run. A derivative that outlives the run
     * (too new, or cut off by `--limit`) leaves an empty directory behind.
     */
    private function removeOwnedDirectory(string $path): void
    {
        $slash = strrpos($path, '/');
        if ($slash === false) {
            return;
        }

        $directory = substr($path, 0, $slash);

        try {
            $deletion = $this->layout->deletion(new StoredObjectId($path));
        } catch (\InvalidArgumentException) {
            // Not a file that owns its directory: a derivative, or a flat
            // key. Its directory goes only when it is a key directory, and
            // the one proof of that is having seen the owner leave it.
            if (isset($this->releasedKeyDirectories[$directory])) {
                $this->removeReleasedKeyDirectory($directory);
            }

            return;
        }

        if ($deletion->isTree() && $deletion->path === $directory) {
            $this->releasedKeyDirectories[$directory] = true;
            $this->removeReleasedKeyDirectory($directory);
        }
    }

    /**
     * Removes the directory once it is empty and forgets it; while files are
     * left it stays remembered, so that the last of them takes it along.
     */
    private function removeReleasedKeyDirectory(string $directory): void
    {
        $this->removeEmptyDirectories($this->root->path . '/' . $directory);

        if (!is_dir($this->root->path . '/' . $directory)) {
            unset($this->releasedKeyDirectories[$directory]);
        }
    }

    /**
     * Bottom-up removal of directories that the quarantine emptied, never
     * of one that still holds something — a staging file of a writer
     * re-publishing the same content included.
     */
    private function removeEmptyDirectories(string $absolute): void
    {
        $entries = is_dir($absolute) && !is_link($absolute) ? @scandir($absolute) : false;
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeEmptyDirectories($absolute . '/' . $entry);
            }
        }

        @rmdir($absolute);
    }

    /**
     * @return non-empty-string
     *
     * @throws StoreException
     */
    private function requireQuarantine(): string
    {
        if ($this->path === null) {
            throw new StoreException(
                "Store \"{$this->root->name}\" has no quarantine directory configured, so it cannot quarantine objects",
            );
        }

        return $this->path;
    }

    /**
     * @return non-empty-string
     *
     * @throws StoreException
     * @throws InvalidArgumentException
     */
    private function resolveQuarantine(string $quarantinePath): string
    {
        if (!is_dir($quarantinePath)) {
            try {
                FileHelper::ensureDirectory($quarantinePath, $this->root->directoryMode);
            } catch (\Throwable $e) {
                throw new StoreException(
                    "Store \"{$this->root->name}\" quarantine \"{$quarantinePath}\" does not exist and could not be created",
                    0,
                    $e,
                );
            }
        }

        $resolved = realpath($quarantinePath);
        if ($resolved === false) {
            throw new StoreException("Store \"{$this->root->name}\" quarantine \"{$quarantinePath}\" could not be resolved");
        }

        if (
            $this->root->isContained($resolved)
            || $this->root->path === $resolved
            || str_starts_with($this->root->path, $resolved . \DIRECTORY_SEPARATOR)
        ) {
            throw new InvalidArgumentException(
                "Store \"{$this->root->name}\" quarantine \"{$quarantinePath}\" must be outside the root, and the root "
                . 'outside it: anything under the root is listed as an object and may be served',
            );
        }

        return $resolved;
    }
}
