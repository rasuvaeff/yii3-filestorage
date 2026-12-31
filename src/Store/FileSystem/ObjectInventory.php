<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store\FileSystem;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\StoredObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;

/**
 * What a local store owns under its root: the listing garbage collection
 * sweeps, the members of an object set, and abandoned staging files.
 *
 * @internal
 */
final readonly class ObjectInventory
{
    private const string PREFIX_PATTERN = '~^[A-Za-z0-9][A-Za-z0-9_-]{0,63}(?:/[A-Za-z0-9][A-Za-z0-9_-]{0,63})*\z~';

    /** @var list<non-empty-string> Sorted as directories, none inside another. */
    public array $ownedPrefixes;

    /**
     * @param array<array-key, mixed> $ownedPrefixes Empty: the whole root.
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        private StoreRoot $root,
        private InventoryWalk $walk,
        array $ownedPrefixes,
    ) {
        $this->ownedPrefixes = $this->validatePrefixes($root->name, $ownedPrefixes);
    }

    /**
     * @throws StoreException
     */
    public function assertOwned(StoredObjectId $object): void
    {
        if ($this->ownedPrefixes === []) {
            return;
        }

        foreach ($this->ownedPrefixes as $prefix) {
            if (str_starts_with($object->relativePath, $prefix . '/')) {
                return;
            }
        }

        throw new StoreException(
            "Path \"{$object->relativePath}\" is outside the owned prefixes of store \"{$this->root->name}\" ("
            . implode(', ', $this->ownedPrefixes) . '): the orphan sweep would never see it. Add its first segment '
            . 'to ownedPrefixes',
        );
    }

    /**
     * @return iterable<int, StoredObject>
     */
    public function objects(?string $afterPath, int $limit): iterable
    {
        $yielded = 0;
        foreach ($this->inventory($afterPath) as $relativePath) {
            if ($afterPath !== null && strcmp($relativePath, $afterPath) <= 0) {
                continue;
            }

            $absolute = $this->root->path . '/' . $relativePath;
            $modified = @filemtime($absolute);
            $size = @filesize($absolute);

            yield new StoredObject(
                id: new StoredObjectId($relativePath),
                lastModified: $modified === false ? null : new DateTimeImmutable('@' . $modified),
                size: $size === false ? null : max(0, $size),
            );

            if (++$yielded >= $limit) {
                return;
            }
        }
    }

    /**
     * The objects of a set that exist, by relative path.
     *
     * @return list<non-empty-string>
     */
    public function members(ObjectSet $set): array
    {
        if ($set->isTree()) {
            $absolute = $this->root->resolve($set->path);
            if ($absolute === null) {
                return [];
            }

            return is_dir($absolute) ? [...$this->walk->paths($absolute, $set->path)] : [$set->path];
        }

        $directory = $set->directory();
        $absolute = $directory === null ? $this->root->path : $this->root->resolve($directory);
        $entries = $absolute === null ? false : @scandir($absolute);
        if ($entries === false) {
            return [];
        }

        $members = [];
        foreach ($entries as $entry) {
            $relative = $directory === null ? $entry : $directory . '/' . $entry;
            if (
                $relative !== ''
                && $set->contains($relative)
                && !str_ends_with($entry, StagingFile::SUFFIX)
                && is_file($this->root->path . '/' . $relative)
                && !is_link($this->root->path . '/' . $relative)
            ) {
                $members[] = $relative;
            }
        }

        return $members;
    }

    /**
     * A `.part` is never an object, so the inventory skips it; this walk is
     * the one that looks for nothing else. Hidden entries and symlinks are
     * skipped as in the inventory, and only the owned prefixes are walked.
     *
     * @return list<non-empty-string>
     *
     * @throws StoreException
     */
    public function sweepAbandonedPartials(DateTimeImmutable $modifiedBefore, bool $apply, int $limit): array
    {
        $roots = $this->ownedPrefixes === [] ? [''] : $this->ownedPrefixes;
        $found = [];
        foreach ($roots as $prefix) {
            $absolute = $prefix === '' ? $this->root->path : $this->root->path . '/' . $prefix;
            if (!is_dir($absolute) || is_link($absolute)) {
                continue;
            }

            foreach ($this->partials($absolute, $prefix) as $relative => $modified) {
                if ($modified < $modifiedBefore->getTimestamp()) {
                    $found[] = $relative;
                }
            }
        }

        sort($found, SORT_STRING);
        $found = \array_slice($found, 0, max(1, $limit));

        if ($apply) {
            foreach ($found as $relative) {
                $absolute = $this->root->path . '/' . $relative;
                if (is_file($absolute) && !is_link($absolute) && !@unlink($absolute) && file_exists($absolute)) {
                    throw new StoreException("Could not remove \"{$relative}\" from store \"{$this->root->name}\"");
                }
            }
        }

        return $found;
    }

    /**
     * @return iterable<non-empty-string, int> Relative path => modification time.
     */
    private function partials(string $absolute, string $prefix): iterable
    {
        $entries = @scandir($absolute);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '' || $entry[0] === '.') {
                continue;
            }

            $path = $absolute . '/' . $entry;
            $relative = $prefix === '' ? $entry : $prefix . '/' . $entry;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                yield from $this->partials($path, $relative);
            } elseif (str_ends_with($entry, StagingFile::SUFFIX)) {
                $modified = @filemtime($path);
                if ($modified !== false) {
                    yield $relative => $modified;
                }
            }
        }
    }

    /**
     * The owned subtrees in cursor order — every path under `p/` sorts
     * between the paths of the prefixes before and after it, because no
     * prefix lies inside another.
     *
     * @return iterable<int, non-empty-string>
     */
    private function inventory(?string $after): iterable
    {
        if ($this->ownedPrefixes === []) {
            yield from $this->walk->paths($this->root->path, '', $after);

            return;
        }

        // A prefix that sorts wholly before the cursor is not skipped here: the
        // walk lists its top directory once and skips every entry, which costs
        // one listing and needs no second copy of the rule.
        foreach ($this->ownedPrefixes as $prefix) {
            $absolute = $this->root->path . '/' . $prefix;
            // A prefix reached through a symlinked parent resolves elsewhere.
            // Compared with `/` on both sides: realpath() answers `\` on
            // Windows, where the raw comparison never matched and every owned
            // subtree looked empty.
            $resolved = $this->root->resolve($prefix);
            if (
                is_dir($absolute)
                && !is_link($absolute)
                && $resolved !== null
                && str_replace('\\', '/', $resolved) === str_replace('\\', '/', $absolute)
            ) {
                yield from $this->walk->paths($absolute, $prefix, $after);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $prefixes
     *
     * @return list<non-empty-string>
     *
     * @throws InvalidArgumentException
     */
    private function validatePrefixes(string $name, array $prefixes): array
    {
        /** @var array<string, non-empty-string> $sorted */
        $sorted = [];
        foreach ($prefixes as $prefix) {
            if (!\is_string($prefix) || $prefix === '' || preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
                throw new InvalidArgumentException(
                    "Store \"{$name}\": invalid owned prefix " . var_export($prefix, return: true),
                );
            }

            $sorted[$prefix . '/'] = $prefix;
        }

        ksort($sorted, SORT_STRING);
        $previous = null;
        foreach ($sorted as $key => $prefix) {
            if ($previous !== null && str_starts_with($key, $previous)) {
                throw new InvalidArgumentException(
                    "Store \"{$name}\": owned prefix \"{$prefix}\" lies inside \"" . rtrim($previous, '/') . '"',
                );
            }
            $previous = $key;
        }

        return array_values($sorted);
    }
}
