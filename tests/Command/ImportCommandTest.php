<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Command;

use DateInterval;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Command\ImportCommand;
use Rasuvaeff\Yii3Filestorage\Id\Uuid7IdGenerator;
use Rasuvaeff\Yii3Filestorage\Mime\FinfoMimeTypeDetector;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\PolicyRegistry;
use Rasuvaeff\Yii3Filestorage\Policy\UploadPolicy;
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoreRegistry;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Rasuvaeff\Yii3Filestorage\Test\MemoryRepository;
use Rasuvaeff\Yii3Filestorage\Tests\Support\UnflushableManifestStream;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Files\FileHelper;
use Yiisoft\Test\Support\Clock\StaticClock;

use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(ImportCommand::class)]
final class ImportCommandTest
{
    private Psr17Factory $factory;
    private MemoryRepository $repository;
    private InMemoryStore $store;
    private string $source;
    private string $manifest;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->repository = new MemoryRepository();
        $this->store = new InMemoryStore('memory', $this->factory);
        $this->source = sys_get_temp_dir() . '/fs-import-' . bin2hex(random_bytes(8));
        $this->manifest = $this->source . '-manifest/import.jsonl';
        mkdir($this->source, 0o775, recursive: true);
    }

    #[AfterTest]
    public function tearDown(): void
    {
        foreach ([$this->source, \dirname($this->manifest)] as $directory) {
            if (is_dir($directory)) {
                FileHelper::removeDirectory($directory);
            }
        }
    }

    /**
     * The default is a report. Importing ten thousand legacy files on the run
     * that was meant to show what would happen is not recoverable by deleting
     * rows: the objects are written too.
     */
    public function importsNothingWithoutApply(): void
    {
        $this->file('a.txt', 'one');

        $tester = $this->run();

        Assert::string($tester->getDisplay())->contains('Dry run');
        Assert::string($tester->getDisplay())->contains('a.txt');
        Assert::same($this->repository->count(), 0);
        Assert::false(is_file($this->manifest), 'a dry run must not write the manifest');
    }

    public function importsEveryFileUnderApply(): void
    {
        $this->file('a.txt', 'one');
        $this->file('nested/b.txt', 'two');

        $tester = $this->run(['--apply' => true]);

        Assert::same($tester->getStatusCode(), Command::SUCCESS);
        Assert::same($this->repository->count(), 2);
        Assert::string($tester->getDisplay())->contains('Imported 2 files');
        // Slashes stay unescaped in the manifest: it is a record a human may
        // have to read, and an escaped one still matches a second run — this
        // pins the encoding flags, not just the parse. The relative path with
        // a separator is the pin (JSON must escape a backslash, so the
        // absolute Windows paths in `source` are irrelevant here).
        $manifest = (string) file_get_contents($this->manifest);
        Assert::true(str_contains($manifest, '"path":"a.txt"'), 'the plain entry is present');
        Assert::true(str_contains($manifest, '"path":"nested/b.txt"'), 'unescaped slashes in the manifest');
    }

    /**
     * The claim the manifest exists for. `add()` has no natural key — a second
     * run without it writes a second row and a second object for every file,
     * and nothing later can tell the copies apart.
     */
    public function aSecondRunImportsNothingTwice(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');

        $this->run(['--apply' => true]);
        $second = $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 2, 'the second run added nothing');
        Assert::string($second->getDisplay())->contains('skipped 2 already in the manifest');
    }

    /**
     * A file added after the first run is imported by the second, and the ones
     * already in the manifest are not. "Skip everything once the manifest
     * exists" would be a different, useless command.
     */
    public function aSecondRunPicksUpWhatIsNew(): void
    {
        $this->file('a.txt', 'one');
        $this->run(['--apply' => true]);

        $this->file('b.txt', 'two');
        $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 2);
    }

    /**
     * The manifest is flushed per line rather than at the end, so a run killed
     * halfway leaves the files it finished recorded. Simulated by importing
     * under a limit, which is the same partial state.
     */
    public function whatOneRunFinishedSurvivesIntoTheNext(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');
        $this->file('c.txt', 'three');

        $this->run(['--apply' => true, '--limit' => '2']);

        Assert::same($this->repository->count(), 2);
        $manifest = (string) file_get_contents($this->manifest);
        Assert::same(substr_count($manifest, "\n"), 2);
        // One record per line, newline-terminated: a manifest that opened with
        // a blank line (or lost its final one) is a different file format.
        Assert::true(str_ends_with($manifest, "\n"), 'the manifest ends with a newline');
        Assert::true(str_starts_with($manifest, '{"source"'), 'the first record starts the file');

        $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 3, 'the third file, and only it');
    }

    /**
     * A crash mid-`fwrite` leaves a partial final line. Refusing to read a
     * manifest that is 99% good would re-import everything; skipping the one
     * broken line re-imports one file.
     */
    public function aTruncatedManifestLineCostsOneFileAndNoMore(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');
        $this->run(['--apply' => true]);

        $lines = explode("\n", trim((string) file_get_contents($this->manifest)));
        file_put_contents($this->manifest, $lines[0] . "\n" . substr($lines[1], 0, 12));

        $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 3, 'one re-import, not two');
    }

    public function theLimitBoundsTheRun(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');
        $this->file('c.txt', 'three');

        $this->run(['--apply' => true, '--limit' => '1']);

        Assert::same($this->repository->count(), 1);
    }

    /**
     * Every file goes through the facade, so the group's accept rules apply on
     * the way in — that is the whole reason this does not insert rows itself.
     */
    public function aFileTheGroupPolicyRejectsIsReportedAndSkipped(): void
    {
        $this->file('small.txt', 'ok');
        $this->file('big.txt', str_repeat('x', 64));

        $tester = $this->run(
            ['--apply' => true],
            policies: new PolicyRegistry(['*' => new UploadPolicy(maxBytes: 8)]),
        );

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::same($this->repository->count(), 1, 'the acceptable one still landed');
        Assert::string($tester->getDisplay())->contains('big.txt');
        // Whitespace squeezed out: SymfonyStyle hard-wraps an error block, so
        // any phrase long enough to be worth asserting spans a line break.
        Assert::string($this->normalise($tester->getDisplay()))->contains('could not be imported');
    }

    /**
     * A rejected file must not enter the manifest, or the run that fixes the
     * policy would skip exactly the files the policy used to reject.
     */
    public function aRejectedFileIsRetriedByTheNextRun(): void
    {
        $this->file('big.txt', str_repeat('x', 64));

        $this->run(['--apply' => true], policies: new PolicyRegistry(['*' => new UploadPolicy(maxBytes: 8)]));
        $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 1);
    }

    /**
     * The source path lands on the row too. A manifest can be lost or pointed
     * somewhere else; the metadata is then the only surviving answer to "where
     * did this come from".
     */
    public function theSourcePathIsRecordedOnTheRow(): void
    {
        $this->file('nested/a.txt', 'one');

        $this->run(['--apply' => true]);

        $files = iterator_to_array($this->repository->files(null, 10), preserve_keys: false);

        Assert::same($files[0]->metadata['importSource'], 'nested/a.txt');
    }

    public function theGroupOptionAppliesToEveryFileInTheRun(): void
    {
        $this->file('a.txt', 'one');

        $this->run(['--apply' => true, '--group' => 'documents']);

        $files = iterator_to_array($this->repository->files(null, 10), preserve_keys: false);

        Assert::same($files[0]->groupName, 'documents');
    }

    /**
     * A symlink in a legacy tree points wherever it was pointed. Following one
     * imports files from outside the directory the operator named — including,
     * with a link to `/`, files nobody meant to hand to an object store.
     */
    public function symbolicLinksAreNotFollowed(): void
    {
        $outside = $this->source . '-outside';
        mkdir($outside, 0o775, recursive: true);
        file_put_contents($outside . '/secret.txt', 'not yours');
        symlink($outside . '/secret.txt', $this->source . '/link.txt');

        $tester = $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 0);
        Assert::string($tester->getDisplay())->notContains('link.txt');

        FileHelper::removeDirectory($outside);
    }

    /**
     * `.git`, `.DS_Store` and editor droppings are in every tree this command
     * exists for, and none of them is a document.
     */
    public function dotEntriesAreSkippedAtEveryDepth(): void
    {
        $this->file('.DS_Store', 'noise');
        $this->file('.git/config', 'noise');
        $this->file('visible/.hidden.txt', 'noise');
        $this->file('visible/real.txt', 'yes');

        $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 1);
    }

    /**
     * The listing is built after the manifest is opened, so a manifest sitting
     * inside the imported tree is a file the walk can see. Importing it would
     * store a record of the import inside the store, and then append to the
     * file it had just imported. Found the first time the wiring test pointed
     * `--manifest` at the tree it was importing.
     */
    public function theManifestIsNotImportedWhenItLivesInsideTheTree(): void
    {
        $this->file('a.txt', 'one');

        $tester = $this->run(['--apply' => true, '--manifest' => $this->source . '/import.jsonl']);

        Assert::same($this->repository->count(), 1);
        // The summary names the manifest, so the assertion is on the import
        // line's own prefix rather than on the file name anywhere.
        Assert::string($tester->getDisplay())->notContains('+ import.jsonl');
    }

    /**
     * One manifest, two roots — the shape the README documents, because a group
     * is chosen per run. Both trees hold a `notes.txt`; matching on the path
     * relative to *each* root made the second run skip a file it had never
     * imported and report it as a skip, which reads as success.
     */
    public function twoRootsSharingOneManifestDoNotSkipEachOthersFiles(): void
    {
        $this->file('invoices/notes.txt', 'invoice notes');
        $this->file('avatars/notes.txt', 'avatar notes');

        $this->run(['directory' => $this->source . '/invoices', '--apply' => true]);
        $second = $this->run(['directory' => $this->source . '/avatars', '--apply' => true]);

        Assert::same($this->repository->count(), 2);
        Assert::string($this->normalise($second->getDisplay()))->notContains('skipped');
    }

    /**
     * And the other direction: the same file under the same root is still one
     * file, whichever run reached it.
     */
    public function oneRootAcrossTwoRunsStillSkipsWhatItImported(): void
    {
        $this->file('invoices/notes.txt', 'invoice notes');

        $this->run(['directory' => $this->source . '/invoices', '--apply' => true]);
        $this->run(['directory' => $this->source . '/invoices', '--apply' => true]);

        Assert::same($this->repository->count(), 1);
    }

    public function anEmptyDirectoryReportsNothingToImport(): void
    {
        $tester = $this->run(['--apply' => true]);

        Assert::same($tester->getStatusCode(), Command::SUCCESS);
        Assert::string($tester->getDisplay())->contains('Nothing to import');
    }

    public function aMissingDirectoryIsAnErrorRatherThanAnEmptyRun(): void
    {
        $missing = $this->source . '/nope';

        $tester = $this->run(['directory' => $missing, '--apply' => true]);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        $display = $this->normalise($tester->getDisplay());
        Assert::string($display)->contains('"' . $missing . '" is not a readable directory');
        // One diagnosis, not two: the run stops here rather than falling
        // through to the resolution step and reporting that as well.
        Assert::string($display)->notContains('could not be resolved');
    }

    /**
     * A path that exists but is a file. The check is "is it a *directory* and
     * readable", not "does it exist" — handing a file to a recursive directory
     * iterator throws from inside the walk instead of saying what is wrong.
     */
    public function aFileWhereADirectoryWasExpectedIsAnError(): void
    {
        $this->file('a.txt', 'one');

        $tester = $this->run(['directory' => $this->source . '/a.txt', '--apply' => true]);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->normalise($tester->getDisplay()))->contains('is not a readable directory');
    }

    public function aLimitOfZeroImportsNothing(): void
    {
        $this->file('a.txt', 'one');

        try {
            $this->run(['--apply' => true, '--limit' => '0']);
            Assert::fail('a limit of zero should be refused');
        } catch (InvalidOptionException) {
            Assert::same($this->repository->count(), 0);
        }
    }

    /**
     * The dry-run branch has its own count, so it needs its own singular. The
     * two numbers in that sentence are only ever right one branch at a time.
     */
    public function theDryRunSingularIsItsOwn(): void
    {
        $this->file('a.txt', 'one');

        $display = $this->normalise($this->run()->getDisplay());

        Assert::string($display)->contains('Would import 1 file.');
        Assert::string($display)->notContains('Would import 1 files');
    }

    /**
     * Refusing up front rather than importing and forgetting: an import whose
     * manifest could not be written is an import that a second run duplicates,
     * and by then the objects exist.
     */
    public function anUnwritableManifestStopsTheRunBeforeAnythingIsImported(): void
    {
        $this->file('a.txt', 'one');
        // A file where the manifest's parent directory has to be.
        $blocked = $this->source . '-blocked';
        file_put_contents($blocked, 'not a directory');

        $tester = $this->run(['--apply' => true, '--manifest' => $blocked . '/import.jsonl']);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::same($this->repository->count(), 0);
        // Across the concatenation: the first half says something broke, the
        // second says what to do about it, and either half alone reads as a
        // complete message.
        Assert::string($this->normalise($tester->getDisplay()))
            ->contains('could not be opened for appending. Create its directory, or point --manifest somewhere '
                . 'writable');

        unlink($blocked);
    }

    /**
     * Counted once, and as itself. The tell that the two totals are not the
     * same number: with one new file beside two known ones, "imported" is 1 and
     * "skipped" is 2.
     */
    public function theSummaryCountsImportsAndSkipsSeparately(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');
        $this->run(['--apply' => true]);

        $this->file('c.txt', 'three');
        $display = $this->run(['--apply' => true])->getDisplay();

        Assert::string($display)->contains('Imported 1 file, skipped 2 already in the manifest');
    }

    /**
     * A manifest whose every append fails at flush time — the disk filled up
     * under it — is the one failure that leaves the store and the metadata
     * written while the record of the import is lost. The run must say so per
     * file, warn in the singular, and promise the re-import a later run will
     * do.
     */
    public function oneUnflushedManifestAppendWarnsInTheSingular(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            // The fs-unflushable wrapper's root stat/mkdir does not round-trip
            // through Windows path handling, so the command legitimately
            // answers "manifest could not be opened" there. The scenario is
            // exercised on the other platforms; the mutation gate runs on
            // Linux, so the mutants these tests kill stay killed.
            return;
        }

        UnflushableManifestStream::register();
        $this->file('a.txt', 'one');

        $tester = $this->run(['--apply' => true, '--manifest' => 'fs-unflushable://manifest.jsonl']);
        $display = $this->normalise($tester->getDisplay());

        Assert::same($tester->getStatusCode(), Command::SUCCESS);
        Assert::same($this->repository->count(), 1, 'the file was imported anyway');
        // normalise() strips the "!" gutter, so the line is matched without it.
        Assert::string($display)->contains('a.txt imported but not recorded in the manifest');
        Assert::string($display)->contains(
            '1 file imported but could not be written to the manifest, so a later run will import it again.',
        );
        Assert::string($display)->notContains('files imported but could not be written');
        // Review 1.0 C7: dirname() of a manifest at a stream wrapper's root is
        // "fs-unflushable:", which is a *local relative* path — the command
        // used to mkdir it in the working directory.
        // Removed before asserting: a regression left behind would fail this
        // test for every later run in the same working directory, which under
        // Infection counts unrelated mutants as killed.
        $created = is_dir('fs-unflushable:');
        if ($created) {
            rmdir('fs-unflushable:');
        }
        Assert::false($created, 'no local directory was created for the wrapper root');
    }

    /**
     * The plural half of the same warning, with the pronoun to match: two
     * imports lost their manifest records, and the warning counts and refers
     * to both.
     */
    public function twoUnflushedManifestAppendsWarnInThePlural(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return; // see oneUnflushedManifestAppendWarnsInTheSingular()
        }

        UnflushableManifestStream::register();
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');

        $tester = $this->run(['--apply' => true, '--manifest' => 'fs-unflushable://manifest.jsonl']);
        $display = $this->normalise($tester->getDisplay());

        Assert::same($tester->getStatusCode(), Command::SUCCESS);
        Assert::same($this->repository->count(), 2);
        foreach (['a.txt', 'b.txt'] as $name) {
            Assert::string($display)->contains("{$name} imported but not recorded in the manifest");
        }
        Assert::string($display)->contains(
            '2 files imported but could not be written to the manifest, so a later run will import them again.',
        );
        Assert::string($display)->notContains('2 file imported but');
        Assert::string($display)->notContains('import it again');
    }

    /**
     * Squeezes out the wrapping and the gutter SymfonyStyle adds to a block, so
     * a phrase can be asserted as one string.
     */
    private function normalise(string $display): string
    {
        return (string) preg_replace('/[\s!\[\]]+/u', ' ', $display);
    }

    /**
     * The dry-run summary counts what it *would* do and says nothing about a
     * manifest it did not touch. Two numbers travel through that sentence —
     * "seen" and "imported" — and only one of them is right on each branch.
     */
    public function theDryRunSummaryCountsWhatItWouldImport(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');

        $display = $this->normalise($this->run()->getDisplay());

        Assert::string($display)->contains('Would import 2 files.');
        Assert::string($display)->notContains('Manifest:');
    }

    /**
     * Every file, not just the first. The listing loop is what a dry run is
     * for, so stopping at one would report a subset as if it were the plan.
     */
    public function theDryRunListsEveryFile(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');
        $this->file('c.txt', 'three');

        $display = $this->run()->getDisplay();

        foreach (['a.txt', 'b.txt', 'c.txt'] as $name) {
            Assert::string($display)->contains('+ ' . $name);
        }
    }

    /**
     * A clean first run says nothing about skipping, and names the manifest so
     * the operator knows which file to keep.
     */
    /**
     * The limit counts files actually examined: with two files present and a
     * limit of one, exactly one lands — a limit that imports everything is
     * not a limit.
     */
    public function theLimitCapsTheRunAtTheSaidNumberOfFiles(): void
    {
        file_put_contents($this->source . '/one.txt', 'first');
        file_put_contents($this->source . '/two.txt', 'second');

        $this->run(['--apply' => true, '--limit' => '1']);

        Assert::same(count($this->repository->all()), 1);
    }

    /**
     * The run-abort path releases the manifest handle it may never have
     * opened: an unopenable manifest plus an invocation error must still
     * reach the error report, not die on fclose(null).
     */
    public function anAbortWithNoManifestHandleStillReportsCleanly(): void
    {
        file_put_contents($this->source . '/one.txt', 'first');

        $tester = new CommandTester(new ImportCommand($this->storage(null), $this->factory));
        $tester->execute([
            'directory' => $this->source,
            '--manifest' => $this->source . '/missing-dir/manifest.jsonl',
            '--apply' => true,
            '--store' => 'no-such-store',
        ]);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string((string) preg_replace('/[\s!\[\]]+/u', ' ', $tester->getDisplay()))
            ->contains('Nothing further was imported.');
    }

    public function theAppliedSummaryNamesTheManifestAndClaimsNoSkips(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');

        $display = $this->normalise($this->run(['--apply' => true])->getDisplay());

        Assert::string($display)->contains('Imported 2 files. Manifest: ' . $this->manifest);
        Assert::string($display)->notContains('skipped');
        // And nothing about manifest writes: every append succeeded, so the
        // unrecorded warning stays silent.
        Assert::string($display)->notContains('could not be written');
    }

    /**
     * An empty `--group` is not a group name — it means "use the default".
     * Treating the empty string as a group would reject the whole run over a
     * value the shell produces by accident.
     */
    public function anEmptyGroupOptionFallsBackToTheDefault(): void
    {
        $this->file('a.txt', 'one');

        $tester = $this->run(['--apply' => true, '--group' => '']);

        Assert::same($tester->getStatusCode(), Command::SUCCESS);
        Assert::same($this->repository->count(), 1);
        $files = iterator_to_array($this->repository->files(null, 10), preserve_keys: false);
        Assert::same($files[0]->groupName, 'common');
    }

    public function oneFileIsAFileAndNotFiles(): void
    {
        $this->file('a.txt', 'one');

        $display = $this->normalise($this->run(['--apply' => true])->getDisplay());

        Assert::string($display)->contains('Imported 1 file.');
        Assert::string($display)->notContains('Imported 1 files');
    }

    /**
     * The manifest note is the operator's evidence that the skipping is real.
     * Singular and plural, because "holds 1 already-imported paths" is how a
     * reader learns not to trust the rest of the output.
     */
    public function theManifestNoteCountsAndAgreesWithItself(): void
    {
        $this->file('a.txt', 'one');
        $this->run(['--apply' => true]);

        Assert::string($this->normalise($this->run(['--apply' => true])->getDisplay()))
            ->contains('holds 1 already-imported path.');

        $this->file('b.txt', 'two');
        $this->run(['--apply' => true]);

        Assert::string($this->normalise($this->run(['--apply' => true])->getDisplay()))
            ->contains('holds 2 already-imported paths.');
    }

    /**
     * The line that tells you which source became which id. Without it the
     * import is a number, and reconciling it against the tree means reading
     * the manifest by hand.
     */
    public function eachImportedFileIsPrintedWithTheIdItBecame(): void
    {
        $this->file('a.txt', 'one');

        $display = $this->run(['--apply' => true])->getDisplay();
        $files = iterator_to_array($this->repository->files(null, 10), preserve_keys: false);

        Assert::string($display)->contains('+ a.txt → ' . $files[0]->id);
    }

    /**
     * Sorted, so two runs over an unchanged tree list the same order and the
     * output of one is comparable with the next. Directory iteration order is
     * the filesystem's business and is not alphabetical.
     */
    public function theListingIsSorted(): void
    {
        foreach (['z.txt', 'm.txt', 'a.txt'] as $name) {
            $this->file($name, $name);
        }

        $display = $this->run()->getDisplay();

        Assert::true(
            strpos($display, '+ a.txt') < strpos($display, '+ m.txt')
            && strpos($display, '+ m.txt') < strpos($display, '+ z.txt'),
            'the listing came out unsorted',
        );
    }

    /**
     * The failure line has to carry its own count and the instruction that
     * follows from it — asserted across the concatenation, because half of it
     * reads as complete and is not.
     */
    public function theFailureLineCountsAndSaysWhatHappensNext(): void
    {
        $this->file('big-one.txt', str_repeat('x', 64));
        $this->file('big-two.txt', str_repeat('x', 64));

        $display = $this->normalise(
            $this->run(['--apply' => true], policies: new PolicyRegistry(['*' => new UploadPolicy(maxBytes: 8)]))
                ->getDisplay(),
        );

        Assert::string($display)->contains('2 files could not be imported');
        Assert::string($display)->contains('not in the manifest, so a later run retries exactly those');
    }

    public function oneFailureIsAFileAndNotFiles(): void
    {
        $this->file('big.txt', str_repeat('x', 64));

        $display = $this->normalise(
            $this->run(['--apply' => true], policies: new PolicyRegistry(['*' => new UploadPolicy(maxBytes: 8)]))
                ->getDisplay(),
        );

        Assert::string($display)->contains('1 file could not be imported');
        Assert::string($display)->notContains('1 files could not be imported');
    }

    /**
     * "Nothing to import" replaces the summary rather than joining it. Two
     * conclusions in one report is how an operator ends up believing whichever
     * they read first.
     */
    public function nothingToImportIsTheWholeReport(): void
    {
        $display = $this->normalise($this->run(['--apply' => true])->getDisplay());

        Assert::string($display)->contains('Nothing to import.');
        Assert::string($display)->notContains('Imported 0 files');
    }

    /**
     * A manifest line that parses but is not an entry — a stray array, an
     * object with no `path` — must not be treated as one. The guard is three
     * conditions because a JSON file is not a schema.
     */
    public function manifestLinesThatAreNotEntriesSkipNothing(): void
    {
        $this->file('a.txt', 'one');
        mkdir(\dirname($this->manifest), 0o775, recursive: true);
        file_put_contents(
            $this->manifest,
            "123\n" . json_encode(['id' => 'x']) . "\n" . json_encode(['source' => ['a.txt']]) . "\n",
        );

        $this->run(['--apply' => true]);

        Assert::same($this->repository->count(), 1, 'none of those three lines is an entry');
    }

    /**
     * The manifest's directory is created on demand. Requiring the operator to
     * mkdir `build/` before the first import would make the default value a
     * trap rather than a default.
     */
    public function theManifestDirectoryIsCreatedWhenItIsMissing(): void
    {
        $this->file('a.txt', 'one');
        $nested = \dirname($this->manifest) . '/deep/deeper/import.jsonl';

        $warnings = [];
        set_error_handler(static function (int $number, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, \E_WARNING);

        try {
            $tester = $this->run(['--apply' => true, '--manifest' => $nested]);
        } finally {
            restore_error_handler();
        }

        Assert::same($tester->getStatusCode(), Command::SUCCESS);
        Assert::true(is_file($nested));
        // The mkdir() chain is the race-safe form, so a concurrent creator is
        // an expected outcome — but the warning it emits is enough to fail a
        // run that treats warnings as errors, which is how infection aborts.
        Assert::same($warnings, []);
    }

    /**
     * One chmod 000 in a legacy tree is the most ordinary thing there is, and
     * PSR-17 specifies a plain RuntimeException for a file that cannot be
     * opened — not a FilestorageException. Without catching it, a run that had
     * already imported thousands died with a stack trace on file 3 001.
     */
    public function anUnreadableFileIsSkippedAndTheRunContinues(): void
    {
        $this->file('a.txt', 'one');
        $this->file('locked.txt', 'two');
        $this->file('z.txt', 'three');

        // Not chmod: the suite runs as root in the container, and root reads a
        // 000 file quite happily. The factory refuses the path instead, which
        // is the same failure PSR-17 specifies.
        //
        // scope(), because the forwarding double's call log retains the file
        // streams it returned until the context is dropped — and the adapter
        // resets after `#[AfterTest]`, where tearDown's removeDirectory() on
        // Windows refuses a tree with an open handle in it.
        $tester = Understudy::scope(function (): CommandTester {
            $factory = Understudy::for(StreamFactoryInterface::class);
            Understudy::forwarding($factory, $this->factory);
            when(static fn(): StreamInterface => $factory->createStreamFromFile(
                Arg::satisfies(
                    static fn(mixed $path): bool => \is_string($path) && str_ends_with($path, 'locked.txt'),
                    'a path ending with locked.txt',
                ),
                Arg::any(),
            ))->throws(new RuntimeException('The file cannot be opened'));

            $tester = new CommandTester(new ImportCommand($this->storage(null), $factory));
            $tester->execute(['directory' => $this->source, '--manifest' => $this->manifest, '--apply' => true]);

            return $tester;
        });

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::same($this->repository->count(), 2, 'the other two still landed');
        Assert::string($tester->getDisplay())->contains('! locked.txt');
    }

    /**
     * A mistyped --store is a fact about the invocation, not about each of ten
     * thousand files. Reporting it per file buries it in its own repetition.
     */
    public function anUnknownStoreStopsTheRunOnceInsteadOfPerFile(): void
    {
        $this->file('a.txt', 'one');
        $this->file('b.txt', 'two');

        $tester = $this->run(['--apply' => true, '--store' => 'nowhere']);
        $display = $this->normalise($tester->getDisplay());

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::same($this->repository->count(), 0);
        Assert::string($display)->contains('Nothing further was imported');
        Assert::same(substr_count($display, 'Nothing further was imported'), 1, 'said once, not per file');
    }

    /**
     * Storage::add() rejects a malformed group with InvalidArgumentException,
     * which is deliberately not a FilestorageException — so it used to escape
     * the per-file catch entirely and end the run with a stack trace.
     */
    public function anInvalidGroupIsReportedRatherThanThrown(): void
    {
        $this->file('a.txt', 'one');

        $tester = $this->run(['--apply' => true, '--group' => 'not a group']);

        Assert::same($tester->getStatusCode(), Command::FAILURE);
        Assert::string($this->normalise($tester->getDisplay()))->contains('Invalid group name');
    }

    /**
     * The row keeps both forms of the source path. The relative one is what a
     * reader wants; the absolute one is what tells two `notes.txt` imported
     * from different roots apart, which is the same reason the manifest
     * matches on it.
     */
    public function theRowRecordsBothFormsOfTheSourcePath(): void
    {
        $this->file('nested/a.txt', 'one');

        $this->run(['--apply' => true]);
        $files = iterator_to_array($this->repository->files(null, 10), preserve_keys: false);

        Assert::same($files[0]->metadata['importSource'], 'nested/a.txt');
        // Against the *resolved* root: the command walks realpath($directory),
        // and on Windows that expands the 8.3 short name a temp directory is
        // handed out under, so the unresolved string does not match.
        $root = realpath($this->source);
        \assert($root !== false);
        Assert::same(
            $files[0]->metadata['importSourcePath'],
            str_replace('\\', '/', $root) . '/nested/a.txt',
        );
    }

    #[DataProvider('truthyFlagProvider')]
    public function readsATruthyApplyAsSet(int|string $flag): void
    {
        $this->file('a.txt', 'one');

        $this->run(['--apply' => $flag]);

        Assert::same($this->repository->count(), 1);
    }

    public static function truthyFlagProvider(): iterable
    {
        yield 'integer one' => [1];
        yield 'string one' => ['1'];
    }

    private function file(string $relative, string $contents): void
    {
        $path = $this->source . '/' . $relative;
        $directory = \dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, recursive: true);
        }

        file_put_contents($path, $contents);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function run(array $arguments = [], ?PolicyRegistry $policies = null): CommandTester
    {
        $tester = new CommandTester(new ImportCommand($this->storage($policies), $this->factory));
        $tester->execute([
            'directory' => $this->source,
            '--manifest' => $this->manifest,
            ...$arguments,
        ]);

        return $tester;
    }

    private function storage(?PolicyRegistry $policies): StorageInterface
    {
        $clock = new StaticClock(new DateTimeImmutable('2026-01-01T00:00:00.000000+00:00'));

        return new Storage(
            stores: new StoreRegistry([$this->store]),
            repository: $this->repository,
            pathGenerator: new RandomPathGenerator(),
            mimeTypeDetector: new FinfoMimeTypeDetector(),
            idGenerator: new Uuid7IdGenerator($clock),
            policies: $policies ?? new PolicyRegistry(),
            deliveryPolicies: new DeliveryPolicyRegistry(),
            clock: $clock,
            defaultUrlTtl: new DateInterval('PT1H'),
        );
    }

    /**
     * The default manifest moved in 0.11. Not finding the old one would import
     * every file a second time.
     */
    public function aManifestAtTheFormerDefaultStopsTheRun(): void
    {
        $this->file('a.txt', 'one');
        $here = (string) getcwd();
        $base = sys_get_temp_dir() . '/import-cwd-' . bin2hex(random_bytes(6));
        FileHelper::ensureDirectory($base . '/build');
        FileHelper::ensureDirectory($base . '/runtime');
        file_put_contents($base . '/build/filestorage-import.jsonl', '');

        try {
            chdir($base);
            $run = function (array $options): CommandTester {
                $tester = new CommandTester(new ImportCommand($this->storage(null), $this->factory));
                $tester->execute(['directory' => $this->source, '--apply' => true, ...$options]);

                return $tester;
            };

            $stopped = $run([]);
            Assert::same($stopped->getStatusCode(), Command::FAILURE);
            Assert::string((string) preg_replace('/\s+/', ' ', $stopped->getDisplay()))
                ->contains('moved from "build/filestorage-import.jsonl" to "runtime/filestorage-import.jsonl"');
            Assert::same($this->repository->count(), 0);

            Assert::same($run(['--manifest' => 'build/filestorage-import.jsonl'])->getStatusCode(), Command::SUCCESS);
            Assert::same($this->repository->count(), 1);

            rename($base . '/build/filestorage-import.jsonl', $base . '/runtime/filestorage-import.jsonl');
            Assert::same($run([])->getStatusCode(), Command::SUCCESS);
            Assert::same($this->repository->count(), 1, 'the moved manifest is read');
        } finally {
            chdir($here);
            FileHelper::removeDirectory($base);
        }
    }
}
