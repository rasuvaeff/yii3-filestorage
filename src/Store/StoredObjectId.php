<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store;

use InvalidArgumentException;

/**
 * A relative path inside one store, validated once so nothing downstream has to.
 *
 * Paths in this package are always generated, never accepted from a request.
 * This type is what makes that checkable: an inventory walk, a maintenance
 * delete and a blob ledger all speak in validated ids rather than raw strings,
 * so a traversal sequence has no way in even if a row in the database is wrong.
 *
 * @api
 */
final readonly class StoredObjectId
{
    /** Characters, not bytes: what `-db`'s column holds. */
    private const int MAX_LENGTH = 512;

    /** Segments of anything but a separator, a backslash or a NUL, none of them `.` or `..`. */
    private const string PATTERN = '~\A(?!\.\.?(?:/|\z))[^/\\\\\0]+(?:/(?!\.\.?(?:/|\z))[^/\\\\\0]+)*\z~u';

    /** @var non-empty-string */
    public string $relativePath;

    /**
     * @param string $relativePath UTF-8, at most 512 characters, no empty, `.` or `..` segment, no
     *        backslash and no NUL: one object has one spelling.
     *
     * @throws InvalidArgumentException
     */
    public function __construct(string $relativePath)
    {
        if ($relativePath === '' || !self::isValid($relativePath)) {
            throw new InvalidArgumentException("Invalid stored object path \"{$relativePath}\"");
        }

        $this->relativePath = $relativePath;
    }

    /**
     * Whether a name is one an object can have. A listing meets names no store
     * of this package wrote, and has to pass over them.
     */
    public static function isValid(string $relativePath): bool
    {
        return preg_match(self::PATTERN, $relativePath) === 1
            && preg_match('/\A.{1,' . self::MAX_LENGTH . '}\z/su', $relativePath) === 1;
    }

    /**
     * The parent directory, the same way {@see \Rasuvaeff\Yii3Filestorage\File::directory()}
     * derives it: an object at the store root answers itself.
     *
     * @return non-empty-string
     */
    public function directory(): string
    {
        $slash = strrpos($this->relativePath, '/');
        if ($slash === false || $slash === 0) {
            return $this->relativePath;
        }

        $directory = substr($this->relativePath, 0, $slash);
        \assert($directory !== '');

        return $directory;
    }

    public function equals(self $other): bool
    {
        return $this->relativePath === $other->relativePath;
    }
}
