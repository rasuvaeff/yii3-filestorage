# Upgrading

## 0.11 → 1.0

Nothing to change in code or data. Raise core and every `rasuvaeff/yii3-filestorage-*` package to `^1.0` in one
`composer update`: a 0.x satellite does not accept core 1.0.

## 0.10 → 0.11

The last release with breaking changes before 1.0. Core and every
`rasuvaeff/yii3-filestorage-*` package move together.

### Operators

1. **Scripts that read `--format=json`.** `check`, `stat`, `verify` and `gc` share one envelope, and every key is
   there in every mode, null where there is nothing to report:

   | Was | Is |
   |---|---|
   | `verify`: `lastId` | `nextCursor`, null once the last row was checked |
   | `stat`: `nextCursor` as a string | `nextCursor: {"store": null, "after": "…"}`, the shape `gc` had |
   | `stat`: `groups` as a map by name | a list of `{"group", "files", "bytes"}` |
   | `gc`: `error` on a refusal | `ok: false` and `errors: ["…"]`, beside the usual keys |
   | `check`: `accepts`, `directPublicUrl` in `groups` | `allowedMimeTypes`, `allowDirectPublicUrl`, as in `params` |
   | — | `ok` and `errors` everywhere, `storeName` in the `problems` of `verify`, `objectsScanned` in `gc` |

2. **`--limit` and `--max-scan` take a positive whole number.** `0` and anything else end the command with an error.
   For no limit leave the option out (`stat --limit`, `gc --max-scan`).
3. **Exit codes.** `backfill-hash` fails when a row could not be read, `gc` when a quarantine entry could not be settled.
   Both used to exit with 0.
4. **The default manifest of `filestorage:import` moved** from `build/filestorage-import.jsonl` to
   `runtime/filestorage-import.jsonl`. Move the file, or pass `--manifest=build/filestorage-import.jsonl`. While only the
   old one exists the command refuses to run: without it every file would be imported again.

### Application code

| Was | Is |
|---|---|
| `Upload::fromDataUrl(…, $hint, $maxSpoolBytes)` | no by-reference argument; read `$upload->clientMediaTypeHint` |
| `catch (RemoveException)` around a refused `remove()` | `FileNotRemovedException`: nothing was removed. `RemoveException` now always means the row is gone and the object is left |
| `catch (StoreException)` for a stalled upload | `UploadFailedException`, from the type detector and the hashing |
| `ActiveMediaTypes::SCRIPTABLE`, `PLUGIN`, `DEFAULT` | `ActiveMediaTypes::scriptable()->types()`, `(new ActiveMediaTypes())->types()` |
| `ExtensionMap::INERT_EXTENSIONS` | private; ask `extensionFor()` |
| `LayoutCompatibility::assertPaths($paths, $store, $streams)`, `pathsProblem(…, $streams)` | without the stream factory |

A stored media type that is not a media type is delivered as `application/octet-stream` and always as a download.

### Your own stores, layouts, generators and repositories

| Contract | Change |
|---|---|
| `PathGeneratorInterface::generate()` | `(string $groupName, ?string $mediaType)`: the upload is not passed, its name and type are the client's |
| `ContentAddressableStoreInterface::putIfAbsent()` | `(Upload, StoredObjectId, ?string $mediaType = null, int $maxBytes = 0)` |
| `DerivativeUrlProviderInterface::temporaryDerivativeUrl()` | a last parameter `DeliveryOptions $options` |
| `DerivativeResolverInterface::descriptor()` | `(File $file, string $presetName)` |
| `ObjectLayoutInterface::derivativePath()` | `(StoredObjectId $object, DerivativeDescriptor $derivative)`; a derivative lives in its object's directory |
| `ObjectSet` | `siblings()`, `$base` and `$file` are gone; use `fileWithDerivatives()` |
| `BlobLedgerInterface::commit()` | a last parameter `DateTimeImmutable $deleteAfter`, for the blob a repointed row leaves |
| `MaintenanceRepositoryInterface::files()` | a last parameter `?array $groupNames = null`; an empty list is no group |
| `StoreResult::$externalId` | the backend's own identifier, null when it has none besides the path |

**Paths have one spelling.** `StoredObjectId` and `File` refuse an empty or `.` segment, a trailing slash, more than
512 characters and invalid UTF-8. The built-in generators never produced one. With a generator of your own, check the
rows first:

```sql
SELECT id, relative_path FROM filestorage_file
WHERE relative_path LIKE '%//%' OR relative_path LIKE './%' OR relative_path LIKE '%/./%'
   OR relative_path LIKE '%/.' OR relative_path LIKE '%/';
```

A row it returns can no longer be read. Move the object, correct the row, then upgrade.
