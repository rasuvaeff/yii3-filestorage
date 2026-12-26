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
 * - **siblings:** the objects directly inside `directory` named `base`,
 *   `base.<anything>` or `base-<anything>`. Broader than any one file; kept
 *   for layouts written against 0.10.0.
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
        public ?string $base,
        public ?string $file = null,
    ) {}

    public static function tree(StoredObjectId $root): self
    {
        return new self($root->relativePath, null);
    }

    /**
     * @throws InvalidArgumentException When the base could be confused with a sibling's suffix.
     */
    public static function siblings(?string $directory, string $base): self
    {
        if (preg_match(self::BASE_PATTERN, $base) !== 1) {
            throw new InvalidArgumentException(
                "Invalid sibling base \"{$base}\": only letters, digits and underscores keep it unambiguous",
            );
        }

        $path = $directory === null || $directory === '' ? $base : $directory . '/' . $base;

        return new self((new StoredObjectId($path))->relativePath, $base);
    }

    /**
     * @param string|null $extension Without the dot; null for a file named `base` alone.
     *
     * @throws InvalidArgumentException When the base could be confused with a derivative's suffix, or the
     *                                  extension could name another file.
     */
    public static function fileWithDerivatives(?string $directory, string $base, ?string $extension): self
    {
        $siblings = self::siblings($directory, $base);
        if ($extension !== null && preg_match(self::EXTENSION_PATTERN, $extension) !== 1) {
            throw new InvalidArgumentException("Invalid extension \"{$extension}\": only letters and digits");
        }

        return new self($siblings->path, $base, $extension === null ? $siblings->path : $siblings->path . '.' . $extension);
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

        if ($relativePath === ($this->file ?? $this->path)) {
            return true;
        }
        if ($relativePath === $this->path || !str_starts_with($relativePath, $this->path)) {
            return false;
        }

        $rest = substr($relativePath, \strlen($this->path));

        // A file with its derivatives: only the `-` suffixes join the file
        // itself. `base.<other>` is another file with the same base.
        return ($rest[0] === '-' || ($this->file === null && $rest[0] === '.')) && !str_contains($rest, '/');
    }
}
