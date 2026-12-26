<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Store\FileSystem;

use Rasuvaeff\Yii3Filestorage\Store\FileSystem\InventoryWalk;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Files\FileHelper;

/**
 * The walk itself, with the directory listing counted: what a resumed page
 * opens is the one thing the store's own tests cannot see.
 */
#[Test]
#[Covers(InventoryWalk::class)]
final class InventoryWalkTest
{
    private string $root;

    /** @var list<string> Directories listed, relative to the root; '' is the root. */
    private array $listed = [];

    #[BeforeTest]
    public function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/inventory-walk-' . bin2hex(random_bytes(6));
        $this->listed = [];
        foreach (['a/1.txt', 'a/sub/2.txt', 'b/3.txt', 'b/sub/4.txt', 'b/sub/5.txt', 'b/tail/6.txt', 'c/7.txt'] as $path) {
            FileHelper::ensureDirectory(\dirname($this->root . '/' . $path));
            file_put_contents($this->root . '/' . $path, 'x');
        }
    }

    #[AfterTest]
    public function tearDown(): void
    {
        if (is_dir($this->root)) {
            FileHelper::removeDirectory($this->root);
        }
    }

    public function withoutACursorEveryDirectoryIsListedOnce(): void
    {
        Assert::same($this->paths(), ['a/1.txt', 'a/sub/2.txt', 'b/3.txt', 'b/sub/4.txt', 'b/sub/5.txt', 'b/tail/6.txt', 'c/7.txt']);
        Assert::same($this->listed, ['', 'a', 'a/sub', 'b', 'b/sub', 'b/tail', 'c']);
    }

    /**
     * Review 1.0 B10: resuming a page listed everything before the cursor
     * again. A subtree that sorts wholly before the cursor is not opened, and
     * the files before it are not even looked at.
     */
    public function aResumedWalkOpensOnlyTheCursorsOwnPathAndWhatFollows(): void
    {
        Assert::same($this->paths(after: 'b/sub/4.txt'), ['b/sub/4.txt', 'b/sub/5.txt', 'b/tail/6.txt', 'c/7.txt']);
        Assert::same($this->listed, ['', 'b', 'b/sub', 'b/tail', 'c']);
    }

    public function aCursorPastADirectorySkipsItWhole(): void
    {
        Assert::same($this->paths(after: 'b/tail/6.txt'), ['b/tail/6.txt', 'c/7.txt']);
        Assert::same($this->listed, ['', 'b', 'b/tail', 'c']);
    }

    public function aCursorPastEverythingListsOnlyTheRoot(): void
    {
        Assert::same($this->paths(after: 'z'), []);
        Assert::same($this->listed, ['']);
    }

    /**
     * The same cut for a walk that starts below the root, as the owned
     * prefixes do: the cursor is compared with the full relative path.
     */
    public function aWalkBelowTheRootComparesFullPaths(): void
    {
        $walk = $this->walk();
        $paths = [...$walk->paths($this->root . '/b', 'b', 'b/sub/5.txt')];

        Assert::same($paths, ['b/sub/5.txt', 'b/tail/6.txt']);
        Assert::same($this->listed, ['b', 'b/sub', 'b/tail']);
    }

    #[DataProvider('subtreeProvider')]
    public function aSubtreeIsBeforeTheCursorOnlyWhenAllOfItIs(string $relative, string $after, bool $expected): void
    {
        Assert::same(InventoryWalk::wholeSubtreeIsBefore($relative, $after), $expected);
    }

    public static function subtreeProvider(): iterable
    {
        yield 'a directory before the cursor' => ['a', 'b/x', true];
        yield 'the directory the cursor is in' => ['b', 'b/x', false];
        yield 'a parent of the cursor' => ['b', 'b/sub/x', false];
        yield 'a directory after the cursor' => ['c', 'b/x', false];
        yield 'a file before the cursor' => ['b/3.txt', 'b/sub/4.txt', true];
        yield 'the cursor itself' => ['b/x', 'b/x', false];
        yield 'a name the cursor only starts with' => ['b/su', 'b/sub/x', true];
        // `.` is 0x2E and `/` is 0x2F: the file sorts before everything in
        // the directory of the same stem, and the other way round it does not.
        yield 'a file beside a directory of the same stem' => ['a.txt', 'a/x', true];
        yield 'a directory beside a file of the same stem' => ['a', 'a.txt', false];
    }

    /**
     * A name that is passed over does not end the directory: what sorts after
     * it is still listed.
     */
    public function whatFollowsASkippedNameIsStillListed(): void
    {
        file_put_contents($this->root . '/c/.hidden', 'x');
        file_put_contents($this->root . '/c/6.txt.part', 'x');
        if (\DIRECTORY_SEPARATOR !== '\\') {
            file_put_contents($this->root . '/c/6\\b.txt', 'x');
        }
        if (!@symlink($this->root . '/a', $this->root . '/c/6-link')) {
            Assert::same(\PHP_OS_FAMILY, 'Windows', 'symlink() unexpectedly failed');
        }

        Assert::same([...(new InventoryWalk('.part'))->paths($this->root . '/c', 'c')], ['c/7.txt']);
    }

    public function aDirectoryThatCannotBeListedIsEmpty(): void
    {
        $walk = new InventoryWalk('.part', static fn(string $directory): array|false => false);

        Assert::same([...$walk->paths($this->root, '')], []);
    }

    public function stagingFilesAreNotObjects(): void
    {
        file_put_contents($this->root . '/c/8.txt.part', 'x');
        file_put_contents($this->root . '/c/9.txt.tmp', 'x');

        Assert::same([...(new InventoryWalk('.part'))->paths($this->root . '/c', 'c')], ['c/7.txt', 'c/9.txt.tmp']);
        Assert::same([...(new InventoryWalk('.tmp'))->paths($this->root . '/c', 'c')], ['c/7.txt', 'c/8.txt.part']);
    }

    /**
     * @return list<string>
     */
    private function paths(?string $after = null): array
    {
        return [...$this->walk()->paths($this->root, '', $after)];
    }

    private function walk(): InventoryWalk
    {
        return new InventoryWalk('.part', function (string $directory): array|false {
            $this->listed[] = ltrim(substr($directory, \strlen($this->root)), '/');

            return scandir($directory);
        });
    }

    /**
     * A name no object can have is somebody else's file. Listing it would
     * throw from the middle of the walk and end `gc --orphans` on every run.
     */
    public function aPathNoObjectCanHaveIsPassedOver(): void
    {
        $deep = implode('/', array_fill(0, 3, str_repeat('d', 200)));
        FileHelper::ensureDirectory($this->root . '/c/' . $deep);
        file_put_contents($this->root . '/c/' . $deep . '/8.txt', 'x');
        file_put_contents($this->root . '/c/9.txt', 'x');

        Assert::same([...(new InventoryWalk('.part'))->paths($this->root . '/c', 'c')], ['c/7.txt', 'c/9.txt']);
    }
}
