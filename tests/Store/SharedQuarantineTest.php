<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Store;

use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\FileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\PublicFileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\MaintenanceStoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\SharedQuarantine;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Files\FileHelper;

use function Rasuvaeff\Understudy\when;

/**
 * An entry in a quarantine does not name its store, so two stores over one
 * quarantine purge each other's entries.
 */
#[Test]
#[Covers(SharedQuarantine::class)]
final class SharedQuarantineTest
{
    private const string ADVICE = '. An entry does not say which store it came from, so each store would purge the '
        . 'other\'s entries by its own rows. Give every store a quarantine of its own.';

    private string $base;
    private Psr17Factory $factory;
    private DateTimeImmutable $now;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/shared-quarantine-' . bin2hex(random_bytes(6));
        $this->factory = new Psr17Factory();
        $this->now = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
    }

    #[AfterTest]
    public function tearDown(): void
    {
        if (is_dir($this->base)) {
            FileHelper::removeDirectory($this->base);
        }
    }

    public function twoLocalStoresOverOneQuarantineDirectoryAreAProblem(): void
    {
        $stores = new StoreRegistry([
            $this->local('a', $this->base . '/q'),
            $this->local('b', $this->base . '/q'),
        ]);

        Assert::same(
            SharedQuarantine::problem($stores),
            'Stores "a" and "b" share the quarantine directory "' . realpath($this->base . '/q') . '"' . self::ADVICE,
        );
    }

    /**
     * Found on an empty quarantine too, and whatever the spelling of the path.
     */
    public function thePathIsComparedAfterItIsResolved(): void
    {
        $stores = new StoreRegistry([
            $this->local('a', $this->base . '/q'),
            $this->local('b', $this->base . '/b/../q/'),
        ]);

        Assert::string((string) SharedQuarantine::problem($stores))->contains('Stores "a" and "b" share the quarantine directory');
    }

    /**
     * A public store wraps a local one; it is not one. Its quarantine is
     * compared all the same — on an empty quarantine nothing else tells.
     */
    #[DataProvider('publicStoreProvider')]
    public function aPublicStoreOverTheSameQuarantineIsAProblem(bool $firstPublic, bool $secondPublic): void
    {
        $a = $this->local('a', $this->base . '/q');
        $b = $this->local('b', $this->base . '/q');
        $stores = new StoreRegistry([
            $firstPublic ? new PublicFileSystemStore($a, 'https://cdn.example.com/a') : $a,
            $secondPublic ? new PublicFileSystemStore($b, 'https://cdn.example.com/b') : $b,
        ]);

        Assert::same(
            SharedQuarantine::problem($stores),
            'Stores "a" and "b" share the quarantine directory "' . realpath($this->base . '/q') . '"' . self::ADVICE,
        );
    }

    public static function publicStoreProvider(): iterable
    {
        yield 'a public store after a local one' => [false, true];
        yield 'a local store after a public one' => [true, false];
        yield 'two public stores' => [true, true];
    }

    public function publicStoresWithQuarantinesOfTheirOwnAreSound(): void
    {
        $stores = new StoreRegistry([
            new PublicFileSystemStore($this->local('a', $this->base . '/qa'), 'https://cdn.example.com/a'),
            new PublicFileSystemStore($this->local('b', $this->base . '/qb'), 'https://cdn.example.com/b'),
        ]);

        Assert::null(SharedQuarantine::problem($stores));
    }

    public function aQuarantineOfItsOwnPerStoreIsSound(): void
    {
        $a = $this->local('a', $this->base . '/qa');
        $b = $this->local('b', $this->base . '/qb');
        $this->orphan($a, 'docs/x/original.bin');
        $this->orphan($b, 'docs/x/original.bin');

        Assert::null(SharedQuarantine::problem(new StoreRegistry([$a, $b])));
    }

    public function oneStoreWithEntriesIsSound(): void
    {
        $a = $this->local('a', $this->base . '/q');
        $this->orphan($a, 'docs/x/original.bin');

        Assert::null(SharedQuarantine::problem(new StoreRegistry([$a])));
    }

    /**
     * Stores of any kind: a token is a timestamp and random digits, so the
     * same one in two listings is one quarantine.
     */
    public function twoStoresListingTheSameEntryAreAProblem(): void
    {
        $a = new InMemoryStore('a', $this->factory);
        $a->corrupt('docs/x/original.bin', 'bytes');
        $entry = $a->quarantine(ObjectSet::tree(new StoredObjectId('docs/x/original.bin')), $this->now);
        $b = Understudy::delegate(MaintenanceStoreInterface::class, new InMemoryStore('b', $this->factory));
        when(static fn(): iterable => $b->quarantined(Arg::any(), Arg::any()))->returns([$entry]);

        Assert::same(
            SharedQuarantine::problem(new StoreRegistry([$a, $b])),
            'Stores "a" and "b" share a quarantine: both list the entry "' . ($entry?->token ?? '') . '"' . self::ADVICE,
        );
    }

    public function onlyTheOldestEntryOfEachStoreIsRead(): void
    {
        $a = Understudy::delegate(MaintenanceStoreInterface::class, new InMemoryStore('a', $this->factory));

        SharedQuarantine::problem(new StoreRegistry([$a]));

        $calls = Understudy::calls(static fn(): iterable => $a->quarantined(Arg::any(), Arg::any()));
        Assert::same(\count($calls), 1);
        Assert::same([$calls[0]->arg('afterToken'), $calls[0]->arg('limit')], [null, 1]);
    }

    public function differentEntriesInTwoStoresAreSound(): void
    {
        $a = new InMemoryStore('a', $this->factory);
        $b = new InMemoryStore('b', $this->factory);
        foreach ([$a, $b] as $store) {
            $store->corrupt('docs/x/original.bin', 'bytes');
            $store->quarantine(ObjectSet::tree(new StoredObjectId('docs/x/original.bin')), $this->now);
        }

        Assert::null(SharedQuarantine::problem(new StoreRegistry([$a, $b])));
    }

    /**
     * A listing that fails is the sweep's to report; the stores after it are
     * still compared.
     */
    public function aQuarantineThatCannotBeListedIsSkipped(): void
    {
        $a = new InMemoryStore('a', $this->factory);
        $a->corrupt('docs/x/original.bin', 'bytes');
        $entry = $a->quarantine(ObjectSet::tree(new StoredObjectId('docs/x/original.bin')), $this->now);
        $broken = Understudy::delegate(MaintenanceStoreInterface::class, new InMemoryStore('broken', $this->factory));
        when(static fn(): iterable => $broken->quarantined(Arg::any(), Arg::any()))->throws(new StoreException('down'));
        $c = Understudy::delegate(MaintenanceStoreInterface::class, new InMemoryStore('c', $this->factory));
        when(static fn(): iterable => $c->quarantined(Arg::any(), Arg::any()))->returns([$entry]);

        Assert::null(SharedQuarantine::problem(new StoreRegistry([$a, $broken])));
        Assert::string((string) SharedQuarantine::problem(new StoreRegistry([$a, $broken, $c])))
            ->contains('Stores "a" and "c" share a quarantine');
    }

    /**
     * A store with no maintenance side has no quarantine to share.
     */
    public function aStoreWithoutMaintenanceIsNotAsked(): void
    {
        $plain = Understudy::for(StoreInterface::class);
        when(static fn(): string => $plain->name())->returns('plain');

        Assert::null(SharedQuarantine::problem(new StoreRegistry([$plain, new InMemoryStore('a', $this->factory)])));
    }

    public function theStoresAfterOneWithoutMaintenanceAreStillCompared(): void
    {
        $plain = Understudy::for(StoreInterface::class);
        when(static fn(): string => $plain->name())->returns('plain');
        $stores = new StoreRegistry([$plain, $this->local('a', $this->base . '/q'), $this->local('b', $this->base . '/q')]);

        Assert::string((string) SharedQuarantine::problem($stores))->contains('Stores "a" and "b" share the quarantine directory');
    }

    public function aLocalStoreWithoutAQuarantineIsSound(): void
    {
        $stores = new StoreRegistry([
            new FileSystemStore('a', $this->base . '/a', $this->factory),
            new FileSystemStore('b', $this->base . '/b', $this->factory),
        ]);

        Assert::null(SharedQuarantine::problem($stores));
    }

    private function local(string $name, string $quarantine): FileSystemStore
    {
        return new FileSystemStore($name, $this->base . '/' . $name, $this->factory, quarantinePath: $quarantine);
    }

    private function orphan(FileSystemStore $store, string $path): void
    {
        $absolute = $this->base . '/' . $store->name() . '/' . $path;
        FileHelper::ensureDirectory(\dirname($absolute));
        file_put_contents($absolute, 'bytes');
        $store->quarantine(ObjectSet::tree(new StoredObjectId($path)), $this->now);
    }
}
