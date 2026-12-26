<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Store;

use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StoredObjectId::class)]
final class StoredObjectIdTest
{
    public function keepsAValidRelativePath(): void
    {
        Assert::same((new StoredObjectId('a/b/c/original.png'))->relativePath, 'a/b/c/original.png');
    }

    public function equalityIsByPath(): void
    {
        Assert::true((new StoredObjectId('a/b'))->equals(new StoredObjectId('a/b')));
        Assert::false((new StoredObjectId('a/b'))->equals(new StoredObjectId('a/c')));
    }

    /**
     * Paths are always generated, never taken from a request — but this type is
     * what makes that checkable, so a wrong row in a database still cannot walk
     * out of the store root.
     */
    #[DataProvider('invalidPathProvider')]
    public function rejectsAnythingThatCouldEscapeTheRoot(string $path): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessageContaining('Invalid stored object path');

        new StoredObjectId($path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPathProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'absolute' => ['/etc/passwd'];
        yield 'leading traversal' => ['../secret'];
        yield 'inner traversal' => ['a/../../etc/passwd'];
        yield 'trailing traversal' => ['a/b/..'];
        yield 'only traversal' => ['..'];
        yield 'NUL byte' => ["a\0b"];
        yield 'backslash' => ['a\\b'];
        yield 'windows traversal' => ['..\\..\\secret'];
    }

    /**
     * Dots inside a longer segment are an ordinary name, not traversal:
     * rejecting them would break real filenames.
     */
    #[DataProvider('validPathProvider')]
    public function acceptsOrdinaryNamesThatMerelyContainDots(string $path): void
    {
        Assert::same((new StoredObjectId($path))->relativePath, $path);
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function validPathProvider(): iterable
    {
        yield 'trailing dots in a segment' => ['a/b../c'];
        yield 'leading dots in a segment' => ['a/..b/c'];
        yield 'a hidden file' => ['a/.hidden'];
        yield 'many dots' => ['a/.../b'];
        yield 'a single segment' => ['original.bin'];
    }

    /**
     * One object has one spelling: `a//b` and `a/./b` name the file `a/b` does,
     * and two rows of the blob ledger would then stand for one object.
     */
    #[DataProvider('secondSpellingProvider')]
    public function aSecondSpellingOfAPathIsRefused(string $path): void
    {
        Assert::false(StoredObjectId::isValid($path));

        Expect::exception(InvalidArgumentException::class)->withMessageContaining('Invalid stored object path');

        new StoredObjectId($path);
    }

    public static function secondSpellingProvider(): iterable
    {
        yield 'an empty segment' => ['a//b'];
        yield 'a dot segment' => ['a/./b'];
        yield 'a leading dot segment' => ['./a'];
        yield 'a trailing dot segment' => ['a/.'];
        yield 'a trailing slash' => ['a/b/'];
        yield 'longer than a row can hold' => [str_repeat('a', 513)];
        yield 'not UTF-8' => ["a/\xFF"];
    }

    #[DataProvider('ordinaryPathProvider')]
    public function whatOnlyLooksLikeOneIsAccepted(string $path): void
    {
        Assert::true(StoredObjectId::isValid($path));
        Assert::same((new StoredObjectId($path))->relativePath, $path);
    }

    public static function ordinaryPathProvider(): iterable
    {
        yield 'a hidden name' => ['a/.hidden'];
        yield 'a name of three dots' => ['a/.../b'];
        yield 'dots inside a name' => ['a..b/c.'];
        yield 'a line break in a name' => ["a/b\nc"];
        yield 'the longest path' => [str_repeat('a', 512)];
        yield 'characters, not bytes' => [str_repeat('ж', 512)];
    }
}
