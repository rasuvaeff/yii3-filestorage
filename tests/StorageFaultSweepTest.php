<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests;

use DateInterval;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\FaultSweepReport;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Exception\FileNotRemovedException;
use Rasuvaeff\Yii3Filestorage\Exception\FilestorageException;
use Rasuvaeff\Yii3Filestorage\Exception\RemoveException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Id\Uuid7IdGenerator;
use Rasuvaeff\Yii3Filestorage\Mime\FinfoMimeTypeDetector;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Repository\RepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Test\MemoryRepository;
use Rasuvaeff\Yii3Filestorage\Upload;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Yiisoft\Test\Support\Clock\StaticClock;

use function Rasuvaeff\Understudy\when;

/**
 * Fails every call to the repository, the store, the ledger and the body in
 * turn, before and after its effect, alone and in pairs.
 */
#[Test]
#[Covers(Storage::class)]
final class StorageFaultSweepTest
{
    public function aFailedAddNeverLeavesARowWithoutItsObject(): void
    {
        $report = $this->sweep(static function (Faults $faults): void {
            [$storage, $repository, $store] = self::storage($faults);
            $factory = new Psr17Factory();

            try {
                $storage->add(Upload::fromStream(self::body($faults, $factory->createStream('hello')), 'a.txt', $factory));
                self::check($repository->count() === 1 && \count($store->paths()) === 1, 'add() returned a file that is not whole');
            } catch (FilestorageException) {
                self::check($repository->count() === 0 || \count($store->paths()) === 1, 'a row without its object');
            }
        });

        Assert::same($report->operations, ['body.read', 'store.write', 'repository.save', 'repository.find', 'store.delete', 'repository.delete']);
    }

    public function aFailedRemoveTellsWhatIsLeft(): void
    {
        $report = $this->sweep(static function (Faults $faults): void {
            [$storage, $repository, $store] = self::storage($faults);
            $store->corrupt('docs/a/original.txt', 'hello');
            $repository->save(self::file());

            try {
                self::check($storage->remove('f1'), 'remove() did not find the file');
                self::check($repository->count() === 0 && $store->paths() === [], 'remove() left something');
            } catch (FileNotRemovedException) {
                self::check($repository->count() === 1 && $store->paths() !== [], 'something was removed');
            } catch (RemoveException) {
                self::check($repository->count() === 0, 'the row is there');
            } catch (\RuntimeException) {
                self::check(\count(array_keys($faults->fired(), 'repository.delete', strict: true)) === 1
                    && \count($faults->fired()) === 2, 'the outcome could be told');
            }
        });

        Assert::same($report->operations, ['repository.find', 'ledger.find', 'repository.delete', 'store.delete']);
    }

    /** @param \Closure(Faults): void $scenario */
    private function sweep(\Closure $scenario): FaultSweepReport
    {
        return (new FaultSweep(
            failures: ['down' => static fn(string $operation, FaultMode $mode): \Throwable => str_starts_with($operation, 'store.')
                ? new StoreException($operation)
                : new \RuntimeException($operation)],
            depth: 2,
        ))->run($scenario);
    }

    /** @return array{Storage, MemoryRepository, InMemoryStore} */
    private static function storage(Faults $faults): array
    {
        $clock = new StaticClock(new DateTimeImmutable('2026-12-31T12:00:00+00:00'));
        $rows = new MemoryRepository();
        $objects = new InMemoryStore('memory', new Psr17Factory(), $clock);

        $repository = Understudy::for(RepositoryInterface::class);
        when(static fn() => $repository->find(Arg::any()))->answers(static fn(Invocation $call): ?File => $faults->around('repository.find', static fn(): ?File => $rows->find(...$call->args)));
        when(static fn() => $repository->save(Arg::any()))->answers(static fn(Invocation $call) => $faults->around('repository.save', static fn() => $rows->save(...$call->args)));
        when(static fn() => $repository->delete(Arg::any()))->answers(static fn(Invocation $call): bool => $faults->around('repository.delete', static fn(): bool => $rows->delete(...$call->args)));

        $store = Understudy::for(StoreInterface::class);
        Understudy::forwarding($store, $objects);
        when(static fn() => $store->write(Arg::any(), Arg::any(), Arg::any(), Arg::any(), Arg::any()))
            ->answers(static fn(Invocation $call) => $faults->around('store.write', static fn() => $objects->write(...$call->args)));
        when(static fn() => $store->delete(Arg::any()))->answers(static fn(Invocation $call) => $faults->around('store.delete', static fn() => $objects->delete(...$call->args)));

        $ledger = Understudy::for(BlobLedgerInterface::class);
        when(static fn() => $ledger->find(Arg::any()))->answers(static fn() => $faults->around('ledger.find', static fn() => null));

        return [new Storage(
            stores: new StoreRegistry([$store]),
            repository: $repository,
            pathGenerator: new RandomPathGenerator(),
            mimeTypeDetector: new FinfoMimeTypeDetector(),
            idGenerator: new Uuid7IdGenerator($clock),
            policies: new PolicyRegistry(),
            deliveryPolicies: new DeliveryPolicyRegistry(),
            clock: $clock,
            defaultUrlTtl: new DateInterval('PT1H'),
            integrityHashMaxBytes: 1_000,
            ledger: $ledger,
        ), $rows, $objects];
    }

    private static function body(Faults $faults, StreamInterface $body): StreamInterface
    {
        $stream = Understudy::for(StreamInterface::class);
        Understudy::forwarding($stream, $body);
        when(static fn() => $stream->read(Arg::any()))->answers(static fn(Invocation $call): string => $faults->around('body.read', static fn(): string => $body->read(...$call->args)));

        return $stream;
    }

    private static function file(): File
    {
        return File::create(
            id: 'f1',
            storeName: 'memory',
            groupName: 'docs',
            relativePath: 'docs/a/original.txt',
            originalName: 'a.txt',
            size: 5,
            createdAt: new DateTimeImmutable('2026-12-31T12:00:00+00:00'),
        );
    }

    private static function check(bool $holds, string $violation): void
    {
        if (!$holds) {
            throw new SimulationViolation($violation);
        }
    }
}
