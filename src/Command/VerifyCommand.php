<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use Override;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Checks that every row still has the bytes it claims.
 *
 * The failure this looks for is the one the whole package is arranged to
 * prevent and can still be produced from outside it: somebody empties a bucket,
 * a restore brings back a database without its objects, a migration copies rows
 * and not files. None of that is detectable at read time except as a 404 to a
 * user.
 *
 * Read-only by construction — it has no `--apply` because there is nothing safe
 * to do automatically. What to do about a row without bytes is a judgement
 * call: restore, re-upload, or delete the row.
 *
 * `--deep` also re-reads each object and compares the hash, which catches
 * corruption that a size check cannot. It costs a full read of everything.
 * A read that stops before EOF — a transient network error on a remote store
 * — is reported as `unreadable`, never as `corrupt`: the bytes may be fine.
 * A complete read whose length differs from the row is `corrupt`.
 *
 * @api
 */
#[AsCommand(name: 'filestorage:verify', description: 'Check that every file row still has its object')]
final class VerifyCommand extends Command
{
    /**
     * Built by the container. The command's name, options, exit codes and
     * JSON are the contract; what it is built from is not.
     *
     * @internal
     */
    public function __construct(
        private readonly StoreRegistry $stores,
        private readonly MaintenanceRepositoryInterface $repository,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        Json::configure($this);
        $this
            ->addOption('deep', null, InputOption::VALUE_NONE, 'Also re-read each object and compare its hash')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Resume after this file id')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many rows', '10000');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $log = [];
        $io = Json::style($input, $output, $log);
        $deep = (bool) ($input->getOptions()['deep'] ?? false);
        $limit = Numbers::positive($input, 'limit') ?? 1;
        $after = $this->stringOption($input, 'after');

        $checked = 0;
        $missing = 0;
        $mismatched = 0;
        $unreadable = 0;
        $last = null;

        /** @var list<array{id: string, storeName: string, relativePath: string, problem: string}> $problems */
        $problems = [];

        while ($checked < $limit) {
            $page = iterator_to_array($this->repository->files($after, max(1, min(500, $limit - $checked))), preserve_keys: false);
            if ($page === []) {
                break;
            }

            foreach ($page as $file) {
                $checked++;
                $last = $file->id;
                $after = $file->id;

                $problem = $this->inspect($file, $deep);
                if ($problem === null) {
                    continue;
                }

                match ($problem) {
                    'missing' => $missing++,
                    'corrupt' => $mismatched++,
                    'unreadable' => $unreadable++,
                };
                $problems[] = [
                    'id' => $file->id,
                    'storeName' => $file->storeName,
                    'relativePath' => $file->relativePath,
                    'problem' => $problem,
                ];
                $io->text(sprintf('  %s: %s (%s)', $problem, $file->id, $file->relativePath));
            }
        }

        // Null once the last row was checked: a caller that loops stops there.
        $next = $checked >= $limit && $last !== null
            && iterator_to_array($this->repository->files($last, 1), preserve_keys: false) !== [] ? $last : null;

        $io->text(sprintf('Checked %d row%s.', $checked, $checked === 1 ? '' : 's'));
        // Printed even on success: it is what the next invocation resumes from.
        if ($last !== null) {
            $io->text(sprintf('Last id: %s', $last));
        }

        if ($missing === 0 && $mismatched === 0 && $unreadable === 0) {
            $io->success('Every row has its object.');
            $this->maybeJson($input, $output, $log, $deep, $limit, $checked, $next, $problems);

            return Command::SUCCESS;
        }

        $io->error(sprintf(
            '%d row%s without an object%s.',
            $missing,
            $missing === 1 ? '' : 's',
            ($mismatched === 0 ? '' : sprintf(', %d with the wrong content', $mismatched))
            . ($unreadable === 0 ? '' : sprintf(', %d that could not be read to the end', $unreadable)),
        ));
        $this->maybeJson($input, $output, $log, $deep, $limit, $checked, $next, $problems);

        return Command::FAILURE;
    }

    /**
     * @param array<int, string> $log
     * @param list<array{id: string, storeName: string, relativePath: string, problem: string}> $problems
     */
    private function maybeJson(
        InputInterface $input,
        OutputInterface $output,
        array $log,
        bool $deep,
        int $limit,
        int $checked,
        ?string $next,
        array $problems,
    ): void {
        if (!Json::enabled($input)) {
            return;
        }

        Json::emit($output, [
            'ok' => $problems === [],
            'errors' => [],
            'deep' => $deep,
            'limit' => $limit,
            'checked' => $checked,
            'missing' => \count(array_filter($problems, static fn(array $p): bool => $p['problem'] === 'missing')),
            'corrupt' => \count(array_filter($problems, static fn(array $p): bool => $p['problem'] === 'corrupt')),
            'unreadable' => \count(array_filter($problems, static fn(array $p): bool => $p['problem'] === 'unreadable')),
            'problems' => $problems,
            'nextCursor' => Json::cursor($next),
            'log' => $log,
        ]);
    }

    /**
     * @return 'missing'|'corrupt'|'unreadable'|null
     */
    private function inspect(File $file, bool $deep): ?string
    {
        $store = $this->storeFor($file->storeName);
        if (!$store instanceof \Rasuvaeff\Yii3Filestorage\Store\StoreInterface) {
            // The row names a store configuration does not have, so its object
            // is unreachable — which is exactly what "missing" means here.
            return 'missing';
        }

        try {
            return $this->inspectObject($store, $file, $deep);
        } catch (StoreException) {
            // The store could not tell. One unreachable object must not end
            // the run, and it is not known to be missing.
            return 'unreadable';
        }
    }

    /**
     * @return 'missing'|'corrupt'|'unreadable'|null
     *
     * @throws StoreException
     */
    private function inspectObject(StoreInterface $store, File $file, bool $deep): ?string
    {
        if (!$store->exists($file)) {
            return 'missing';
        }

        if (!$deep || $file->contentHash === null) {
            return null;
        }

        $stream = $store->stream($file);
        if (!$stream instanceof \Psr\Http\Message\StreamInterface) {
            // Existed a moment ago and does not now, or the read failed. Either
            // way the row cannot be served.
            return 'missing';
        }

        $hash = ContentHash::of($stream);
        if ($hash === null) {
            return 'unreadable';
        }

        return $hash['bytes'] === $file->size && $hash['sha256'] === $file->contentHash ? null : 'corrupt';
    }

    /**
     * @return non-empty-string|null
     */
    private function stringOption(InputInterface $input, string $name): ?string
    {
        // Through getOptions() rather than getOption(): an array offset is
        // something psalm narrows across accesses, where a method call's
        // `mixed` needs a `@var` tag that rector removes as redundant.
        $options = $input->getOptions();

        return isset($options[$name]) && \is_string($options[$name]) && $options[$name] !== ''
            ? $options[$name]
            : null;
    }

    /**
     * A row can name a store that configuration no longer has — a rename, a
     * dropped backend, a restore that brought back a database without its
     * objects. That is one of the situations this command exists to report,
     * so it must survive it rather than abort on the first such row.
     *
     * @param non-empty-string $storeName
     */
    private function storeFor(string $storeName): ?StoreInterface
    {
        try {
            return $this->stores->get($storeName);
        } catch (InvalidConfigException) {
            return null;
        }
    }
}
