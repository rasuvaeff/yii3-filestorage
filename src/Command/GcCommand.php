<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use DateInterval;
use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceAuthority;
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceCheckerInterface;
use Rasuvaeff\Yii3Filestorage\Repository\FileScopeProviderInterface;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\BlobLedgerInterface;
use Rasuvaeff\Yii3Filestorage\Store\SharedQuarantine;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reclaims what nothing references any more.
 *
 * Every deletion is two-phase: the bytes are first moved into the store's
 * quarantine, the decision is committed, and only then are they purged — or,
 * when the decision turned out wrong, restored. A run starts by sweeping the
 * quarantine, so a collector that crashed between the two phases is finished
 * by the next one.
 *
 * Three jobs that look alike and are not:
 *
 * **Application-owned references.** For groups whose policy hands references
 * to the application ({@see ReferenceAuthority::Application}), rows older than
 * `--min-age` whose paths the bound {@see ReferenceCheckerInterface} no longer
 * names are released: a shared blob through the ledger, a unique object into
 * the quarantine, kept `--retention`.
 *
 * **Shared blobs.** The only place in this package that deletes bytes another
 * request might want. It takes an exclusive, expiring lease, quarantines the
 * blob's objects, and then asks the ledger to complete the deletion — which
 * it does only while the blob is *still* unreferenced and the lease is still
 * this collector's. A collector paused past its lease is refused at that
 * point, and the bytes it moved are restored with put-if-absent semantics:
 * a writer that re-published the same content meanwhile keeps its copy. A
 * committed blob deletion is purged at once.
 *
 * **Orphans.** Objects with no metadata row at all: what a crash between
 * writing bytes and saving a row leaves behind. The sweep pages the store,
 * and for each page — after it is listed — looks up the rows in the page's
 * directories. An object is only a candidate when it is older than the moment
 * of that lookup minus `--min-age`, so an upload between publication and its
 * row, and a file committed while the walk was elsewhere, are both left
 * alone. An object whose store reports no timestamp is never a candidate.
 * Opt-in, resumable (`--store` + `--after`, `nextCursor`), and refused
 * outright when the repository is tenant-scoped, because the two halves of
 * the comparison would not be the same universe.
 *
 * Dry-run is the default. A command whose first run deletes is a command
 * somebody eventually runs on the wrong database.
 *
 * @api
 */
#[AsCommand(name: 'filestorage:gc', description: 'Collect unreferenced blobs and orphaned objects')]
final class GcCommand extends Command
{
    /**
     * Built by the container. The command's name, options, exit codes and
     * JSON are the contract; what it is built from is not.
     *
     * @internal
     *
     * @param BlobLedgerInterface|null $ledger Absent when no deduplication
     *        backend is installed. Orphan sweeping still works.
     * @param FileScopeProviderInterface|null $scopes Present when the
     *        installation is multi-tenant, which makes `--orphans` unsafe. See
     *        {@see OrphanSweep::sweep()}.
     * @param DateInterval $gracePeriod How long a released blob waits before
     *        it may be collected, and the default `--min-age`.
     * @param ReferenceCheckerInterface|null $references The application's
     *        own references. Without it, application-owned groups are not
     *        released, and nothing else changes.
     * @param PolicyRegistry|null $policies Which groups hand references to the
     *        application.
     * @param DateInterval $retention Default `--retention`: how long orphans
     *        and released application-owned files stay restorable in the
     *        quarantine. Blob deletions the ledger committed are purged at once.
     */
    public function __construct(
        private readonly StoreRegistry $stores,
        private readonly MaintenanceRepositoryInterface $repository,
        private readonly ClockInterface $clock,
        private readonly ?BlobLedgerInterface $ledger = null,
        private readonly ?FileScopeProviderInterface $scopes = null,
        private readonly DateInterval $leaseTtl = new DateInterval('PT5M'),
        private readonly DateInterval $gracePeriod = new DateInterval('PT1H'),
        private readonly ?ReferenceCheckerInterface $references = null,
        private readonly ?PolicyRegistry $policies = null,
        private readonly DateInterval $retention = new DateInterval('P7D'),
    ) {
        // A zero lease is stolen the instant it is taken; a zero grace period
        // lets a released blob be collected while the request that released
        // it is still running; a zero retention makes the quarantine a plain
        // delete. None is a tuning choice (review 1.0, -db B5).
        foreach (['leaseTtl' => $leaseTtl, 'gracePeriod' => $gracePeriod, 'retention' => $retention] as $name => $interval) {
            $epoch = new DateTimeImmutable('@0');
            if ($epoch->add($interval) <= $epoch) {
                throw new \InvalidArgumentException("{$name} must be a positive interval");
            }
        }

        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Actually delete. Without this, nothing is removed')
            ->addOption('orphans', null, InputOption::VALUE_NONE, 'Also sweep objects with no metadata row')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Limit the orphan sweep to one store')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many deletions', '1000')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Resume the orphan sweep after this path (needs --store)')
            ->addOption('max-scan', null, InputOption::VALUE_REQUIRED, 'Stop the orphan sweep after examining this many objects (default: all of them)')
            ->addOption('min-age', null, InputOption::VALUE_REQUIRED, 'ISO 8601 duration: only objects and rows older than this (default: the gc.gracePeriod param, PT1H as shipped)')
            ->addOption('retention', null, InputOption::VALUE_REQUIRED, 'ISO 8601 duration: keep quarantined orphans and released files this long (default: the gc.retention param, P7D as shipped)');

        Json::configure($this);
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $log = [];
        $io = Json::style($input, $output, $log);
        $apply = (bool) ($input->getOptions()['apply'] ?? false);
        $limit = Numbers::positive($input, 'limit') ?? 1;
        $maxScan = Numbers::positive($input, 'max-scan') ?? 0;
        $orphansRequested = (bool) ($input->getOptions()['orphans'] ?? false);
        $storeName = $this->stringOption($input, 'store');
        $after = $this->stringOption($input, 'after');

        $minAge = $this->duration($input, 'min-age') ?? $this->gracePeriod;
        $retention = $this->duration($input, 'retention') ?? $this->retention;
        if ($minAge === false || $retention === false) {
            return $this->fail($input, $output, $io, $apply, $log, $minAge === false
                ? 'Invalid --min-age: expected an ISO 8601 duration such as PT1H'
                : 'Invalid --retention: expected an ISO 8601 duration such as P7D');
        }

        if ($after !== null && ($storeName === null || !$orphansRequested)) {
            return $this->fail(
                $input,
                $output,
                $io,
                $apply,
                $log,
                '--after resumes one store\'s orphan sweep: pass it with --orphans and --store',
            );
        }

        if ($orphansRequested && $this->scopes instanceof FileScopeProviderInterface) {
            return $this->fail($input, $output, $io, $apply, $log, $this->scopedSweepRefusal());
        }

        $shared = SharedQuarantine::problem($this->stores);
        if ($shared !== null) {
            return $this->fail($input, $output, $io, $apply, $log, 'Refusing to run: ' . $shared);
        }

        if (!$apply) {
            $io->note('Dry run. Nothing will be deleted — pass --apply to act.');
        }

        // Per run, not per command: the lookups remember the warnings printed.
        $lookups = new GcLookups(stores: $this->stores, ledger: $this->ledger, references: $this->references);

        ['counts' => $quarantine, 'unlisted' => $unlisted] = (new QuarantineSweep(
            stores: $this->stores,
            repository: $this->repository,
            clock: $this->clock,
            ledger: $this->ledger,
            scopes: $this->scopes,
            lookups: $lookups,
        ))->sweep($io, $apply, $retention);
        $released = (new ApplicationRowRelease(
            repository: $this->repository,
            clock: $this->clock,
            ledger: $this->ledger,
            references: $this->references,
            policies: $this->policies,
            gracePeriod: $this->gracePeriod,
            lookups: $lookups,
        ))->release($io, $apply, $limit, $minAge);
        $remaining = $limit - ($released ?? 0);

        // Split, not handed to both: --limit is documented as "stop after this
        // many deletions", and giving each half the full budget let one run
        // delete twice what the operator authorised.
        $blobBudget = $orphansRequested ? intdiv($remaining, 2) + ($remaining % 2) : $remaining;
        ['collected' => $blobs, 'unpurged' => $unpurged] = (new BlobCollection(
            clock: $this->clock,
            ledger: $this->ledger,
            references: $this->references,
            leaseTtl: $this->leaseTtl,
            gracePeriod: $this->gracePeriod,
            lookups: $lookups,
        ))->collect($io, $apply, $blobBudget);
        $quarantine['failed'] += $unpurged;
        $orphans = $orphansRequested
            ? (new OrphanSweep(
                stores: $this->stores,
                repository: $this->repository,
                clock: $this->clock,
                lookups: $lookups,
            ))->sweep($io, $apply, $remaining - ($blobs ?? 0), $storeName, $after, $maxScan, $minAge)
            : null;

        if ($orphans !== null && ($orphans['tooNew'] > 0 || $orphans['undated'] > 0)) {
            $io->text(sprintf(
                'Kept %d unreferenced object%s younger than --min-age and %d with no timestamp.',
                $orphans['tooNew'],
                $orphans['tooNew'] === 1 ? '' : 's',
                $orphans['undated'],
            ));
        }
        if ($orphans !== null && $orphans['skipped']) {
            $io->text('Orphan sweep skipped: --limit was used up by released rows and blobs. Run again to sweep.');
        }
        if ($orphans !== null && $orphans['nextCursor'] !== null) {
            $io->text(sprintf(
                'Stopped early. Resume with --orphans --store=%s --after=%s',
                $orphans['nextCursor']['store'],
                $orphans['nextCursor']['after'],
            ));
        }

        $io->success(sprintf(
            '%s%s.',
            $blobs === null
                ? 'Nothing was collected'
                : sprintf('%s %d blob%s', $apply ? 'Collected' : 'Would collect', $blobs, $blobs === 1 ? '' : 's'),
            $orphans === null ? '' : sprintf(
                '%s %d orphaned object%s',
                $blobs === null ? ', found' : ' and',
                $orphans['found'],
                $orphans['found'] === 1 ? '' : 's',
            ),
        ));

        // An entry nothing could be done about is work left undone: the exit
        // code has to say so, or a cron never does.
        $errors = $quarantine['failed'] === 0 ? [] : [sprintf(
            '%d quarantine entr%s could not be settled; see the log.',
            $quarantine['failed'],
            $quarantine['failed'] === 1 ? 'y' : 'ies',
        )];
        if ($unlisted !== []) {
            $errors[] = sprintf('The quarantine of store "%s" could not be listed; see the log.', implode('", "', $unlisted));
        }
        foreach ($errors as $error) {
            $io->error($error);
        }

        $this->report($input, $output, $log, $apply, $errors, $released, $blobs, $orphans, $quarantine);

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * One shape for a run and for a refusal: every key is there, null where
     * there is nothing to report.
     *
     * @param array<int, string> $log
     * @param list<string> $errors
     * @param array{found: int, tooNew: int, undated: int, scanned: int, nextCursor: array{store: string, after: string}|null, skipped: bool, partials: int}|null $orphans
     * @param array{restored: int, purged: int, kept: int, failed: int}|null $quarantine
     */
    private function report(
        InputInterface $input,
        OutputInterface $output,
        array $log,
        bool $apply,
        array $errors,
        ?int $released = null,
        ?int $blobs = null,
        ?array $orphans = null,
        ?array $quarantine = null,
    ): void {
        if (!Json::enabled($input)) {
            return;
        }

        Json::emit($output, [
            'ok' => $errors === [],
            'errors' => $errors,
            'applied' => $apply,
            'releasedRows' => $released,
            'blobsCollected' => $blobs,
            'orphanObjects' => $orphans['found'] ?? null,
            'orphansTooNew' => $orphans['tooNew'] ?? null,
            'orphansUndated' => $orphans['undated'] ?? null,
            'objectsScanned' => $orphans['scanned'] ?? null,
            'orphanSweepSkipped' => $orphans['skipped'] ?? null,
            'abandonedPartials' => $orphans['partials'] ?? null,
            'quarantine' => $quarantine,
            'nextCursor' => $orphans['nextCursor'] ?? null,
            'log' => $log,
        ]);
    }

    /**
     * @param array<int, string> $log
     */
    private function fail(
        InputInterface $input,
        OutputInterface $output,
        SymfonyStyle $io,
        bool $apply,
        array &$log,
        string $error,
    ): int {
        $io->error($error);
        $this->report($input, $output, $log, $apply, [$error]);

        return Command::FAILURE;
    }

    /**
     * @return DateInterval|false|null Null when not given, false when invalid.
     */
    private function duration(InputInterface $input, string $name): DateInterval|false|null
    {
        $value = $this->stringOption($input, $name);
        if ($value === null) {
            return null;
        }

        try {
            return new DateInterval($value);
        } catch (\Exception) {
            return false;
        }
    }

    private function scopedSweepRefusal(): string
    {
        return sprintf(
            'Refusing --orphans: a %s is bound, so this installation is multi-tenant. The referenced-set comes '
            . 'from the repository, which filters by the current tenant, while the object listing is physical and '
            . 'filters by nothing — so the sweep would classify every other tenant\'s objects as orphans and '
            . '--apply would delete them. There is no tenant to run it "as": no single tenant\'s rows can prove an '
            . 'object unreferenced. Run the sweep from a maintenance entry point that leaves %s unbound, where the '
            . 'repository sees every row. Blob collection is unaffected — drop --orphans and this command still '
            . 'runs.',
            FileScopeProviderInterface::class,
            FileScopeProviderInterface::class,
        );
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
}
