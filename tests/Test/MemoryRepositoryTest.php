<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Test;

use DateTimeImmutable;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Test\MemoryRepository;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(MemoryRepository::class)]
final class MemoryRepositoryTest
{
    private MemoryRepository $repository;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->repository = new MemoryRepository();
    }

    public function savesAndFindsByIdentifier(): void
    {
        $file = $this->file('a');

        $this->repository->save($file);

        Assert::same($this->repository->find('a')?->id, 'a');
        Assert::same($this->repository->count(), 1);
    }

    /**
     * `null`, not an exception: "not found" is an ordinary answer, consistently
     * with `yiisoft/*` repositories.
     */
    public function findReturnsNullForAnUnknownIdentifier(): void
    {
        Assert::null($this->repository->find('nope'));
    }

    public function savingTheSameIdentifierReplacesTheRow(): void
    {
        $this->repository->save($this->file('a', originalName: 'first.txt'));
        $this->repository->save($this->file('a', originalName: 'second.txt'));

        Assert::same($this->repository->find('a')?->originalName, 'second.txt');
        Assert::same($this->repository->count(), 1);
    }

    public function deleteReportsWhetherThereWasAnything(): void
    {
        $this->repository->save($this->file('a'));

        Assert::true($this->repository->delete('a'));
        Assert::false($this->repository->delete('a'));
        Assert::null($this->repository->find('a'));
    }

    public function allReturnsEveryStoredFile(): void
    {
        $this->repository->save($this->file('a'));
        $this->repository->save($this->file('b'));

        Assert::same(count($this->repository->all()), 2);
    }

    public function clearEmptiesTheRepository(): void
    {
        $this->repository->save($this->file('a'));

        $this->repository->clear();

        Assert::same($this->repository->count(), 0);
        Assert::same($this->repository->all(), []);
    }

    public function filesPagesInIdentifierOrder(): void
    {
        foreach (['c', 'a', 'b', 'd'] as $id) {
            $this->repository->save($this->file($id));
        }

        $ids = array_map(
            static fn(File $file): string => $file->id,
            iterator_to_array($this->repository->files(limit: 2), preserve_keys: false),
        );

        Assert::same($ids, ['a', 'b']);
    }

    public function filesResumesAfterACursor(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $id) {
            $this->repository->save($this->file($id));
        }

        $ids = array_map(
            static fn(File $file): string => $file->id,
            iterator_to_array($this->repository->files(afterId: 'b', limit: 10), preserve_keys: false),
        );

        Assert::same($ids, ['c', 'd']);
    }

    public function updateContentHashRewritesOnlyTheHash(): void
    {
        $this->repository->save($this->file('a', originalName: 'keep.txt'));
        $hash = hash('sha256', 'content');

        Assert::true($this->repository->updateContentHash('a', $hash));

        $file = $this->repository->find('a');
        Assert::same($file?->contentHash, $hash);
        Assert::same($file?->originalName, 'keep.txt');
    }

    public function updateContentHashReportsAMissingRow(): void
    {
        Assert::false($this->repository->updateContentHash('nope', hash('sha256', 'x')));
    }

    public function referencedPathsAreTheRowsInTheGivenDirectoriesOfOneStore(): void
    {
        $this->repository->save($this->file('a'));
        $this->repository->save($this->file('b'));
        $this->repository->save(File::create(
            id: 'elsewhere',
            storeName: 'archive',
            groupName: 'common',
            relativePath: 'common/x/original.txt',
            originalName: 'x',
            size: 1,
            createdAt: new DateTimeImmutable('2026-08-06T12:00:00.000000+00:00'),
        ));

        Assert::same(
            $this->repository->referencedPaths('memory', ['common/a', 'common/x', 'common/none']),
            ['common/a/original.txt'],
        );
        Assert::same($this->repository->referencedPaths('memory', ['common']), [], 'a parent directory is not a match');
    }

    private function file(string $id, string $originalName = 'thing.txt'): File
    {
        return File::create(
            id: $id,
            storeName: 'memory',
            groupName: 'common',
            relativePath: "common/{$id}/original.txt",
            originalName: $originalName,
            size: 1,
            createdAt: new DateTimeImmutable('2026-08-06T12:00:00.000000+00:00'),
        );
    }

    /**
     * PHP turns a numeric-looking array key into an int, so a repository
     * holding ids like "42" would hand strcmp() an integer and page in numeric
     * order — not the order the cursor was issued in. The database backend
     * keeps ids as strings; the double has to behave the same or it hides
     * paging bugs instead of surfacing them.
     */
    public function numericIdsStayStringsWhenPaging(): void
    {
        foreach (['10', '9', '100'] as $id) {
            $this->repository->save($this->file($id));
        }

        $ids = array_map(
            static fn(File $file): string => $file->id,
            iterator_to_array($this->repository->files(null, 10), preserve_keys: false),
        );

        Assert::same($ids, ['10', '100', '9'], 'string order, not numeric');

        $after = iterator_to_array($this->repository->files('10', 10), preserve_keys: false);

        Assert::same(array_map(static fn(File $f): string => $f->id, $after), ['100', '9']);
    }

    public function allReturnsAListNotAMap(): void
    {
        $this->repository->save($this->file('b'));
        $this->repository->save($this->file('a'));

        \assert(method_exists($this->repository, 'all'));
        $all = $this->repository->all();

        Assert::true(array_is_list($all));
        Assert::same(count($all), 2);
    }

    public function filesKeepsToTheGroupsAskedFor(): void
    {
        foreach (['a' => 'avatars', 'b' => 'docs', 'c' => 'avatars', 'd' => 'media'] as $id => $group) {
            $this->repository->save($this->grouped($id, $group));
        }
        $ids = fn(?array $groups, int $limit = 10, ?string $after = null): array => array_map(
            static fn(File $file): string => $file->id,
            iterator_to_array($this->repository->files($after, $limit, $groups), preserve_keys: false),
        );

        Assert::same($ids(['avatars']), ['a', 'c']);
        Assert::same($ids(['avatars', 'media']), ['a', 'c', 'd']);
        Assert::same($ids(['avatars'], 1), ['a'], 'the limit counts what is yielded');
        Assert::same($ids(['avatars'], 10, 'a'), ['c']);
        Assert::same($ids(null), ['a', 'b', 'c', 'd']);
        Assert::same($ids([]), [], 'an empty list is no group, never every group');
    }

    public function findManyAnswersWithTheRowsThatExist(): void
    {
        $this->repository->save($this->grouped('a', 'docs'));
        $this->repository->save($this->grouped('b', 'docs'));

        $found = $this->repository->findMany(['b', 'gone', 'a', 'b']);

        Assert::same(array_map(static fn(File $file): string => $file->id, $found), ['b', 'a']);
        Assert::same($this->repository->findMany([]), []);
    }

    private function grouped(string $id, string $group): File
    {
        return File::create(
            id: $id,
            storeName: 'upload',
            groupName: $group,
            relativePath: "{$group}/{$id}/original.bin",
            originalName: 'x.bin',
            size: 1,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );
    }
}
