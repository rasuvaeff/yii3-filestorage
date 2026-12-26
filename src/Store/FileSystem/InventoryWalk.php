<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store\FileSystem;

use Closure;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;

/**
 * Stable, resumable, depth-first walk, ordered so that a `strcmp()` cursor
 * over full relative paths can skip forward through it safely.
 *
 * With a cursor, an entry whose whole subtree sorts before it is skipped
 * before it is even stat()ed, and only the directories on the cursor's
 * own path are listed again: resuming a page costs the depth of the tree,
 * not everything before the cursor (review 1.0 B10). Paths at or before
 * the cursor may still be yielded; the caller filters them.
 *
 * Hidden entries — a name starting with `.` — are never part of a store:
 * no generator emits one, and `.htaccess` under a web root is the
 * application's (review 1.0 B2).
 *
 * @internal
 */
final readonly class InventoryWalk
{
    /** @var Closure(string): (array<array-key, string>|false) */
    private Closure $list;

    /**
     * @param non-empty-string $partialSuffix The suffix of staging files, which are never objects.
     * @param (Closure(string): (array<array-key, string>|false))|null $list Lists one directory, `scandir()` by
     *        default. A seam for the tests that count which directories a resumed walk opens.
     */
    public function __construct(
        private string $partialSuffix,
        ?Closure $list = null,
    ) {
        $this->list = $list ?? static fn(string $directory): array|false => @scandir($directory);
    }

    /**
     * @return iterable<int, non-empty-string>
     */
    public function paths(string $absolute, string $prefix, ?string $after = null): iterable
    {
        $entries = ($this->list)($absolute);
        if ($entries === false) {
            return;
        }

        /** @var array<string, array{string, string, bool}> $ordered */
        $ordered = [];
        foreach ($entries as $entry) {
            if ($entry === '' || $entry[0] === '.' || str_ends_with($entry, $this->partialSuffix)) {
                continue;
            }
            if (str_contains($entry, '\\')) {
                // No path of this store holds a backslash ({@see StoredObjectId}),
                // so a name with one is somebody else's — and listing it used
                // to end `gc --orphans` on every run.
                continue;
            }

            $relative = $prefix === '' ? $entry : $prefix . '/' . $entry;
            if ($after !== null && self::wholeSubtreeIsBefore($relative, $after)) {
                continue;
            }

            $path = $absolute . '/' . $entry;
            if (is_link($path)) {
                // A symlink is not an object of this store, and following one
                // would let the inventory walk out of the root.
                continue;
            }

            // Sorted by the string that will actually appear in a relative
            // path, which for a directory ends in its separator. `scandir()`
            // orders by bare name, so a directory `a` precedes a file `a.txt`
            // — while `strcmp()` over full paths puts `a.txt` before `a/x.txt`,
            // because `.` is 0x2E and `/` is 0x2F. The cursor in objects()
            // compares full paths, so a walk ordered any other way makes it
            // skip `a.txt` on every page after the one holding `a/x.txt`, and
            // the object silently drops out of the inventory for good.
            $isDirectory = is_dir($path);
            $ordered[$isDirectory ? $entry . '/' : $entry] = [$entry, $path, $isDirectory];
        }

        ksort($ordered, SORT_STRING);

        foreach ($ordered as [$entry, $path, $isDirectory]) {
            $relative = $prefix === '' ? $entry : $prefix . '/' . $entry;
            \assert($relative !== '');

            if ($isDirectory) {
                yield from $this->paths($path, $relative, $after);
            } elseif (StoredObjectId::isValid($relative)) {
                yield $relative;
            }
        }
    }

    /**
     * True when every path under `$relative/` — and `$relative` itself —
     * sorts at or before the cursor, so the walk need not look inside.
     */
    public static function wholeSubtreeIsBefore(string $relative, string $after): bool
    {
        return strcmp($relative . '/', $after) < 0 && !str_starts_with($after, $relative . '/');
    }
}
