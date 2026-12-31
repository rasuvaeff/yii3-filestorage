<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Command;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Command\ApplicationRowRelease;
use Rasuvaeff\Yii3Filestorage\Command\BackfillHashCommand;
use Rasuvaeff\Yii3Filestorage\Command\BlobCollection;
use Rasuvaeff\Yii3Filestorage\Command\CheckCommand;
use Rasuvaeff\Yii3Filestorage\Command\GcCommand;
use Rasuvaeff\Yii3Filestorage\Command\GcLookups;
use Rasuvaeff\Yii3Filestorage\Command\Json;
use Rasuvaeff\Yii3Filestorage\Command\OrphanSweep;
use Rasuvaeff\Yii3Filestorage\Command\QuarantineSweep;
use Rasuvaeff\Yii3Filestorage\Command\StatCommand;
use Rasuvaeff\Yii3Filestorage\Command\VerifyCommand;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Test\MemoryRepository;
use Rasuvaeff\Yii3Filestorage\Upload;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Test\Support\Clock\StaticClock;

use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(Json::class)]
#[Covers(StatCommand::class)]
#[Covers(VerifyCommand::class)]
#[Covers(GcCommand::class)]
#[Covers(ApplicationRowRelease::class)]
#[Covers(BlobCollection::class)]
#[Covers(GcLookups::class)]
#[Covers(OrphanSweep::class)]
#[Covers(QuarantineSweep::class)]
final class JsonOutputTest
{
    private Psr17Factory $factory;
    private InMemoryStore $store;
    private MemoryRepository $repository;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->store = new InMemoryStore('memory', $this->factory, new StaticClock(new \DateTimeImmutable('2026-01-01T00:00:00+00:00')));
        $this->repository = new MemoryRepository();
    }

    /** stdout is exactly one JSON object — the whole point for a dashboard. */
    public function statEmitsOneJsonObject(): void
    {
        $this->storeFile('a', 'docs');
        $this->storeFile('b', 'docs');

        $decoded = $this->jsonOutput(new StatCommand($this->repository), ['--format' => 'json']);

        Assert::same($decoded['total'], ['files' => 2, 'bytes' => 10]);
        Assert::same($decoded['groups'], [['group' => 'docs', 'files' => 2, 'bytes' => 10]]);
        Assert::same($decoded['distinctObjects'], 2);
        Assert::same($decoded['sharedRows'], 0);
        Assert::false($decoded['scoped']);
        Assert::true(\is_array($decoded['log']));
    }

    /** Scoped: the logical half only — physical keys absent, not zero. */
    public function statScopedEmitsTheLogicalHalfOnly(): void
    {
        $this->storeFile('a', 'docs');

        $decoded = $this->jsonOutput(
            new StatCommand($this->repository, $this->tenantScope()),
            ['--format' => 'json'],
        );

        Assert::true($decoded['scoped']);
        Assert::same($decoded['groups'], [['group' => 'docs', 'files' => 1, 'bytes' => 5]]);
        Assert::same($decoded['total'], ['files' => 1, 'bytes' => 5]);
        Assert::true(\array_key_exists('distinctObjects', $decoded) && $decoded['distinctObjects'] === null);
        Assert::true(\array_key_exists('sharedRows', $decoded) && $decoded['sharedRows'] === null);
        Assert::true(\array_key_exists('sharedBytes', $decoded) && $decoded['sharedBytes'] === null);
    }

    public function statWithNothingStoredStillReports(): void
    {
        $decoded = $this->jsonOutput(new StatCommand($this->repository), ['--format' => 'json']);

        Assert::false($decoded['scoped']);
        Assert::same($decoded['total'], ['files' => 0, 'bytes' => 0]);
        Assert::same($decoded['groups'], []);
        // The unscoped empty report keeps the physical keys at zero — a
        // consumer parses one schema, not two.
        Assert::same($decoded['distinctObjects'], 0);
        Assert::same($decoded['sharedRows'], 0);
        Assert::same($decoded['sharedBytes'], 0);
    }

    /**
     * A healthy file produces no problem, and skipping it must not stop the
     * verification: the rows behind it are still checked, in id order.
     */
    public function verifyChecksEveryRowAfterTheHealthyOnes(): void
    {
        $healthy = $this->storeFile('a', 'docs');
        $this->repository->save(File::create(
            id: $healthy->id,
            storeName: $healthy->storeName,
            groupName: $healthy->groupName,
            relativePath: $healthy->relativePath,
            originalName: $healthy->originalName,
            size: $healthy->size,
            createdAt: $healthy->createdAt,
            contentHash: hash('sha256', 'hello'),
        ));
        $this->repository->save(File::create(
            id: 'b',
            storeName: 'memory',
            groupName: 'docs',
            relativePath: 'docs/ab/cd/ghost',
            originalName: 'g.txt',
            size: 5,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            contentHash: hash('sha256', 'whatever it was'),
        ));
        $tampered = $this->storeFile('c', 'docs');
        $this->store->corrupt($tampered->relativePath, 'tampered');
        $this->repository->save(File::create(
            id: 'c',
            storeName: 'memory',
            groupName: 'docs',
            relativePath: $tampered->relativePath,
            originalName: 'a.txt',
            size: 5,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            contentHash: hash('sha256', 'original'),
        ));

        $decoded = $this->jsonOutput(
            new VerifyCommand(new StoreRegistry([$this->store]), $this->repository),
            ['--format' => 'json', '--deep' => true],
        );

        Assert::same($decoded['checked'], 3);
        Assert::same($decoded['missing'], 1);
        Assert::same($decoded['corrupt'], 1);
    }

    /**
     * Text mode is text: no JSON object may leak into the report a human
     * reads.
     */
    public function verifyTextModeEmitsNoJson(): void
    {
        $this->storeFile('a', 'docs');

        $tester = new CommandTester(new VerifyCommand(new StoreRegistry([$this->store]), $this->repository));
        $tester->execute(['--deep' => true]);

        Assert::false(str_contains($tester->getDisplay(), '"checked"'), 'no JSON object in text output');
    }

    /**
     * The two problem kinds are counted separately: one of each must not
     * collapse into a single bucket.
     */
    public function verifyJsonCountsMissingAndCorruptSeparately(): void
    {
        $this->repository->save($this->row('a', 'docs'));
        $tampered = $this->storeFile('b', 'docs');
        $this->store->corrupt($tampered->relativePath, 'tampered');
        $this->repository->save(File::create(
            id: 'b',
            storeName: 'memory',
            groupName: 'docs',
            relativePath: $tampered->relativePath,
            originalName: 'a.txt',
            size: 5,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            contentHash: hash('sha256', 'original'),
        ));

        $decoded = $this->jsonOutput(
            new VerifyCommand(new StoreRegistry([$this->store]), $this->repository),
            ['--format' => 'json', '--deep' => true],
        );

        Assert::same($decoded['missing'], 1);
        Assert::same($decoded['corrupt'], 1);
    }

    public function verifyCountsItsProblems(): void
    {
        $this->storeFile('a', 'docs');
        // A row whose object is gone.
        $this->repository->save($this->row('ghost', 'docs'));
        // A row whose object is there but holds other bytes.
        $tampered = $this->storeFile('tampered', 'docs');
        $this->store->corrupt($tampered->relativePath, 'tampered');
        $this->repository->save(File::create(
            id: 'tampered',
            storeName: 'memory',
            groupName: 'docs',
            relativePath: $tampered->relativePath,
            originalName: 'a.txt',
            size: 5,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            contentHash: hash('sha256', 'original'),
        ));

        $decoded = $this->jsonOutput(
            new VerifyCommand(new StoreRegistry([$this->store]), $this->repository),
            ['--format' => 'json', '--deep' => true],
            $raw,
        );

        Assert::same($decoded['checked'], 3);
        Assert::same($decoded['missing'], 1);
        Assert::same($decoded['corrupt'], 1);
        Assert::same($decoded['problems'][0]['id'] ?? null, 'ghost');
        Assert::same($decoded['problems'][0]['problem'] ?? null, 'missing');
        Assert::same($decoded['problems'][0]['relativePath'] ?? null, 'docs/ab/cd/ghost');
        // Unescaped slashes in the raw body — the encoding flags are part of
        // the output's shape.
        Assert::true(str_contains($raw, 'docs/ab/cd/ghost'));
        Assert::false(str_contains($raw, '\\\\/'));
    }

    /**
     * The success run emits the same schema with zeroed counters — a dashboard
     * parses one shape, and a dropped key on the happy path is exactly the
     * kind of drift nobody notices until a consumer breaks.
     */
    public function verifySuccessEmitsTheMachineObject(): void
    {
        $this->storeFile('a', 'docs');

        $decoded = $this->jsonOutput(
            new VerifyCommand(new StoreRegistry([$this->store]), $this->repository),
            ['--format' => 'json'],
        );

        Assert::same($decoded['deep'], expected: false);
        Assert::same($decoded['limit'], 10_000);
        Assert::same($decoded['checked'], 1);
        Assert::true($decoded['ok']);
        Assert::null($decoded['nextCursor'], 'the last row was checked');
        Assert::same($decoded['missing'], 0);
        Assert::same($decoded['corrupt'], 0);
        Assert::same($decoded['problems'], []);
    }

    public function checkReportsItsShape(): void
    {
        $this->storeFile('a', 'docs');

        $decoded = $this->jsonOutput(
            new CheckCommand(
                new StoreRegistry([$this->store]),
                $this->repository,
                new PolicyRegistry(),
                new DeliveryPolicyRegistry(),
            ),
            ['--format' => 'json'],
        );

        Assert::true($decoded['ok']);
        Assert::same($decoded['stores'][0]['name'] ?? null, 'memory');
        Assert::same($decoded['stores'][0]['class'] ?? null, InMemoryStore::class);
        Assert::true($decoded['stores'][0]['default'] ?? false);
        Assert::same($decoded['stores'][0]['capabilities'] ?? null, ['maintenance']);
        Assert::same($decoded['groups'][0]['group'] ?? null, '*');
    }

    /**
     * The enabled-checks are load-bearing in the other direction too: a
     * mutant that emits the object in text mode would break every consumer
     * parsing the human output.
     */
    public function textModeEmitsNoJson(): void
    {
        $this->storeFile('a', 'docs');
        $clock = new StaticClock(new \DateTimeImmutable('2026-01-01T00:00:00+00:00'));

        $commands = [
            new StatCommand($this->repository),
            new VerifyCommand(new StoreRegistry([$this->store]), $this->repository),
            new GcCommand(new StoreRegistry([$this->store]), $this->repository, $clock),
            new CheckCommand(new StoreRegistry([$this->store]), $this->repository, new PolicyRegistry(), new DeliveryPolicyRegistry()),
        ];

        foreach ($commands as $command) {
            $tester = new CommandTester($command);
            $tester->execute([]);
            Assert::false(
                (bool) preg_match('/\A\{.*\}\z/s', trim($tester->getDisplay())),
                $command::class . ' must not emit JSON without --format=json',
            );
        }
    }

    /** The scoped orphan-sweep refusal is an error object, not decorated text. */
    /**
     * One envelope for every command that reports: a script reads the same
     * four keys whatever it ran, and a key never comes and goes with the mode.
     */
    #[DataProvider('envelopeProvider')]
    public function everyReportHasTheSameEnvelopeInEveryMode(string $command, array $options, array $keys): void
    {
        $this->storeFile('a', 'docs');
        $stores = new StoreRegistry([$this->store]);
        $clock = new StaticClock(new \DateTimeImmutable('2026-01-01T00:00:00+00:00'));

        $decoded = $this->jsonOutput(match ($command) {
            'stat' => new StatCommand($this->repository),
            'scoped stat' => new StatCommand($this->repository, $this->tenantScope()),
            'verify' => new VerifyCommand($stores, $this->repository),
            'gc' => new GcCommand($stores, $this->repository, $clock),
        }, $options + ['--format' => 'json']);

        Assert::same(array_keys($decoded), $keys);
    }

    public static function envelopeProvider(): iterable
    {
        $stat = ['ok', 'errors', 'scoped', 'groups', 'total', 'distinctObjects', 'sharedRows', 'sharedBytes', 'windowed', 'nextCursor', 'log'];
        yield 'stat' => ['stat', [], $stat];
        yield 'stat under a tenant' => ['scoped stat', [], $stat];
        yield 'stat with nothing left' => ['stat', ['--after' => 'z'], $stat];
        yield 'verify' => ['verify', [], [
            'ok', 'errors', 'deep', 'limit', 'checked', 'missing', 'corrupt', 'unreadable', 'problems', 'nextCursor', 'log',
        ]];
        $gc = [
            'ok', 'errors', 'applied', 'releasedRows', 'blobsCollected', 'orphanObjects', 'orphansTooNew', 'orphansUndated',
            'objectsScanned', 'orphanSweepSkipped', 'abandonedPartials', 'quarantine', 'nextCursor', 'log',
        ];
        yield 'gc' => ['gc', [], $gc];
        yield 'gc with the sweep' => ['gc', ['--orphans' => true], $gc];
        yield 'gc refused' => ['gc', ['--min-age' => 'soon'], $gc];
    }

    /**
     * A caller that loops until `nextCursor` is null used to have `lastId`,
     * which never was.
     */
    public function verifyHandsOutACursorUntilTheLastRow(): void
    {
        $this->storeFile('a', 'docs');
        $this->storeFile('b', 'docs');
        $verify = fn(array $options): array => $this->jsonOutput(
            new VerifyCommand(new StoreRegistry([$this->store]), $this->repository),
            $options + ['--format' => 'json', '--limit' => '1'],
        );

        Assert::same($verify([])['nextCursor'], ['store' => null, 'after' => 'a']);
        Assert::null($verify(['--after' => 'a'])['nextCursor']);
    }

    /**
     * The same for the hashes: the row is left without one, the next row gets
     * its own, and the exit code says that work was left undone.
     */
    public function backfillPassesOverARowItsStoreCannotRead(): void
    {
        $this->storeFile('a', 'docs');
        $this->storeFile('b', 'docs');
        $store = Understudy::delegate(StoreInterface::class, $this->store);
        when(static fn(): ?StreamInterface => $store->stream(Arg::any()))->answers(
            fn(Invocation $call): ?StreamInterface => $call->arg('file')->id === 'a'
                ? throw new StoreException('the bucket is unreachable')
                : $this->store->stream($call->arg('file')),
        );
        $tester = new CommandTester(new BackfillHashCommand(new StoreRegistry([$store]), $this->repository));

        $status = $tester->execute(['--apply' => true]);

        Assert::same($status, Command::FAILURE);
        Assert::string($tester->getDisplay())->contains('unreadable: a');
        Assert::null($this->repository->find('a')?->contentHash);
        Assert::true($this->repository->find('b')?->contentHash !== null);
    }

    /**
     * A store that cannot tell throws. One such row is reported and the run
     * goes on; it is not called missing.
     */
    public function verifyReportsARowItsStoreCannotAnswerFor(): void
    {
        $this->storeFile('a', 'docs');
        $this->storeFile('b', 'docs');
        $store = Understudy::delegate(StoreInterface::class, $this->store);
        when(static fn(): bool => $store->exists(Arg::any()))->answers(
            fn(Invocation $call): bool => $call->arg('file')->id === 'a'
                ? throw new StoreException('the bucket is unreachable')
                : $this->store->exists($call->arg('file')),
        );

        $decoded = $this->jsonOutput(new VerifyCommand(new StoreRegistry([$store]), $this->repository), ['--format' => 'json']);

        Assert::false($decoded['ok']);
        Assert::same($decoded['checked'], 2);
        Assert::same($decoded['unreadable'], 1);
        Assert::same($decoded['problems'], [[
            'id' => 'a',
            'storeName' => $this->store->name(),
            'relativePath' => (string) $this->repository->find('a')?->relativePath,
            'problem' => 'unreadable',
        ]]);
    }

    public function gcScopedRefusalIsAJsonError(): void
    {
        $decoded = $this->jsonOutput(
            new GcCommand(
                new StoreRegistry([$this->store]),
                $this->repository,
                new StaticClock(new \DateTimeImmutable('2026-01-01T00:00:00+00:00')),
                null,
                $this->tenantScope(),
            ),
            ['--format' => 'json', '--orphans' => true],
        );

        Assert::false($decoded['applied']);
        Assert::false($decoded['ok']);
        Assert::string($decoded['errors'][0] ?? null)->contains('Refusing --orphans');
        Assert::true(\is_array($decoded['log']));
    }

    public function gcReportsItsCounts(): void
    {
        $this->storeFile('a', 'docs');

        $decoded = $this->jsonOutput(
            new GcCommand(new StoreRegistry([$this->store]), $this->repository, new StaticClock(new \DateTimeImmutable('2026-01-01T00:00:00+00:00'))),
            ['--format' => 'json'],
        );

        Assert::false($decoded['applied']);
        // No ledger and no --orphans: both halves are null ("not counted").
        Assert::null($decoded['blobsCollected']);
        Assert::null($decoded['orphanObjects']);
    }

    /**
     * The machine object is the whole stdout: a decorated note or a table on
     * the same stream would make the output unparseable. The raw display is
     * handed back too — escaping lives only in it, a decoded value cannot
     * see the difference.
     *
     * @param array<string, mixed>|null $raw
     *
     * @return array<string, mixed>
     */
    private function jsonOutput(Command $command, array $arguments, ?string &$raw = null): array
    {
        $tester = new CommandTester($command);
        $tester->execute($arguments);
        $raw = trim($tester->getDisplay());

        Assert::true((bool) preg_match('/\A\{.*\}\z/s', $raw), "stdout must be one JSON object, got: {$raw}");

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, associative: true);

        return $decoded;
    }

    private function tenantScope(): FileScopeProviderInterface
    {
        $scopes = \Rasuvaeff\Understudy\Understudy::for(FileScopeProviderInterface::class);
        \Rasuvaeff\Understudy\when(static fn(): ?string => $scopes->currentScopeId())->returns('tenant-a');

        return $scopes;
    }

    private function storeFile(string $id, string $group): File
    {
        $result = $this->store->write(
            Upload::fromStream($this->factory->createStream('hello'), 'a.txt', $this->factory),
            $group,
            new \Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator(),
        );
        $file = File::create(
            id: $id,
            storeName: 'memory',
            groupName: $group,
            relativePath: $result->relativePath,
            originalName: 'a.txt',
            size: 5,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );
        $this->repository->save($file);

        return $file;
    }

    private function row(string $id, string $group): File
    {
        return File::create(
            id: $id,
            storeName: 'memory',
            groupName: $group,
            relativePath: 'docs/ab/cd/ghost',
            originalName: 'g.txt',
            size: 5,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );
    }
}
