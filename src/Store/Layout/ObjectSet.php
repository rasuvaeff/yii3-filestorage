<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store\Layout;

use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;

/**
 * The objects one deletion removes, described rather than listed.
 *
 * A store resolves the description with whatever is cheap for it — a
 * recursive directory removal, one `scandir()`, a prefix listing — instead of
 * walking its whole inventory.
 *
 * - **tree:** the object at `path`, or everything under `path/` when it is a
 *   directory. What {@see DirectoryLayout} removes for a file.
 * - **file with derivatives:** the one file `directory/base.<ext>` (or
 *   `directory/base` for a name without an extension) and the objects beside
 *   it named `base-<anything>`. What {@see FlatSiblingLayout} removes for a
 *   file. Another file with the same base and a different extension is not a
 *   member: under a content-addressed generator that is the same bytes stored
 *   as another blob.
 *
 * @api
 */
final readonly class ObjectSet
{
    private const string BASE_PATTERN = '/^[A-Za-z0-9_]+\z/';

    private const string EXTENSION_PATTERN = '/^[A-Za-z0-9]+\z/';

    /**
     * @param non-empty-string $path For a tree, the root; otherwise `directory/base`.
     * @param string|null $base Null for a tree; validated by the named constructors.
     * @param non-empty-string|null $file The one file a set of a file with its derivatives is about; null otherwise.
     */
    private function __construct(
        public string $path,
        private ?string $base,
        private ?string $file = null,
    ) {}

    public static function tree(StoredObjectId $root): self
    {
        return new self($root->relativePath, null);
    }

    /**
     * @param string|null $extension Without the dot; null for a file named `base` alone.
     *
     * @throws InvalidArgumentException When the base could be confused with a derivative's suffix, or the
     *                                  extension could name another file.
     */
    public static function fileWithDerivatives(?string $directory, string $base, ?string $extension): self
    {
        if (preg_match(self::BASE_PATTERN, $base) !== 1) {
            throw new InvalidArgumentException(
                "Invalid base \"{$base}\": only letters, digits and underscores keep it apart from a derivative's suffix",
            );
        }
        if ($extension !== null && preg_match(self::EXTENSION_PATTERN, $extension) !== 1) {
            throw new InvalidArgumentException("Invalid extension \"{$extension}\": only letters and digits");
        }

        $path = (new StoredObjectId($directory === null || $directory === '' ? $base : $directory . '/' . $base))->relativePath;

        return new self($path, $base, $extension === null ? $path : $path . '.' . $extension);
    }

    public function isTree(): bool
    {
        return $this->base === null;
    }

    /**
     * The directory the members live in; null for the store root.
     *
     * @return non-empty-string|null
     */
    public function directory(): ?string
    {
        $slash = strrpos($this->path, '/');
        if ($this->isTree() || $slash === false) {
            return $this->isTree() ? $this->path : null;
        }

        $directory = substr($this->path, 0, $slash);

        return $directory === '' ? null : $directory;
    }

    public function contains(string $relativePath): bool
    {
        if ($this->base === null) {
            return $relativePath === $this->path || str_starts_with($relativePath, $this->path . '/');
        }

        if ($relativePath === $this->file) {
            return true;
        }

        // Only the `-` suffixes join the file itself. `base.<other>` is another
        // file with the same base.
        $prefix = $this->path . '-';

        return str_starts_with($relativePath, $prefix)
            && !str_contains(substr($relativePath, \strlen($prefix)), '/');
    }
}
