<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Test;

use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadSizeException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Path\PathGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\DirectoryLayout;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectLayoutInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\QuarantinedObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObject;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreResult;
use Rasuvaeff\Yii3Filestorage\Upload;
use RuntimeException;

/**
 * Objects in an array, so a consumer can test an upload flow without a disk.
 *
 * Only the base contract plus maintenance. URL support, range reads and
 * content-addressed writes are deliberately *not* implemented here: a fake
 * that implements every capability makes it impossible to test what an
 * application does when a store cannot presign, which is the branch most likely
 * to be wrong. Model "unsupported" by using this store; model "supported" by
 * wrapping it in a double of your own.
 *
 * The quarantine is a separate map, never listed by {@see self::objects()},
 * and always available — a double with nothing to configure.
 *
 * @api
 */
final class InMemoryStore implements MaintenanceStoreInterface
{
    private const string NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';

    /** @var array<non-empty-string, string> Relative path => bytes. */
    private array $objects = [];

    /** @var array<non-empty-string, DateTimeImmutable> */
    private array $timestamps = [];

    /** @var array<non-empty-string, array<non-empty-string, array{string, DateTimeImmutable}>> Token => path => held. */
    private array $quarantine = [];

    /** @var int<0, max> */
    private int $writes = 0;

    /** @var non-empty-string */
    private readonly string $name;

    private readonly ObjectLayoutInterface $layout;

    /**
     * @param ClockInterface|null $clock Pin object timestamps. Any PSR-20 clock
     *        works — `Yiisoft\Test\Support\Clock\StaticClock` is the obvious
     *        one in a Yii application. Without it the system clock is used.
     * @param ObjectLayoutInterface|null $layout Null is {@see DirectoryLayout}.
     */
    public function __construct(
        string $name,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly ?ClockInterface $clock = null,
        ?ObjectLayoutInterface $layout = null,
    ) {
        if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Invalid store name \"{$name}\"");
        }

        $this->name = $name;
        $this->layout = $layout ?? new DirectoryLayout();
    }

    #[Override]
    public function layout(): ObjectLayoutInterface
    {
        return $this->layout;
    }

    #[Override]
    public function name(): string
    {
        return $this->name;
    }

    #[Override]
    public function write(
        Upload $upload,
        string $groupName,
        PathGeneratorInterface $pathGenerator,
        ?string $mediaType = null,
        int $maxBytes = 0,
    ): StoreResult {
        $object = new StoredObjectId($pathGenerator->generate($groupName, $mediaType));
        if (isset($this->objects[$object->relativePath])) {
            throw new StoreException(
                "Generated path \"{$object->relativePath}\" already exists in store \"{$this->name}\"",
            );
        }

        $stream = $upload->stream();
        $bytes = '';
        while (!$stream->eof()) {
            try {
                $chunk = $stream->read(self::CHUNK);
            } catch (RuntimeException $e) {
                throw new StoreException("Could not read \"{$object->relativePath}\"", 0, $e);
            }

            if ($chunk === '') {
                if ($stream->eof()) {
                    break;
                }

                throw new StoreException("Could not read \"{$object->relativePath}\" before EOF");
            }

            $bytes .= $chunk;
            if ($maxBytes > 0 && \strlen($bytes) > $maxBytes) {
                // Nothing is stored, exactly as a real store removes its
                // partial output rather than leaving it behind.
                throw new UploadSizeException(
                    "Upload exceeds the {$maxBytes} byte limit for this group",
                );
            }
        }

        $this->objects[$object->relativePath] = $bytes;
        $this->timestamps[$object->relativePath] = $this->clock?->now() ?? new DateTimeImmutable();
        ++$this->writes;

        return new StoreResult(relativePath: $object->relativePath, size: \strlen($bytes));
    }

    #[Override]
    public function delete(File $file): void
    {
        try {
            $set = $this->layout->deletion(new StoredObjectId($file->relativePath));
        } catch (InvalidArgumentException $e) {
            throw new StoreException($e->getMessage(), 0, $e);
        }
        foreach (array_map(strval(...), array_keys($this->objects)) as $path) {
            if ($set->contains($path)) {
                unset($this->objects[$path], $this->timestamps[$path]);
            }
        }
    }

    #[Override]
    public function exists(File $file): bool
    {
        return isset($this->objects[$file->relativePath]);
    }

    #[Override]
    public function size(File $file): ?int
    {
        $bytes = $this->objects[$file->relativePath] ?? null;

        return $bytes === null ? null : \strlen($bytes);
    }

    #[Override]
    public function lastModified(File $file): ?DateTimeImmutable
    {
        return $this->timestamps[$file->relativePath] ?? null;
    }

    #[Override]
    public function stream(File $file): ?StreamInterface
    {
        $bytes = $this->objects[$file->relativePath] ?? null;

        return $bytes === null ? null : $this->streamFactory->createStream($bytes);
    }

    #[Override]
    public function objects(?string $afterPath = null, int $limit = 1000): iterable
    {
        // strval: PHP turns a numeric string key such as "123" into an int
        // (review 1.0 C21), and the order must be the strcmp() order of the
        // cursor, not a numeric one.
        $paths = $this->storedPaths();
        sort($paths, SORT_STRING);

        $yielded = 0;
        foreach ($paths as $path) {
            if ($afterPath !== null && strcmp($path, $afterPath) <= 0) {
                continue;
            }

            yield new StoredObject(
                id: new StoredObjectId($path),
                lastModified: $this->timestamps[$path] ?? null,
                size: \strlen($this->objects[$path]),
            );

            if (++$yielded >= $limit) {
                return;
            }
        }
    }

    /**
     * Removes one object outright, as a test arranging a missing object
     * needs. Not part of any store contract since 0.10: deletion in this
     * package goes through the layout and the quarantine.
     */
    public function deleteObject(StoredObjectId $object): void
    {
        unset($this->objects[$object->relativePath], $this->timestamps[$object->relativePath]);
    }

    #[Override]
    public function quarantine(ObjectSet $objects, DateTimeImmutable $now): ?QuarantinedObject
    {
        $held = [];
        // A numeric path is an integer key of the map (review 1.0 C21, pass 2 N6).
        foreach ($this->storedPaths() as $path) {
            if ($objects->contains($path)) {
                $held[$path] = [$this->objects[$path], $this->timestamps[$path] ?? $now];
                unset($this->objects[$path], $this->timestamps[$path]);
            }
        }

        if ($held === []) {
            return null;
        }

        $token = QuarantinedObject::newToken($now);
        $this->quarantine[$token] = $held;

        return $this->entry($token);
    }

    #[Override]
    public function restore(QuarantinedObject $entry): void
    {
        foreach ($this->quarantine[$entry->token] ?? [] as $path => [$bytes, $timestamp]) {
            if (!isset($this->objects[$path])) {
                $this->objects[$path] = $bytes;
                $this->timestamps[$path] = $timestamp;
            }
        }

        unset($this->quarantine[$entry->token]);
    }

    #[Override]
    public function purge(QuarantinedObject $entry): void
    {
        unset($this->quarantine[$entry->token]);
    }

    #[Override]
    public function quarantined(?string $afterToken = null, int $limit = 1000): iterable
    {
        $tokens = array_keys($this->quarantine);
        sort($tokens, SORT_STRING);

        $yielded = 0;
        foreach ($tokens as $token) {
            if ($afterToken !== null && strcmp($token, $afterToken) <= 0) {
                continue;
            }

            yield $this->entry($token);

            if (++$yielded >= $limit) {
                return;
            }
        }
    }

    #[Override]
    public function quarantineProblem(): ?string
    {
        return null;
    }

    /**
     * @param non-empty-string $relativePath
     */
    public function bytesAt(string $relativePath): ?string
    {
        return $this->objects[$relativePath] ?? null;
    }

    /**
     * @return list<non-empty-string>
     */
    public function paths(): array
    {
        return $this->storedPaths();
    }

    /**
     * @return list<non-empty-string>
     */
    private function storedPaths(): array
    {
        return array_map(
            static fn(int|string $path): string => (new StoredObjectId(strval($path)))->relativePath,
            array_keys($this->objects),
        );
    }

    /**
     * How many times {@see self::write()} completed — the assertion that catches
     * a facade writing twice, or writing before it rejected an upload.
     *
     * @return int<0, max>
     */
    public function writeCount(): int
    {
        return $this->writes;
    }

    /**
     * Simulates an object changing behind the package's back, which is what
     * `verify` and the `content()` cap exist to cope with — or, at a new path,
     * an object appearing there. A new object is stamped like a write; an
     * existing one keeps its timestamp.
     *
     * @param non-empty-string $relativePath
     */
    public function corrupt(string $relativePath, string $bytes): void
    {
        $this->objects[$relativePath] = $bytes;
        $this->timestamps[$relativePath] ??= $this->clock?->now() ?? new DateTimeImmutable();
    }

    /**
     * Back-dates an object, so a test can make it older than a sweep's
     * minimum age without moving the clock every other object reads.
     *
     * @param non-empty-string $relativePath
     */
    public function touch(string $relativePath, DateTimeImmutable $lastModified): void
    {
        if (isset($this->objects[$relativePath])) {
            $this->timestamps[$relativePath] = $lastModified;
        }
    }

    /**
     * @param non-empty-string $relativePath
     */
    public function isQuarantined(string $relativePath): bool
    {
        foreach ($this->quarantine as $held) {
            if (isset($held[$relativePath])) {
                return true;
            }
        }

        return false;
    }

    public function clear(): void
    {
        $this->objects = [];
        $this->timestamps = [];
        $this->quarantine = [];
        $this->writes = 0;
    }

    /**
     * @param non-empty-string $token
     */
    private function entry(string $token): QuarantinedObject
    {
        return new QuarantinedObject(
            $token,
            array_map(
                static fn(string $path): StoredObjectId => new StoredObjectId($path),
                array_map(strval(...), array_keys($this->quarantine[$token] ?? [])),
            ),
        );
    }

    private const int CHUNK = 262_144;
}
