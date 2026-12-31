# AGENTS.md — yii3-filestorage

Guidance for AI agents working on this package. Read before changing code.

## What this is

The core of a file-storage family for Yii3: one facade over a swappable
physical backend (`StoreInterface`) and a swappable metadata backend
(`RepositoryInterface`). Namespace `Rasuvaeff\Yii3Filestorage`.

Public API: `StorageInterface` / `Storage` (facade), `File` (immutable metadata
VO), `Upload` (ingress VO), `Store\StoreInterface` plus the optional
capabilities `StoreUrlProviderInterface`, `RangeReadableStoreInterface`,
`ContentAddressableStoreInterface`, `MaintenanceStoreInterface`,
`DerivativeAwareStoreInterface`, `DerivativeUrlProviderInterface`;
`Store\StoreRegistry`, `StoreResult`, `StoredObjectId`, `BlobId`,
`DerivativeDescriptor`, `DerivativeObject`, `StoredObject`, `QuarantinedObject`;
`Store\Layout\ObjectLayoutInterface` with `DirectoryLayout` (default) and
`FlatSiblingLayout`, `ObjectSet` and `LayoutCompatibility`; `Store\PubliclyReadableStoreInterface`,
`Store\AbandonedPartialsInterface`, `Store\BlobLedgerBatchLookupInterface`; `Store\FileSystem\FileSystemStore`
and `PublicFileSystemStore`; `Repository\RepositoryInterface` and
`MaintenanceRepositoryInterface`; `Path\PathGeneratorInterface` with
`RandomPathGenerator` / `DatePathGenerator`, and
`ContentAddressedKeyGeneratorInterface` with `Sha256KeyGenerator` and
`FlatSha256KeyGenerator`; `Reference\ReferenceCheckerInterface` and
`ReferenceAuthority`;
`Mime\MimeTypeDetectorInterface` / `FinfoMimeTypeDetector` / `ExtensionMap` /
`ActiveMediaTypes`;
`Id\IdGeneratorInterface` with `Uuid7IdGenerator` (default),
`SymfonyUidIdGenerator` and `RamseyUuidIdGenerator`; `Policy\UploadPolicy`,
`PolicyRegistry`, `DeliveryPolicy`, `DeliveryPolicyRegistry`, `DeliveryOptions`;
`Url\UrlSignerInterface` / `HmacUrlSigner` / `SigningKeyRing` / `SignedPayload` /
`ProxyUrlGeneratorInterface`; `Stream\LimitedStream`; `Command\CheckCommand`,
`Command\GcCommand`, `Command\VerifyCommand`, `Command\BackfillHashCommand`,
`Command\StatCommand` and `Command\ImportCommand`;
`Store\BlobLedgerInterface` with `BlobState`, `BlobToken`, `BlobReservation`,
`BlobLease` and `BlobRecord`; `Repository\FileScopeProviderInterface` and
`ScopedFileResolverInterface`;
the `Exception\*` family behind the `FilestorageException` marker, with
`SizeLimitExceededException` marking every size refusal; and the
`Test\InMemoryStore` / `Test\MemoryRepository` / `Test\MemoryBlobLedger` doubles.

**No clock double ships here.** Everything takes a PSR-20 clock, and a Yii
application already has `Yiisoft\Test\Support\Clock\StaticClock`. Tests that
need time to *move* within one test use `tests/Support/MovableClock`, which is
`@internal` on purpose — a movable clock is a test concern, not public API.

**The `Test\` namespace is public API and lives in `src/`.** `.gitattributes`
export-ignores `tests/`, so a double placed there would not be installed by a
consumer. Changing those classes is a BC concern like any other — and a stray
`use Testo\…` or dev-only dependency in one of them compiles fine here and
fatals in the first project that installs the package, because this suite always
runs with dev dependencies present. `bin/filestorage-consumer-smoke` in the
monorepo is what sees that: a throwaway project, `composer install --no-dev`,
the whole `add → find → stream → remove` path plus the ledger protocol driven
through the shipped doubles alone.

DI wiring: core `config/di.php` binds the facade under **two** ids, plus
`StoreRegistry`, path generator, MIME detector, id generator, `ExtensionMap`,
`ActiveMediaTypes`, both policy registries and all six commands. It must **not** bind `StoreInterface` or
`RepositoryInterface` — `yiisoft/config` allows exactly one vendor package per
key, so those belong to `-flysystem`/`-db` or to the application. Two packages
binding one of them is a `Duplicate key` error by design.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **The client media type never crosses a security boundary.**
   `Upload::$clientMediaTypeHint` is diagnostics. Only
   `MimeTypeDetectorInterface::detect()` output may reach an `UploadPolicy`, a
   path extension or a response `Content-Type`. Likewise `File::$originalName`
   is metadata and must never enter a path.
4. **Preserve the public contract.** Update `README.md` **and `README.ru.md`**,
   `llms.txt` and the tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.
`composer.lock` is gitignored (library).

## Frozen decisions

Two things are already handed out to the world and cannot change without
breaking existing data or existing URLs. Treat a change to either as a
whole-family major, not a refactor.

**DirectoryLayout is the frozen default; FlatSiblingLayout is an opt-in
layout.** (Relaxed from "the path layout is frozen" by the owner on 2026-11-27,
GC safety design §7/§10.) The default `<…>/<key>/original.<ext>` — a directory
per stored file — cannot change: `File::$relativePath` is persisted, so changing
it means moving every object and rewriting every row. The directory is what
makes derivatives work with no schema change (`<key>/thumb.webp` is a sibling)
and why `StoreInterface::delete()` removes the *directory* — deleting only the
object would leak every preview, indistinguishably from live files. The `<ext>`
comes from the detected media type through `ExtensionMap`; unknown is
`original.bin`. `DirectoryLayout` must stay bit for bit what it was before it
became a strategy — `tests/Store/DirectoryLayoutRegressionTest` was written
against the 0.8.4 code and must never be edited to follow a change.
`FlatSiblingLayout` (`<base>.<ext>`, derivatives `<base>-<name>.<ext>`, `delete()`
removes the original and every `<base>-*`, and **nothing else**: `<base>.<other>`
is the same bytes stored as another blob with its own row, and until 0.10.1
collecting one deleted the other for good — `ObjectSet::fileWithDerivatives()`
is the set; one that takes `<base>.*` must not come back, and `LayoutCompatibility` probes one digest under two extensions) is
chosen once per store, before it
holds data; it refuses a file whose name is not `<base>[.<ext>]` with a base of
`[A-Za-z0-9_]`, because a dash or dot in the base would make `foo-bar.jpg` a
derivative of `foo.jpg`.
Since 0.10 `DirectoryLayout` likewise refuses, in `deletion()`/`derivativePath()`,
a file not named `original[.<ext>]` outside the root (review 1.0 A1) — only
shapes that were already data-losing change; the regression test passes
unedited.

**Token format `v1.<key-id>.<expires>.<b64url payload>.<b64url hmac>`.**
Version, key id, expiry and payload are all covered by the HMAC. The payload is
canonical JSON `{fileId, variant, scopeId}` with a fixed key order, and
`fromCanonicalJson()` re-encodes and compares byte for byte so one signature
pins exactly one string. `variant` is inside the signature, so a token minted
for a redacted rendition cannot be replayed for the original. A future format
uses `v2.`; both may be accepted during a bounded migration window.

## Mutation testing

`minMsi` is **87, not 100, and no mutator is ignored** — the threshold is what
the suite honestly achieves rather than a number propped up by suppressions. It
came down from 89 when the four maintenance commands landed, and from 88 when
the review hardening did: `storeFor()` in three commands, `ledgerKnows()` in the
orphan sweep, the per-object delete guard and the split `--limit` budget are all
branches that exist for a store or a configuration that is *broken*, and a
double that behaves correctly cannot reach most of them.
The survivors fall into eleven groups, none of which a test can kill without
trading away something real:

| Group | Example | Why no test kills it |
|---|---|---|
| Exception-code arguments | the `0` in `new StoreException($message, 0, $e)` | Nothing asserts an exception code, and asserting one would pin a value that carries no meaning |
| Unreachable defence in depth | `HmacUrlSigner`'s 2048-byte payload cap | `SignedPayload` caps its three fields at ~600 bytes of canonical JSON, so the cap cannot be reached — lowering it to make it reachable would weaken it |
| Psalm-narrowing guards | `$keyId === ''` before a pattern that already rejects `''` | Dead at runtime by construction; it exists so psalm can narrow to `non-empty-string` without a suppression |
| Redundant-but-deliberate rewinds | `FinfoMimeTypeDetector` rewinding after its sniff | `Upload::stream()` rewinds on every call, so the collaborator's own rewind is unobservable — it stays because "leave the stream where you found it" should hold for each collaborator on its own |
| Equivalent arithmetic | `min($length, $size - $offset)` in `streamRange()` | `LimitedStream` re-clamps the window, so a wrong bound produces identical output |
| Invariant-redundant ledger guards | the eight survivors in `Test\MemoryBlobLedger` | The double keeps `blobs` and `fileBlobs` consistent and never lets a lease exist outside `deleting`, so `\|\|`↔`&&`, the `default` match arm, `max(0, refs - 1)` and the counter re-check in `completeDeletion()` are all unreachable. They mirror `DbBlobLedger`, where the same conditions *are* races and live in SQL |
| Page-size constants | the `500` in every `files($after, 500)`, the `262_144` read size, `iterator_to_array(…, false)`, and the `min`/`max` arithmetic around a remaining budget | Killing them needs fixtures of 500+ rows, and even then most produce identical output — a different page boundary is not a different result. `iterator_to_array`'s preserve-keys flag is unobservable when the result is only iterated |
| `break` versus `continue` in a cursor-paged walk | the `continue` in every "skip this row" branch of `gc`, `verify` and `backfill-hash` | The cursor is advanced *before* the branch and the outer `while` re-pages from it, so breaking out of the inner loop resumes at the very next row. The two really are equivalent here; the cursor is what makes them so |
| Filesystem-walk and manifest-append plumbing in `ImportCommand` | `SKIP_DOTS \| UNIX_PATHS` → `&`, `mkdir()`'s mode and its `\|\|`-chain, `fflush()` after `fwrite()`, `trim()` before `json_decode()`, `$done[$path] = true` → `false`, `break`↔`continue` in the walk | Each is unobservable through the command's output. `UNIX_PATHS` only matters on Windows and `SKIP_DOTS` is re-checked by `isFile()`; the `mkdir` chain's three clauses are the standard race-safe form where each fallback reaches the same `null`; `fclose()` flushes, so only a *killed process* can see a missing `fflush` — which is exactly what it is there for; `trim()` and the `"\n"` concatenation protect each other, so removing either leaves the other parsing; `isset()` is true for `false`; and `break`↔`continue` differ only when a skipped entry precedes a kept one, which directory-iteration order does not guarantee on any filesystem |
| Guards for a store or configuration that is broken | `storeFor()`'s `catch (InvalidConfigException)` in `GcLookups`/`verify`/`backfill-hash`, the `catch (StoreException)` in `OrphanSweep::quarantineOrphan()`, `GcLookups::ledgerRecord()`'s `catch (\InvalidArgumentException)`, and the arithmetic of the budget split in `GcCommand::execute()` | Reaching them needs a double that is wrong in one specific way — a registry that throws for a name it just listed, a store whose delete fails only sometimes — and building it means asserting the double's behaviour rather than the command's. The budget split is arithmetic whose off-by-one produces the same observable outcome for every limit a test would use |
| Console option casts and guards | `(bool) $input->getOption('apply')`, and the `isset() && is_string() && !== ''` chain in each `stringOption()` | Symfony already guarantees the type, so only the `!== ''` half is reachable — and that one *is* tested. The rest exists so psalm can narrow without a suppression |

If a change makes a group disappear, raise `minMsi`. If a change adds an escaped
mutant *outside* these groups the score drops towards the gate — that is the point. Do not
ignore mutators to get past it; strengthen the assertion instead.

Two assertions exist purely to kill subtle mutants and must not be weakened.
`Uuid7IdGeneratorTest::versionAndVariantBytesKeepTheirOwnRandomBits` catches
byte 6 and byte 8 being built from the same random byte — a neighbouring index
still produces something that looks like a UUIDv7. Several exception-message
tests assert a substring that *spans* a concatenation
(`'does not exist and could not be created. Create it and make it writable'`);
asserting only one half lets the operands be swapped undetected.

## Invariants & gotchas

- **The pixel guard fails closed, and JPEG is walked, not windowed.** Review
  1.0 A1: APPn padding pushed the frame header past a 256 KiB prefix and the
  "no dimensions found → skip" branch let a 60000×60000 JPEG through every
  policy. `Policy\ImageDimensions` (`@internal`) follows JPEG segment lengths
  with `seek()` — never a scan for `FFC0` inside a segment, which finds the EXIF
  thumbnail's frame header; between segments it skips stray bytes exactly as
  libjpeg's `next_marker()` does (pass 2, N2), and walks on to SOS: a second
  frame header is undetermined (Pillow measures the last one). GIF is walked block by block
  through `Policy\GifReader` (buffered: one stream call per sub-block would be a
  CPU DoS), and a frame outside the logical screen is undetermined (pass 2,
  N1). TIFF is walked IFD by IFD (N3); a tag written twice counts by its
  largest value, because readers disagree on which one wins. ICO/CUR is
  measured by the PNG or bitmap header behind every directory entry, never by
  the directory's one-byte sizes, which `getimagesize()` trusts. While `maxPixels > 0` a
  JPEG/PNG/GIF/WebP/TIFF/ICO whose dimensions cannot be established is refused. Every prefix read goes through
  `Stream\StreamReader::readUpTo()`: PSR-7 allows a short `read()`, and one call
  is a fragment (B1).
- **One active-content list: `Mime\ActiveMediaTypes`, one configured instance.**
  Core DI binds it from `params['activeMediaTypes']` (`fromConfig()`: `extra`,
  `allowInline` — plugin tier only); `DeliveryPolicyRegistry` carries it to
  `DeliveryOptions` (the facade's presign) and to `check` (`withoutPlugins()`);
  `-web` and `-flysystem` take it from the container. Never `new ActiveMediaTypes()`
  where a delivery decision is made. Any `+xml` type is scriptable whatever the
  list says (pass 2, N8). `ExtensionMap` uses `scriptable()`. Its scriptable
  tier is what `check` refuses on public delivery; the plugin tier (PDF) is only
  forced to download — a public PDF is a legitimate publication. Do not add a
  second list anywhere in the family.
- **`add()` validates every caller field before the write.** The row is built
  with a placeholder path first, so bad metadata, a failing id generator or
  clock write nothing (review 1.0 A2). Only the store's answer is validated
  after `write()`, inside the compensating path, as an `AddException`.
- **Byte caps are enforced during the copy.** `StoreInterface::write()` counts
  bytes as it writes and removes its partial output when the cap is crossed.
  Checking afterwards has already spent the disk, and the whole point is an
  unknown-length body.
- **`Upload::stream()` is always rewound and seekable.** That guarantee is what
  makes sniff → policy → hash → write safe over one input. A non-seekable
  stream is spooled once into `php://temp`, bounded by `maxSpoolBytes`.
- **Publishing is atomic.** Local stores write a `.part` sibling inside the
  freshly created key directory and `rename()` it into place. Staging inside the
  destination is deliberate: `rename()` is only atomic within one filesystem,
  and a shared staging directory is a predictable target.
- **Reads re-check containment.** `realpath()` then `str_starts_with($root . '/')`.
  The relative path was already validated, but a symlink planted inside the tree
  is a separate problem.
- **Capabilities are `instanceof` checks against separate interfaces.** The one
  exception is `StoreUrlProviderInterface`, whose methods return null: a single
  `FlysystemStore` class has to wrap adapters that differ at runtime, and PHP
  interfaces do not appear conditionally.
- **`temporaryUrl()` returns null when it cannot honour `DeliveryOptions`.** A
  presigned URL that serves an HTML file inline from your bucket is worse than
  no presigned URL — falling through to the proxy is the correct answer.
- **Timestamps serialise as `Y-m-d\TH:i:s.uP`, never `ATOM`.** PSR-20 clocks
  report microseconds; ATOM truncates them and `fromArray(toArray($f))` would
  stop equalling `$f`.
- **`Storage` is unique-only.** Compensation may delete the object it just wrote
  precisely because no other row can point at it. Content-addressed sharing has
  a different lifecycle and belongs in `-db`, not behind a flag here.
- **Deduplication ownership is a `BlobId`, never a hash count.** A hash is
  content identity; it is identical across stores, groups and tenants, so a
  hash-keyed reference count lets one tenant delete bytes another still uses.
- **Shared bytes are never deleted inside a request.** `BlobLedgerInterface`
  removal only *schedules*: the last release marks a blob `pending_delete`, and
  only a collector holding a lease deletes, only while both counters are still
  zero in the statement that claims it. `commit()` owns the joint file-row and
  reference transaction for the same reason — sequencing the two in the caller
  makes one of them an orphan or a leak whenever the other fails. It also
  schedules the blob a repointed row leaves: nothing else would.
- **A signed download must not turn the tenant filter off.** The scope rides in
  the token (`SignedPayload::$scopeId`) and `ScopedFileResolverInterface` matches
  it as a second predicate. Disabling the filter is a cross-tenant read of every
  file whose id leaks.
- **`GcCommand` runs four `@internal` classes in a fixed order:**
  `QuarantineSweep`, `ApplicationRowRelease`, `BlobCollection`, `OrphanSweep`.
  The command keeps the options, the refusals, the `--limit` split and the
  report. `GcLookups` holds what they share and is built once per run: it
  remembers the warnings printed. Near-duplicates there are deliberate: an
  unknown `--store` throws (`OrphanSweep`), a row naming a store that is gone
  does not (`GcLookups::storeFor()`). A `gc` test carries `#[Covers]` for the
  classes it exercises, or their mutants count as uncovered.
- **`gc` never unlinks; it quarantines, commits, then purges or restores.**
  Review 2026-11-27 #2: the blob lease guards the ledger row, not the unlink, so
  a collector paused past its lease used to delete bytes a writer re-published
  meanwhile. Now the bytes move into the store's quarantine *before*
  `completeDeletion()`, and a refused commit restores them with put-if-absent
  semantics (`link()`, never `rename()` over a target — `rename()` overwrites).
  Keys are content hashes, so a restored copy and a re-published one are the
  same bytes; no generation is needed in the key. Proven by
  `GcRaceTest::stalledCollectorDoesNotDeleteBytesRepublishedAfterItsLeaseExpired`.
  The half-lease freshness check from 0.8.4 stays as an optimisation; correctness
  no longer depends on it. The run-start quarantine sweep restores an entry the
  ledger still knows unless its lease is live — that is the crash recovery.
- **A key generator and a store layout are configured apart, so check the
  pair.** Review 1.0 A1: flat keys under `DirectoryLayout` deleted a whole
  fan-out bucket per blob. `Store\Layout\LayoutCompatibility` probes behaviourally
  (two keys sharing the fan-out prefix; deletion and derivative of each) and is
  what `-db`'s factory, `-flysystem`'s DI and `check` call. Keep it behavioural —
  a third-party layout will not refuse. `tenantProblem()` is the separate
  tenant-in-key probe (one digest, two scopes); `check` only **warns** on it —
  core cannot see `-db`'s `DedupScope`, and `global` shares across tenants on
  purpose.
- **"Public" is the store's statement, not a type.** `check` treats a store as
  public only through `PubliclyReadableStoreInterface::isPubliclyReadable()`,
  never through `instanceof PublicFileSystemStore` or `publicUrl()` answering
  (a private bucket builds URLs too). The `ownedPrefixes`/`webRoot` warnings stay
  on `PublicFileSystemStore`: they are its constructor arguments.
- **The store root belongs to the store.** `gc --orphans` sweeps every row-less
  file the inventory lists. The local inventory skips hidden entries and, with
  `ownedPrefixes`, everything outside them — a write outside is refused so no
  object of the store escapes its own sweep (review 1.0 B2).
- **The inventory walk is `Store\FileSystem\InventoryWalk`** (`@internal`),
  with the directory listing as a constructor seam. `InventoryWalkTest` counts
  which directories a resumed walk opens — the only way the cursor cut
  (review 1.0 B10) can be seen without timing. A store test that exercises
  the walk carries `#[Covers(InventoryWalk::class)]`, or its mutants count as
  uncovered.
- **`FileSystemStore` is a facade over four `@internal` classes** next to it:
  `StoreRoot` (containment), `StagingFile` (the `.part` copy), `ObjectInventory`
  (owned prefixes, listing, members, the sweep of leftovers) and
  `LocalQuarantine`. Publishing, reads and derivatives stay in the store. The
  inventory is built before the quarantine, so a bad prefix creates no
  quarantine directory. A store test covers the classes it exercises with
  `#[Covers]`, as with the walk.
- **`LocalQuarantine` remembers the key directories whose `original.*` it
  quarantined while other files were inside** (an `ArrayObject`, the store's
  only state, alive for one process: one quarantine object per store). A
  derivative that leaves later takes the emptied directory along; without that
  memory its directory could be a fan-out one, which is never removed. Do not
  replace the memory with "remove any emptied parent": a writer creates a
  fan-out directory and then opens its file inside.
- **An entry without a file goes only an hour after its last change**
  (`LocalQuarantine::EMPTY_ENTRY_AGE`, the mtime of `<token>`). `quarantine()`
  creates the directories and then renames the file in; removing them in
  between fails that rename in another `gc`. The token's own time is no guide:
  it is the application's clock.
- **The names a store uses itself are not names for objects.** `.part` is the
  local store's staging suffix: a target ending in it is refused by `write()`,
  `putIfAbsent()` and `writeDerivative()`, because the inventory never lists
  such a name and the sweep of abandoned writes deletes it by age. Under
  `DirectoryLayout` a derivative whose path would be the file's own
  (`original.<same ext>`) is refused too — it was written over the original.
- **A null or false from a store's read method means "not there".** A store
  that cannot tell throws `StoreException`; answering null during an outage
  makes every file look deleted.
- **One contract for the commands.** `Command\Numbers` reads every bound (zero is
  refused: it meant "no limit" in one command and "one row" in the rest), and
  every JSON report has `ok`, `errors`, `nextCursor` from `Json::cursor()` and
  `log`, with all keys present in every mode
  (`JsonOutputTest::everyReportHasTheSameEnvelopeInEveryMode`). Their
  constructors are `@internal`: the name, options, exit codes and JSON are the API.
- **An exception names one outcome.** `RemoveException`: row gone, object left.
  `FileNotRemovedException`: nothing removed. `UploadFailedException`: the
  client's side could not be read. `StoreException`: the store failed.
- **The lists of active types and extensions are private.** They grow in any
  release, and a public constant whose value changes is a BC break for roave.
- **A listing asks `StoredObjectId::isValid()`** and passes over what is not a
  path. Tightening the grammar must never let a foreign name end `gc`.
- **`files()` with `[]` answers nothing.** `gc` passes null when the fallback
  policy hands references over: `PolicyRegistry::applicationOwnedGroups()`.
- **One quarantine per store.** An entry does not name its store, and every
  store sweeps what it lists by its own rows. `Store\SharedQuarantine` finds
  two local stores over one directory — a `PublicFileSystemStore` counts, by
  its `quarantinePath()` — and two stores listing the same entry;
  `gc` refuses the whole run (dry run too) and `check` fails. Do not turn the
  refusal into a warning: the purge it prevents is not reversible.
- **The plain `Storage` asks the ledger before `remove()`.** With a
  `BlobLedgerInterface` bound it refuses a path the ledger knows — it deletes
  objects outright, and a shared blob has other rows. Core DI passes the
  ledger when a backend binds one.
- **A collected blob is purged at once only when no `ReferenceCheckerInterface`
  is bound.** With one, the entry stays for the retention like every other
  released file of an application-owned group; the run-start sweep restores it
  when referenced again.
- **A quarantine entry is purged only when nothing references it again**
  (rows via the layout, plus the checker — B5), and every entry the ledger does
  not know is checked on *every* run, not only past the retention: a referenced
  one is restored at once (pass 2, N1 — a release interrupted between quarantine
  and row deletion). Only ledger-unknown entries are row-checked: restoring an
  entry another collector holds a live lease on would race its commit. Under a
  bound scope provider that answers a scope such entries are never purged (one
  answering null is a global maintenance entry point and purges). Entries are settled one
  by one (B6), a failed restore is a warning (B7), and a failed quarantine rolls
  back what it moved (B8). A row must never outlive its bytes because of gc.
  `GcSafetyTest::aRowStillPointingAtQuarantinedBytesGetsThemBackOnTheNextRun`
  must not grow a clock jump past the retention — that is what hid N1.
- **Quarantine tokens of one process sort in issue order** (`QuarantineSequence`
  leads the 16-hex part). A test that quarantines twice under a frozen clock
  relies on it; the random half keeps processes apart.
- **`.part` leftovers are collected by age alone** (`AbandonedPartialsInterface`,
  pass 2 maintenance N4): no row points at a staging file, and under a flat
  layout its owner is a live blob, so ownership cannot decide.
- **The orphan sweep checks references after listing, per page, against a
  minimum age.** Review #3: a snapshot of every row read before the walk lost
  uploads between publication and `save()`, and files committed after the
  snapshot. An object is a candidate only when `lastModified < checkedAt −
  minAge`, where `checkedAt` is taken *after* the page is listed; an object with
  no timestamp never is. `GcRaceTest` holds both races and a positive control
  that an old orphan *is* swept — keep the control, or a sweep that does nothing
  passes the race tests.
- **The quarantine is outside the store root.** `FileSystemStore` refuses one
  inside (or around) the root: under the root it would be listed as objects and,
  for a public store, served — a deleted public file would stay downloadable for
  the whole retention. Same filesystem is a `check` warning, not an error:
  across devices `rename()` copies.
- **`gc --orphans` refuses when a `FileScopeProviderInterface` is bound, and
  that refusal is load-bearing.** The referenced-set comes from the repository,
  which filters by the current tenant; the object listing is physical and
  filters by nothing. Under tenancy the difference between them is every other
  tenant's live files, and `--apply` would delete them. There is no scope value
  that fixes it — no single tenant's rows can prove an object unreferenced — so
  the command refuses rather than warning. Blob collection is unaffected: the
  ledger is keyed by physical identity.
- **`filestorage:import` is re-runnable only because of its manifest, and the
  manifest is only correct because of what it does *not* record.** `add()` has
  no natural key — a second run without the manifest writes a second row and a
  second object per file, and nothing afterwards can tell the copies apart. A
  file the policy rejected is deliberately left out, so widening the policy and
  re-running retries exactly those. It is flushed per completed file, not per
  run, because the run it has to survive is the one that did not finish. The
  command also skips the manifest itself when it happens to sit inside the tree:
  the listing is built after the file is opened, so it is otherwise a candidate.
  **Entries are matched on the absolute source path, never the path relative to
  the run's root.** One manifest is meant to cover several roots — a group is
  chosen per run, so the documented recipe is a run per subdirectory — and a
  relative key makes the second run skip a `notes.txt` it never imported and
  report that as a skip, which reads as success. `--limit` bounds the work, not
  the memory: the listing is materialised and sorted up front.
- **`Storage::class` carries the definition and `StorageInterface::class` is an
  alias to it, and the concrete id is not redundant.** With nothing overridden
  the two resolve to one object. The moment an application rebinds the
  interface — which is the documented way to decorate — they resolve to
  different ones: the interface to the wrapper, `Storage::class` to what the
  wrapper wraps. Every decorator — `-db`'s
  deduplicating storage is the first, and quotas/metrics/AV are the documented
  next ones — is bound to the interface and has to be handed the *undecorated*
  facade. With one id the decorator's own dependency resolves to the decorator:
  `CircularReferenceException` from a recipe that reads perfectly, with nothing
  naming the cause. Proven by
  `ConfigWiringTest::anApplicationCanRebindTheInterfaceToSomethingThatWrapsTheBase`,
  and by `-db`'s `theDocumentedApplicationOverrideResolves`, which is the test
  that loads *both* packages' `config/di.php`. Collapsing the alias back into a
  single closure is a silent break of every consumer that decorates.
- **`import` resolves `StorageInterface`, deliberately.** Reaching past the
  facade to a store and a repository would be shorter and would silently import
  everything unique in an application that had enabled deduplication — which is
  the application most likely to be importing a legacy tree.
- **`check` fails on tenant mode with no scoped resolver, and that is the whole
  tenant-wiring gate.** A bound `FileScopeProviderInterface` with nothing binding
  `ScopedFileResolverInterface` leaves a signed download with no scoped way to
  resolve a file — and `-web` requires the resolver outright, so without this the
  symptom is a container error on the first download naming an interface. The
  reverse is *not* an error: `-db` binds a resolver unconditionally, so a
  resolver with no provider is every single-scope installation.
  `verify` and `backfill-hash` need no such treatment — they work per row, so a
  scoped walk covers a subset rather than comparing two different universes.
- **`stat` splits its report along that same line.** Counts and byte totals are
  logical — one tenant's rows correctly answer "how much does this tenant have"
  — so they are printed under a `Group (current scope)` header. "Distinct
  objects" and the sharing savings are physical claims about how many objects
  exist and how many rows point at each, and a scoped walk cannot see the rows
  in other scopes pointing at the same ones: it over-counts objects and
  under-counts sharing. Both are withheld under a bound provider rather than
  estimated. `gc --orphans` refuses because there the physical half decides what
  gets *deleted*; here it only decides what gets printed, so the command runs
  and drops the two numbers it cannot stand behind.
- **Two packages contributing `params['yiisoft/yii-console']['commands']` is
  only safe because the runner merges `params` recursively.** Core names six
  commands there and `-db` names `filestorage:deduplicate`; without recursion
  `yiisoft/config` refuses the *top-level* key, not the leaf. Every Yii3
  application gets the recursion — `ApplicationRunner` constructs `Config` with
  `RecursiveMerge::groups(...$paramsGroups, ...)` — so this holds in practice,
  but a harness that builds `Config` by hand must pass the same modifier or it
  will report a `Duplicate key` that no application would ever see. `-web` and
  `-flysystem` deliberately declare no such key at all: the tolerance is for two
  packages that have commands, not a budget to spend on empty arrays.
  Run `bin/config-merge-harness @filestorage --with=yiisoft/cache:^3.2
  --with=yiisoft/db-sqlite:^2.0` from the monorepo root after any `config/`
  change — it installs the whole family into a throwaway application, lets the
  config plugin write a real merge plan, and merges with the runner's
  modifiers. No package-local test can see its siblings.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types, named arguments, trailing commas.
- **`yiisoft/files` is pinned to `^2.1` for a reason that is not cosmetic.**
  2.0.0 calls `restore_error_handler()` *after* `mkdir()` with no `try/finally`,
  so when its own handler throws — which is exactly what a failed
  `ensureDirectory()` does — the handler stays installed for the rest of the
  process. Every later warning anywhere in the application then surfaces as
  `Failed to create directory "..."`. This package has a test that deliberately
  fails that call, so on `--prefer-lowest` the leak turned an unrelated
  `getimagesizefromstring()` warning in `UploadPolicy` into a directory error.
  2.1.0 wraps the call in `try/finally`.
- Every validation regex ends with `\z`, never `$` — `$` also matches before a
  trailing newline (`docs/evolved-rules.md` ER-001).
- Psalm runs at level 1 over `src/` only. Where a docblock already declares
  `non-empty-string`, psalm treats a runtime `=== ''` check as dead code: put
  the narrow type on the *property* and accept the wide type in the constructor
  whenever the value can come from configuration or a decoded token.
- `config/di.php` is covered by neither cs, nor psalm, nor the tests. Keep
  branching logic out of it — that is why `PolicyRegistry::fromArray()` and
  `DeliveryPolicyRegistry::fromArray()` exist. Verify changes with `php -l` and
  a real `yiisoft/config` merge harness.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.
- **The property-testing corpus uses `actions/cache/restore` + an explicit
  `actions/cache/save` with `if: ${{ !cancelled() }}`.** The combined
  `actions/cache` declares `post-if: "success()"`, and the run that records a
  counterexample is the failing one — so the combined action would never save
  it. The key includes `github.run_attempt` so a re-run does not collide with an
  already-written key.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit), plus
  `llms.txt`, `resources/skills/*/SKILL.md` and `examples/` if usage changed;
  update `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects public API or release safety,
  also run `make release-check`. Paste the output.
