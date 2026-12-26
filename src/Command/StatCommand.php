<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use Override;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What is actually stored, by group.
 *
 * Answers the questions that come up before a capacity decision or a
 * deduplication one: how much is here, where is it, and how much of it is the
 * same bytes twice. That last column is why this walks rows rather than asking
 * the store: only the metadata knows which objects are shared.
 *
 * Two kinds of number come out of that walk and they do not survive tenancy
 * equally. Counts and byte totals are *logical* — they describe rows, and rows
 * scoped to one tenant are a correct answer to "how much does this tenant
 * have". Distinct objects and sharing savings are *physical*: they claim to
 * know how many objects exist and how many rows point at each, and a
 * tenant-filtered read cannot see the rows in other scopes that point at the
 * same object. So under tenancy the physical half is withheld rather than
 * estimated — see {@see self::scopedPhysicalNote()}.
 *
 * A full scan, so it is a command rather than a dashboard endpoint. On a large
 * installation `--limit` bounds one run and `--after` resumes after the id the
 * previous one printed as `nextCursor`; each run then reports its own window,
 * and "distinct objects" counts within that window only.
 *
 * @api
 */
#[AsCommand(name: 'filestorage:stat', description: 'Report stored file counts and sizes by group')]
final class StatCommand extends Command
{
    /**
     * Built by the container. The command's name, options, exit codes and
     * JSON are the contract; what it is built from is not.
     *
     * @internal
     *
     * @param FileScopeProviderInterface|null $scopes Present when the
     *        installation is multi-tenant, which makes the physical half of the
     *        report unknowable from here.
     */
    public function __construct(
        private readonly MaintenanceRepositoryInterface $repository,
        private readonly ?FileScopeProviderInterface $scopes = null,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Resume after this file id')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many rows (default: all of them)');

        Json::configure($this);
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $log = [];
        $io = Json::style($input, $output, $log);
        $scoped = $this->scopes instanceof \Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;

        /** @var array<string, array{files: int, bytes: int}> $groups */
        $groups = [];
        $files = 0;
        $bytes = 0;
        $paths = [];
        $sharedBytes = 0;
        $options = $input->getOptions();
        $after = isset($options['after']) && \is_string($options['after']) && $options['after'] !== '' ? $options['after'] : null;
        $limit = Numbers::positive($input, 'limit') ?? 0;
        $resumed = $after !== null;
        $nextCursor = null;

        while (
            ($limit === 0 || $files < $limit)
            && ($page = iterator_to_array(
                $this->repository->files($after, $limit === 0 ? 500 : max(1, min(500, $limit - $files))),
                preserve_keys: false,
            )) !== []
        ) {
            foreach ($page as $file) {
                $after = $file->id;
                $nextCursor = $limit > 0 && $files + 1 >= $limit ? $file->id : null;
                $files++;
                $bytes += $file->size;

                // Skipped under a scope: the report withholds both physical
                // numbers there, and holding one entry per row of a
                // tenant-filtered walk would buy nothing.
                if (!$scoped) {
                    $key = $file->storeName . ':' . $file->relativePath;
                    if (isset($paths[$key])) {
                        // A second row on one object: bytes counted once
                        // physically and twice logically. The difference is
                        // what dedup saved.
                        $sharedBytes += $file->size;
                    } else {
                        $paths[$key] = true;
                    }
                }

                $group = $groups[$file->groupName] ?? ['files' => 0, 'bytes' => 0];
                $groups[$file->groupName] = [
                    'files' => $group['files'] + 1,
                    'bytes' => $group['bytes'] + $file->size,
                ];
            }
        }

        // Exactly --limit rows left nothing behind: no cursor, no false
        // "Stopped at --limit" (review 1.0 C15).
        if ($nextCursor !== null && iterator_to_array($this->repository->files($nextCursor, 1), preserve_keys: false) === []) {
            $nextCursor = null;
        }
        $windowed = $resumed || $nextCursor !== null;

        if ($scoped) {
            $io->note($this->scopedPhysicalNote());
        }

        if ($files === 0) {
            $io->success($scoped ? 'No files stored in the current scope.' : 'No files stored.');
            $this->maybeJson($input, $output, $log, $scoped, [], 0, 0, $scoped ? null : [], 0, $windowed, null);

            return Command::SUCCESS;
        }

        ksort($groups);
        $io->table(
            [$scoped ? 'Group (current scope)' : 'Group', 'Files', 'Size'],
            [
                ...array_map(
                    static fn(string $name, array $g): array => [$name, $g['files'], self::human($g['bytes'])],
                    array_keys($groups),
                    array_values($groups),
                ),
                ['', '', ''],
                ['<info>total</info>', $files, self::human($bytes)],
            ],
        );

        if ($nextCursor !== null) {
            $io->text(sprintf('Stopped at --limit. Resume with --after=%s', $nextCursor));
        }

        if ($scoped) {
            // The logical half only: the physical figures a scoped walk
            // cannot know are simply absent from the object, the same
            // withholding the text mode prints a note about.
            $this->maybeJson($input, $output, $log, scoped: true, groups: $groups, files: $files, bytes: $bytes, paths: null, sharedBytes: 0, windowed: $windowed, nextCursor: $nextCursor);

            return Command::SUCCESS;
        }

        if ($windowed) {
            // Sharing is counted inside this window only: a row that shares an
            // object with a row of another window counts as distinct here.
            $io->text('Distinct objects and sharing below are for this --after/--limit window only.');
        }
        $io->text(sprintf('Distinct objects: %d', \count($paths)));
        // On rows, not on bytes: a shared row of size zero adds nothing to
        // $sharedBytes, and the sentence below counts rows. Deciding with one
        // number and reporting the other means an empty file shared twice
        // prints "no rows share an object" over a table that says otherwise.
        $files - \count($paths) === 0
            ? $io->text('No rows share an object.')
            : $io->text(sprintf(
                'Shared: %d row%s reuse an existing object, saving %s.',
                $files - \count($paths),
                $files - \count($paths) === 1 ? '' : 's',
                self::human($sharedBytes),
            ));

        $this->maybeJson($input, $output, $log, scoped: false, groups: $groups, files: $files, bytes: $bytes, paths: $paths, sharedBytes: $sharedBytes, windowed: $windowed, nextCursor: $nextCursor);

        return Command::SUCCESS;
    }

    /**
     * @param array<int, string> $log
     * @param array<string, array{files: int, bytes: int}> $groups
     * @param array<string, true>|null $paths Null when a scoped walk cannot know the physical figures.
     */
    private function maybeJson(
        InputInterface $input,
        OutputInterface $output,
        array $log,
        bool $scoped,
        array $groups,
        int $files,
        int $bytes,
        ?array $paths,
        int $sharedBytes,
        bool $windowed,
        ?string $nextCursor,
    ): void {
        if (!Json::enabled($input)) {
            return;
        }

        Json::emit($output, [
            'ok' => true,
            'errors' => [],
            'scoped' => $scoped,
            'groups' => array_map(
                static fn(string $name, array $group): array => ['group' => $name] + $group,
                array_map(strval(...), array_keys($groups)),
                array_values($groups),
            ),
            'total' => ['files' => $files, 'bytes' => $bytes],
            'distinctObjects' => $paths === null ? null : \count($paths),
            'sharedRows' => $paths === null ? null : $files - \count($paths),
            'sharedBytes' => $paths === null ? null : $sharedBytes,
            'windowed' => $windowed,
            'nextCursor' => Json::cursor($nextCursor),
            'log' => $log,
        ]);
    }

    /**
     * The same asymmetry `filestorage:gc --orphans` refuses on, one step
     * milder. There the physical half decides what gets deleted, so a scoped
     * read is destructive; here it only decides what gets printed, and the
     * logical half above is still exactly right for the tenant asking. So the
     * command runs and withholds the two numbers it cannot honestly produce
     * rather than printing a distinct-object count that ignores every row in
     * another scope and savings that are consequently understated.
     */
    private function scopedPhysicalNote(): string
    {
        return sprintf(
            'A %s is bound, so these counts cover the current scope only. Distinct objects and sharing savings '
            . 'are withheld: rows in other scopes may point at the same objects, and a tenant-filtered walk '
            . 'cannot see them — it would report more distinct objects than exist and less sharing than there is. '
            . 'For the physical figures, run this from a maintenance entry point that leaves %s unbound, where the '
            . 'repository sees every row.',
            FileScopeProviderInterface::class,
            FileScopeProviderInterface::class,
        );
    }

    private static function human(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $unit = 0;
        $value = (float) $bytes;

        while ($value >= 1024.0 && $unit < 4) {
            $value /= 1024.0;
            $unit++;
        }

        return $unit === 0
            ? sprintf('%d B', $bytes)
            : sprintf('%.1f %s', $value, $units[$unit]);
    }
}
