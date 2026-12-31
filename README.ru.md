# rasuvaeff/yii3-filestorage

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/yii3-filestorage/v)](https://packagist.org/packages/rasuvaeff/yii3-filestorage)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-filestorage/downloads)](https://packagist.org/packages/rasuvaeff/yii3-filestorage)
[![Build](https://github.com/rasuvaeff/yii3-filestorage/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-filestorage/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/yii3-filestorage/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-filestorage/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/yii3-filestorage/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/yii3-filestorage/php)](https://packagist.org/packages/rasuvaeff/yii3-filestorage)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[English version](README.md)

Один фасад — `add()`, `find()`, `remove()`, `stream()`, `urlFor()` — поверх
сменного физического бэкенда и сменного бэкенда метаданных. Сквозной PSR-7
стриминг, авторитетное определение MIME, правила приёма на группу и выдача,
которая не отдаст загруженный HTML с вашего же origin.

> Используете ИИ-ассистента? В [llms.txt](llms.txt) лежит компактный справочник по API — его можно передать модели.
> В проектах с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) скилл пакета синхронизируется в `.agents/skills/` автоматически при установке.

**Стабильно: SemVer с 1.0.** Помеченное `@api`, раскладка путей по умолчанию и
формат подписанного токена меняются несовместимо только в мажорной версии — см.
[Замороженные решения](#замороженные-решения). Все пакеты
`rasuvaeff/yii3-filestorage-*` версий 1.x требуют ядро `^1.0`.

## Требования

- PHP 8.3 – 8.6
- `ext-fileinfo`
- `psr/clock` ^1.0
- `psr/http-message` ^2.0, `psr/http-factory` ^1.0 (плюс реализация PSR-17 в
  приложении — например `nyholm/psr7` или `httpsoft/http-message`)
- `symfony/console` ^6.4 || ^7.0 || ^8.0
- `symfony/mime` ^6.4.53 || ^7.4.27 || ^8.1.15
- `yiisoft/files` ^2.0

## Установка

```bash
composer require rasuvaeff/yii3-filestorage
```

Ядро сознательно неполно само по себе: оно биндит фасад и собственные сервисы,
но **не** `StoreInterface` и **не** `RepositoryInterface`. Их даёт пакет-бэкенд
либо само приложение.

| Что нужно | Что установить / забиндить |
|---|---|
| Файлы на локальном диске, метаданные в БД | этот пакет + `rasuvaeff/yii3-filestorage-db`, забиндить `FileSystemStore` |
| Файлы в S3/GCS/Azure | этот пакет + `rasuvaeff/yii3-filestorage-flysystem` |
| Подписанные URL, загрузка, поддержка `Range` | добавить `rasuvaeff/yii3-filestorage-web` |
| Просто попробовать | забиндить `FileSystemStore` и `Test\MemoryRepository` вручную (ниже) |
| Производные изображений (превью, пресеты) | добавьте `rasuvaeff/yii3-filestorage-images` (процессор: `ext-imagick` и/или `ext-gd`) |
| Привязка файлов к сущностям (аватар, счёт…) | добавьте `rasuvaeff/yii3-filestorage-attachments` |

### Проводка всего семейства

README каждого пакета показывает свой срез; здесь — сборка целиком. Приложение
с приватными файлами на локальном диске, превью изображений, подписанными URL
и загрузкой:

```bash
composer require rasuvaeff/yii3-filestorage \
  rasuvaeff/yii3-filestorage-db \
  rasuvaeff/yii3-filestorage-web \
  rasuvaeff/yii3-filestorage-images
```

```php
// config/common/di/filestorage.php — единственная проводка, которой нет
// в семействе: физическое хранилище выбирает деплой.
StoreInterface::class => static fn (StreamFactoryInterface $streams): StoreInterface
    => new FileSystemStore(
        name: 'upload',
        rootPath: '/app/runtime/upload',
        streamFactory: $streams,
        // Куда filestorage:gc переносит удаляемое: вне корня и любого веб-корня,
        // на той же файловой системе. Без него gc здесь ничего удалить не может.
        quarantinePath: '/app/runtime/upload-quarantine',
    ),

// Опционально: размеры изображения — в File::$metadata при загрузке.
StorageInterface::class => static fn (Storage $storage): StorageInterface
    => new ImageMetadataStorage($storage),
```

```php
// config/common/params.php — политики групп (ядро), таблицы (-db), пресеты (-images)
return [
    'rasuvaeff/yii3-filestorage' => [
        'policies' => [
            '*' => ['maxBytes' => 20_971_520],
            'avatar' => ['allowedMimeTypes' => ['image/png', 'image/jpeg'], 'maxBytes' => 2_097_152],
        ],
    ],
    'rasuvaeff/yii3-filestorage-db' => [
        'fileTable' => 'filestorage_file',
        'blobTable' => 'filestorage_blob',
        'blobReservationTable' => 'filestorage_blob_reservation',
        'tablePrefix' => '',
    ],
    'rasuvaeff/yii3-filestorage-images' => [
        'presets' => [
            'thumb' => ['version' => 1, 'width' => 200, 'height' => 200, 'fit' => 'cover', 'format' => 'webp'],
        ],
    ],
];
```

```php
// config/common/routes.php
Route::get('/files/{token}')->action(FileDownloadAction::class),
Route::post('/avatars')->action(fn (FileUploadAction $action) => $action), // группа из проводки
```

```php
// config/common/di/db-migration.php — миграции семейства регистрируются
// по namespace (yiisoft/db-migration ^2.1; см. README -db)
MigrationService::class => [
    'setSourceNamespaces()' => [['Rasuvaeff\\Yii3FilestorageDb\\Migration']],
],
```

Когда установлены все четыре, больше ничего не нужно: `-db` биндит
репозиторий и миграции, `-web` — подписывальщик и `ProxyUrlGeneratorInterface`,
`-images` — пресеты, процессор и `DerivativeResolverInterface`, а
`Storage::urlFor()` / `Derivatives::urlFor()` для приватного filesystem-стора
откатываются на подписанный прокси-маршрут. Attachments (`-attachments`) и
Flysystem-хранилища (`-flysystem`) подключаются так же; каждый биндит только
свои ключи, поэтому два пакета семейства не могут конфликтовать при мерже.

## Использование

### Проводка

```php
// config/common/di/filestorage.php
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Yii3Filestorage\Repository\RepositoryInterface;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\FileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\StoreInterface;
use Rasuvaeff\Yii3Filestorage\Test\MemoryRepository;

return [
    StoreInterface::class => static fn (StreamFactoryInterface $streams): StoreInterface
        => new FileSystemStore(
            name: 'upload',
            rootPath: '/app/runtime/upload',
            streamFactory: $streams,
            quarantinePath: '/app/runtime/upload-quarantine',
        ),

    // Только для разработки — все записи теряются вместе с процессом.
    RepositoryInterface::class => MemoryRepository::class,
];
```

Затем проверить:

```bash
./yii filestorage:check
```

### Сохранение

```php
use Rasuvaeff\Yii3Filestorage\StorageInterface;
use Rasuvaeff\Yii3Filestorage\Upload;

// Из HTTP-загрузки.
$file = $storage->add(
    Upload::fromUploadedFile($request->getUploadedFiles()['avatar'], $streamFactory),
    groupName: 'avatars',
);

// Из того, что сгенерировало приложение — отрендеренный PDF, выгрузка.
$file = $storage->add(
    Upload::fromStream($pdfStream, 'invoice-2026-08.pdf', $streamFactory),
    groupName: 'documents',
    description: 'Счёт за август',
    metadata: ['invoiceId' => 4711],
);

// Из пути.
$file = $storage->add(Upload::fromPath('/tmp/import.csv', $streamFactory));

// Из RFC 2397 data URL — rich-text редакторы, JSON API, мобильные клиенты.
$file = $storage->add(Upload::fromDataUrl(
    'data:image/png;base64,' . $base64Payload,
    'logo.png',
    $streamFactory,
    maxSpoolBytes: 5_242_880, // лимит на декодированные байты; 0 — без лимита
));
```

`fromDataUrl()` принимает параметры (`;charset=utf-8`), тип и `;base64` в любом
регистре; заявленный тип попадает в `$upload->clientMediaTypeHint` в нижнем
регистре. Это подсказка, а не факт.

Имя файла от клиента нормализуется один раз, в `Upload`: управляющие символы и
bidi-управляющие (U+202E превращает `invoice<U+202E>gpj.exe` в видимое
`invoiceexe.jpg`) удаляются, невалидный UTF-8 заменяется на U+FFFD, а имя
обрезается до `File::MAX_ORIGINAL_NAME_LENGTH` (255) символов с сохранением
расширения — так оно везде помещается в `VARCHAR(255)`. Это по-прежнему
метаданные, в путь имя не попадает.

`$file` — неизменяемый `File`: `id`, `storeName`, `groupName`, `relativePath`,
`originalName`, `mimeType`, `size`, `description`, `contentHash`, `metadata`,
`createdAt`, `updatedAt`. `toArray()` / `fromArray()` дают точный round-trip,
включая микросекунды.

### Обновление метаданных

Строки обновляются через ту же иммутабельность, что и весь остальной API —
`File::withMetadata()` возвращает новый `File`, репозиторий его сохраняет.
Инжектируйте `RepositoryInterface` рядом с фасадом и вызовите `save()`:

```php
$file = $storage->find($id);

$repository->save($file->withMetadata(
    [...$file->metadata, 'width' => 320, 'height' => 200],
    $clock->now(),
));
```

Аргумент-время — не для красоты: `updatedAt` участвует в валидаторе загрузок,
и изменение метаданных без него отдавало бы устаревшие кэши. `description`
обновляется так же — соберите новый `File` через `File::fromArray()` с
изменённым полем и сохраните.

Рецепт держится на том, что `RepositoryInterface::save()` — **upsert** по
`File::$id`: это часть его контракта. Свой репозиторий, который умеет только
insert, ломает этот рецепт и каждый декоратор, обновляющий метаданные.

### Файлы одной группы

```php
use Rasuvaeff\Yii3Filestorage\GroupFiles;

foreach ((new GroupFiles($repository, 'avatars'))() as $file) { /* ... */ }

// Или только те, у кого в метаданных есть ключ — «все изображения, чей
// размер мы знаем».
foreach ((new GroupFiles($repository, 'avatars', metadataKey: 'width'))() as $file) { /* ... */ }
```

По группе фильтрует репозиторий, по наличию ключа метаданных — этот класс. Ему
нужен maintenance-репозиторий — тот, через который работают `gc` и `stat`
(`$repository instanceof MaintenanceRepositoryInterface`; есть у каждого
настоящего бэкенда, включая `Test\MemoryRepository`). Читается каждая строка
группы: для бэкфилла или аудита годится, для запроса — нет.

### Чтение

```php
$file = $storage->find($id);

$stream = $storage->stream($file);   // PSR-7, основной путь чтения
$bytes  = $storage->content($file);  // с ограничением; бросает ContentTooLargeException
$there  = $storage->exists($file);   // лежат ли байты на месте физически
```

### URL

```php
$url = $storage->urlFor($file);                    // тот, который нужно звать
$url = $storage->urlFor($file, $expiresAt);        // явный срок жизни
```

`urlFor()` применяет политику выдачи группы и затем пробует по порядку:

1. постоянный публичный URL — **только** если группа это явно разрешает;
2. presigned URL самого хранилища (S3 через `-flysystem`);
3. подписанный proxy-URL приложения (`-web`).

`url()` и `temporaryUrl()` отдают шаги 1 и 2 для инфраструктурного кода.
«В сыром виде» — только наполовину: `url()` игнорирует политику выдачи
полностью, а `temporaryUrl()` передаёт хранилищу `DeliveryOptions` группы и
возвращает null, если хранилище не может их соблюсти. Ни тот, ни другой не
смотрит на `allowDirectPublicUrl` — этот шлюз принадлежит `urlFor()`. Прикладной код и шаблоны не должны ветвиться на «а
публичное ли у нас хранилище» — ровно для этого и есть `urlFor()`.

Генератор proxy-URL берёт тенанта из текущего запроса. URL, который строится
вне запроса — в задаче очереди, в письме, — получает генератор, закреплённый за
тенантом файла, через `withProxyUrls()` (`Url\ProxyUrlAwareStorageInterface`, его
реализуют фасад и декораторы этого семейства): метод возвращает копию фасада
и не трогает общий:

```php
$url = $storage->withProxyUrls($proxyUrls->forScope($tenantId))->urlFor($file);
```

Это метод конкретного `Storage` (не `StorageInterface`, чтобы декораторы
продолжали компилироваться); если `StorageInterface` привязан к декоратору,
берите для этого `Storage::class` — URL от декоратора не зависят.

### Группы и политики

Группа — это сценарий, а не папка. Правила приёма задаются один раз в `params`,
вместо повторной валидации перед каждым `add()`:

```php
// config/common/params.php
return [
    'rasuvaeff/yii3-filestorage' => [
        'defaultGroup' => 'common',
        'policies' => [
            'avatars' => [
                'allowedMimeTypes' => ['image/jpeg', 'image/png', 'image/webp'],
                'maxBytes' => 5_242_880,
                'maxPixels' => 40_000_000,
                'requireImageDimensions' => true,
            ],
            'documents' => [
                'allowedMimeTypes' => ['application/pdf'],
                'maxBytes' => 52_428_800,
            ],
            '*' => ['maxBytes' => 20_971_520],
        ],
        'delivery' => [
            '*' => ['allowDirectPublicUrl' => false, 'forceDownload' => true],
        ],
    ],
];
```

**С публичным хранилищем список типов нужен каждой группе, включая `*`.**
`PublicFileSystemStore` (или бакет, объявленный публичным) отдаёт по пути всё,
что в нём лежит, а `*` — политика каждой группы без своей записи. `*` из
примера выше принимает любой тип, поэтому с таким хранилищем
`filestorage:check` на ней падает, даже если у всех названных групп список
есть:

```php
'policies' => [
    'avatars' => ['allowedMimeTypes' => ['image/jpeg', 'image/png', 'image/webp']],
    '*' => ['allowedMimeTypes' => ['image/jpeg', 'image/png', 'image/webp']],
],
```

Загрузка, не прошедшая политику, бросает `PolicyViolationException` **до того,
как хранилище будет тронуто**, — на диск ничего не попадает. Ловите его для
любого отказа или отдельные ветки, которые HTTP-слой отображает в разные
статусы:

```php
use Rasuvaeff\Yii3Filestorage\Exception\PolicyViolationException;
use Rasuvaeff\Yii3Filestorage\Exception\SizeLimitExceededException;
use Rasuvaeff\Yii3Filestorage\Exception\UnsupportedMediaTypeException;

try {
    $file = $storage->add($upload, groupName: 'avatars');
} catch (SizeLimitExceededException) {
    // 413 — maxBytes группы (известный размер или превышен при копировании),
    // лимит spool, data URL сверх лимита или upload_max_filesize PHP.
} catch (UnsupportedMediaTypeException $e) {
    // 415
} catch (PolicyViolationException $e) {
    // 400/422 — лимит пикселей, неизмеряемое изображение
}
```

**Лимит пикселей.** `maxPixels` (по умолчанию 40 М) читается из заголовка
изображения, пиксели не декодируются. JPEG проходится маркер за маркером до
заголовка кадра, сколько бы метаданных (ICC, XMP, Photoshop) ему ни
предшествовало, а лишние байты между сегментами пропускаются так же, как их
пропускает libjpeg; второй заголовок кадра до начала скана отвергается (Pillow
мерил бы по последнему). GIF проходится блок за блоком: у каждого кадра свой размер, и
кадр, не помещающийся в логический экран, отвергается — экран 1×1 вокруг кадра
8000×8000 и есть GIF-бомба. TIFF меряется по цепочке каталогов, где бы писатель
её ни положил (считается самая большая страница, тег, записанный дважды, — по
наибольшему значению, каталог без размеров пропускается; BigTIFF не меряется).
ICO и CUR меряются по изображениям внутри — по заголовку PNG или bitmap за
каждой записью каталога, считается наибольшее — и никогда по однобайтным
размерам, которые заявляет сам каталог. JPEG,
PNG, GIF, WebP, TIFF или ICO, размеры которых установить не удалось,
**отвергаются**, пока `maxPixels > 0`: спрятанный заголовок — ровно то, чем
бомба декомпрессии проходит фиксированное окно. Любой другой растровый формат
(AVIF, HEIC, BMP…) меряется только по первым 256 KiB и проходит без замера,
если размер там не найден, — если не включён `requireImageDimensions`. Включайте
его (или задавайте allow-list без таких форматов) для групп, чьи файлы попадают
в декодер изображений.

**Ссылки, которыми владеет приложение.** По умолчанию строка `File` *и есть*
ссылка: она живёт, пока приложение её не удалит (`'referencesOwnedBy' => 'rows'`).
Приложение, у которого ссылки — это URL внутри текста или JSON, ставит этим
группам `'referencesOwnedBy' => 'application'` и привязывает
`Reference\ReferenceCheckerInterface` — по путям, пачкой на страницу:

```php
use Rasuvaeff\Yii3Filestorage\Reference\ReferenceCheckerInterface;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;

final readonly class TextColumnReferences implements ReferenceCheckerInterface
{
    public function referenced(string $storeName, array $objects): array
    {
        // Индекс путей, упомянутых в текстовых колонках, строится один раз
        // на прогон; ответы — по нему.
        return array_values(array_filter(
            $objects,
            fn (StoredObjectId $object): bool => $this->index->mentions($object->relativePath),
        ));
    }
}
```

Тогда `filestorage:gc` освобождает строки этих групп, которые старше
`--min-age` и которые checker больше не называет: общий блоб — через ledger,
уникальный объект — в карантин хранилища, откуда его можно вернуть в течение
`--retention` (по умолчанию 7 дней). Checker спрашивается ещё раз прямо перед
карантином блоба и при подметании orphans, так что URL, вставленный обратно в
текст за это время, сохраняет свои байты.

Две ловушки checker'а, который сканирует текстовые колонки, обе встречены на
настоящем приложении:

- **Пропускайте таблицы самого пакета.** `filestorage_file.relative_path` (и
  таблицы блобов) называют каждый сохранённый файл. Скан «всех текстовых
  колонок», который их включает, отвечает «есть ссылка» на каждую строку, и
  ничего никогда не освобождается.
- **Ищите все формы, в которых приложение пишет ссылку.** URL
  (`/uploads/blobs/…`) и путь внутри хранилища (`blobs/…`, например в колонке
  кэша картинок) — обе ссылки. Checker, который ищет только одну форму,
  освобождает файлы, которые ещё называет другая.

### Параметры

| Ключ | По умолчанию | Смысл |
|---|---|---|
| `defaultGroup` | `common` | Группа, если `add()` вызван без неё |
| `maxInlineBytes` | 8 MiB | Ограничение для `content()` |
| `integrityHashMaxBytes` | `0` | `0` оставляет `contentHash` пустым; положительное значение включает ограниченный SHA-256 |
| `defaultUrlTtl` | `PT1H` | Срок жизни, который `urlFor()` берёт по умолчанию |
| `extensionOverrides` | `[]` | Media type ⇒ расширение, поверх таблицы `symfony/mime`; ключи в любом регистре. Активные и исполняемые типы (HTML, SVG, XML и любой тип `+xml`, JS, скрипты, исполняемые файлы) сохраняются как `.bin`, если не переопределить их здесь |
| `activeMediaTypes` | `['extra' => [], 'allowInline' => []]` | Единый список активного контента семейства (`Mime\ActiveMediaTypes`, привязан в DI). `extra` добавляет типы; `allowInline` выпускает типы уровня плагинов (`application/pdf`), так что группа с `forceDownload => false` показывает их inline — и в прокси, и по подписанной ссылке. Исполняемый браузером тип выпустить нельзя |
| `policies` | `['*' => …]` | Правила приёма на группу и `referencesOwnedBy` |
| `delivery` | `['*' => …]` | Правила выдачи на группу |
| `gc` | `leaseTtl` `PT5M`, `gracePeriod` `PT1H`, `retention` `P7D` | Интервалы `filestorage:gc` (ISO 8601, строго положительные): аренда блоба, ожидание освобождённого блоба и `--min-age` по умолчанию (держите не меньше `deleteGracePeriod` из `-db`), `--retention` по умолчанию |

### Обработка сбоев

Каждый `add()` атомарен сам по себе: либо строка метаданных вместе с объектом,
либо ничего.

| Что упало | Что вы получите |
|---|---|
| Политика отвергла загрузку | `PolicyViolationException`; ничего не записано |
| Невалидные metadata, имя группы или другое поле вызывающего | `InvalidArgumentException`; ничего не записано |
| `maxBytes` группы перейдён телом неизвестной длины | `UploadSizeException` (это `PolicyViolationException` и `SizeLimitExceededException`); частичный объект удалён |
| Что угодно упало после записи (сохранение метаданных, негодный ответ хранилища) | `AddException`; строка, если она всё же сохранилась, и объект удаляются. Если репозиторий не отвечает, объект остаётся сиротой для `filestorage:gc` |
| Загрузку не прочитать: PHP её отверг, чтение тела упало или оборвалось до конца | `UploadFailedException` или `StoreException`, если хранилище уже копировало тело; ничего не остаётся |
| `remove()` упал после удаления строки | `RemoveException`; объект — сирота для `filestorage:gc` |
| `remove()` отвергнут или упал до удаления | `FileNotRemovedException`; строка и объект на месте |
| Строку не удалось ни удалить, ни прочитать снова | Исключение репозитория как есть: осталась ли строка, неизвестно. Объект на месте |

`addMany()` нет. Атомарная пачка невозможна ни на файловой системе, ни в
объектном хранилище, а метод с таким именем это обещал бы. Пройдите циклом по
`add()` и обработайте частичный сбой явно.

### Контракты дедупликации

`Storage` никогда не разделяет байты: каждый `add()` владеет своим уникальным
объектом — именно поэтому компенсация может безопасно удалить то, что только
что записала. Разделение по содержимому — другой жизненный цикл, он живёт в
`rasuvaeff/yii3-filestorage-db`. Но контракты, которые он координирует,
объявлены здесь, чтобы потребитель мог реализовать или подменить их без
зависимости от пакета БД.

Там, где привязан `BlobLedgerInterface`, обычный `Storage` по-прежнему доступен
по имени класса, а его `remove()` удаляет объект сразу. Поэтому он сначала
спрашивает ledger и отвергает исключением `FileNotRemovedException` файл, путь которого
ledger знает: эти байты могут принадлежать и другим строкам, и отдать одну
ссылку умеет только дедуплицирующее хранилище. Удаляйте через то, что привязано
как `StorageInterface`.

| Тип | Роль |
|---|---|
| `Store\BlobLedgerInterface` | Кто владеет разделяемыми байтами и как долго. Reserve → publish → commit, а удаление только *планирует* blob |
| `Store\BlobId` | Физическое владение: один объект в одном хранилище. Не хеш содержимого — тот одинаков для разных хранилищ, групп и тенантов |
| `Store\BlobState` | `writing`, `active`, `pending_delete`, `deleting` — четыре состояния, между которыми происходят все сбои дедупликации |
| `Store\BlobToken` | Непрозрачный дескриптор, выданный реестром. По одному на притязание, чтобы упавший писатель освобождал только своё |
| `Store\BlobReservation` | Истекающее притязание писателя на время публикации байт. На одном blob их может быть несколько |
| `Store\BlobLease` | Эксклюзивное истекающее право на удаление. Не больше одного на blob; после истечения его можно перехватить — так восстанавливается упавший сборщик |
| `Store\BlobRecord` | Read-only снимок строки реестра для `gc`, `verify` и `stat` |
| `Exception\BlobBusyException` | Временная ошибка: blob удаляется, повторить после истечения lease |
| `Exception\LedgerException` | Не временная: резервация, файл или содержимое не совпадают с тем, что держит реестр |

Правило, на котором держится весь дизайн: **разделяемые байты никогда не
удаляются внутри запроса.** Последнее освобождение только помечает blob как
`pending_delete`; удаляет только сборщик, только под lease и только пока
счётчики ссылок и резерваций всё ещё нулевые в том же самом операторе, который
берёт lease.

**Локальные хранилища — content-addressable (0.10).** `FileSystemStore` и
`PublicFileSystemStore` реализуют `ContentAddressableStoreInterface`:
`putIfAbsent()` пишет во временный `.part` со случайным именем и публикует через
`link()`, который не трогает существующую цель, поэтому оба писателя одинакового
содержимого успешны, а существующие байты переиспользуются после сверки размера
(другой размер — `StoreException`, переиспользование сверх `maxBytes` вызывающего —
`UploadSizeException`). Это позволяет дедупликации `-db` работать на локальном
диске, публичном или нет.

**Генератор ключей должен подходить к раскладке хранилища.** Они настраиваются в
двух местах, и несовпадение удаляет чужие байты: плоские ключи
(`FlatSha256KeyGenerator`) под раскладкой по умолчанию `DirectoryLayout` при
удалении одного блоба удаляли всю корзину `ab/cd/`. `DirectoryLayout` теперь
отвергает любой файл с именем не `original` / `original.<ext>` (хранилище сообщает это как `StoreException`), а
`Store\Layout\LayoutCompatibility` проверяет пару по поведению: берёт два ключа
из одного каталога и спрашивает раскладку, что удалит удаление каждого и где
лежит производная каждого. Ключи содержимого делят префикс корзины по
построению; для генератора путей она вытягивает до 4096 путей в поисках двух в
одном каталоге и, если таких нет (каталог на файл), проверяет первые два.
Раскладка, которая ошибается только на формах, редко выдаваемых генератором,
всё ещё может пройти. Вызывайте её везде, где
генератор встречается с хранилищем; фабрика `-db` и `filestorage:check` вызывают:

```php
use Rasuvaeff\Yii3Filestorage\Store\Layout\LayoutCompatibility;

LayoutCompatibility::assertContentKeys($keys, $store);           // InvalidConfigException
LayoutCompatibility::assertPaths($pathGenerator, $store);
$problem = LayoutCompatibility::contentKeysProblem($keys, $store->layout()); // ?string
```

Вторая проверка спрашивает, сохраняет ли генератор ключей содержимого **тенанта**
в ключе вообще: она строит ключ для одного дайджеста в двух скоупах и сравнивает.
`FlatSha256KeyGenerator(prefix: …)` его не сохраняет, и одинаковые байты двух
тенантов попали бы в один объект. Намеренно ли это, знает только вызывающий
(скоуп дедупликации `global` в `-db` разделяет байты специально), поэтому
`filestorage:check` сообщает об этом **предупреждением**, когда привязан
`FileScopeProviderInterface`, а `-db` отказывает такой паре при сборке в
тенантных скоупах:

```php
$problem = LayoutCompatibility::tenantProblem($keys);                  // ?string, скоупы 'tenant-a'/'tenant-b'
$problem = LayoutCompatibility::tenantProblem($keys, $scopeA, $scopeB); // ваши настоящие строки скоупов
LayoutCompatibility::assertTenantKept($keys);                          // InvalidConfigException
```

### Тенантный scope

Два контракта, оба опциональные, оба по умолчанию не связаны:

| Интерфейс | Кто биндит | На что отвечает |
|---|---|---|
| `Repository\FileScopeProviderInterface` | ваше приложение | «какой тенант в этом запросе?» — из `rasuvaeff/yii3-tenancy`, сессии, поддомена или константы |
| `Repository\ScopedFileResolverInterface` | `rasuvaeff/yii3-filestorage-db` | «дай этот файл *в этом scope*» |

Второй существует потому, что у подписанной загрузки нет окружающего тенанта —
в этом и смысл подписи, — и соблазнительный «фикс» состоит в том, чтобы
отключить тенантный фильтр для скачиваний. Такой фикс — межтенантное чтение
любого файла, чей id утёк. Вместо этого scope едет внутри подписанного токена
(`SignedPayload::$scopeId`) и сверяется вторым предикатом.

**У `File` нет scope, и это решено.** Scope — фильтр репозитория, а не свойство
объекта: `File`, прочитанный через ограниченный репозиторий, принадлежит
окружающему тенанту по построению, а прочитанному из точки входа обслуживания
назвать тенанта нечем. Код вне запроса — задача очереди, письмо — сам называет
тенанта там, где это важно: `HmacProxyUrlGenerator::forScope()` вместе с
`withProxyUrls()`. Ни то, ни другое не входит в `StorageInterface` и
`ProxyUrlGeneratorInterface`: они остаются свободными от тенантности для
установки, где её нет.

## Замороженные решения

Две вещи нельзя изменить после первого релиза, поэтому они решены сразу.

**Раскладка путей — директория на файл, по умолчанию.** `DirectoryLayout` —
замороженный дефолт: каждый генератор отдаёт
`<…>/<key>/original.<ext>`, никогда не голое имя файла, а `delete()` удаляет
именно *директорию*. Это то, что позволяет превью лежать в `<key>/thumb.webp`
без изменения схемы, и то, что не даёт производным утекать при удалении файла.
Рендер описывается через `DerivativeDescriptor` — это *именованный* пресет, а не
свободные размеры: свободные параметры превращают одну загрузку в неограниченное
множество адресуемых производных. Результат записи хранилище отдаёт как
`DerivativeObject`. Отдача рендера по HTTP идёт через
`Store\DerivativeResolverInterface` (фасад `Derivatives` из `-images` реализует
его, `-web` потребляет — они не зависят друг от друга), а
`Url\ProxyUrlGeneratorInterface::variantUrl()` выпускает подписанный
прокси-URL для варианта, причём имя варианта внутри HMAC.
Расширение берётся из **определённого** media type через таблицу
`symfony/mime`; имя файла от клиента в нём не участвует, а нераспознанный тип
даёт `original.bin`.

Хранилище можно вместо этого **один раз, до появления данных**, настроить на
`Store\Layout\FlatSiblingLayout` — для плоского content-addressed дерева вида
`blobs/ab/cd/<sha>.<ext>` (`Path\FlatSha256KeyGenerator`), где производные лежат
рядом с оригиналом как `<sha>-<name>.<ext>`. Тогда `delete()` удаляет оригинал
и всех соседей `<sha>-*`; в базе имени не может быть `-` и `.`, а файл с
неподходящим именем отвергается, а не угадывается. Одни и те же байты под
другим расширением (`<sha>.jpg` и `<sha>.bin`) — два файла: удаление одного
оставляет другой. Их производные названы только по базе, поэтому они общие, и
удаление любого из двух их убирает; при следующем обращении они создаются
заново. Производная — это только `<sha>-*`: миниатюра, которую приложение само
назвало по полному имени файла (`<sha>.jpg-s.webp`), вместе с оригиналом не
удаляется. Обход orphans не трогает её, пока хоть одна строка называет файл с
этой базой, и собирает после, поэтому такому приложению нужен
`gc --orphans`. Раскладка выбирается на
хранилище через конструктор (`layout:`), а `StoreInterface::layout()` сообщает
`gc` и писателям производных, какая из них действует. `DirectoryLayout` плоский
ключ отвергает сразу (см. *Контракты дедупликации*).

`FlatSha256KeyGenerator(prefix: 'blobs')` принимает существующее дерево как есть:
ключи становятся `blobs/ab/cd/<sha>.<ext>`, а аргумент scope **игнорируется**,
поэтому это для однотенантной установки, где область дедупликации и так
глобальная. Без `prefix` первым идёт scope, как раньше.

Корень, который одновременно веб-корень, обычно хранит и собственные файлы
приложения. **Корень принадлежит хранилищу**: `gc --orphans` считает orphan
любой файл под ним без строки. Скрытые записи (`.htaccess`, `.well-known/`)
никогда не перечисляются; всё остальное, что приложение держит там, исключается
через `ownedPrefixes` — инвентарь тогда только эти поддеревья, а запись вне них
отвергается. Перечислять там имена групп можно, пока какая-нибудь группа не
назовётся как каталог приложения; `RandomPathGenerator(prefix: 'files')` кладёт
все группы в одно поддерево (`files/<group>/ab/cd/<key>/original.<ext>`), и
`ownedPrefixes: ['blobs', 'files']` покрывает любую запись. `webRoot` позволяет
`PublicFileSystemStore` отвергнуть карантин внутри корня документов (внутреннее
хранилище проверяет только свой корень):

```php
new PublicFileSystemStore(
    new FileSystemStore(
        name: 'uploads',
        rootPath: '/app/public/uploads',
        streamFactory: $streams,
        quarantinePath: '/app/runtime/uploads-quarantine',
        layout: new FlatSiblingLayout(),
        ownedPrefixes: ['blobs', 'files'],
    ),
    baseUrl: '/uploads',
    webRoot: '/app/public',
);

// and, in the application's DI, the prefixed path generator:
PathGeneratorInterface::class => static fn (ExtensionMap $extensions): PathGeneratorInterface
    => new RandomPathGenerator($extensions, prefix: 'files'),
```

**Формат токена.** `v1.<key-id>.<expires>.<base64url payload>.<base64url hmac>`,
HMAC-SHA256 по всему, что стоит до подписи. Payload — канонический JSON
`{fileId, variant, scopeId}`: вариант находится внутри подписи, поэтому токен,
выпущенный для отредактированного или уменьшенного рендера, нельзя переиграть
на оригинал. Идентификатор ключа входит в аутентифицированный конверт, поэтому
ротация не ломает ещё живые URL, пока предыдущий ключ остаётся в связке.

## Расширение

`StorageInterface` — обычный интерфейс с `final`-реализацией, поэтому квоты,
метрики, трассировка и антивирусная проверка — это **декораторы, которые вы
пишете**, а не пакеты, которые вы ставите:

```php
final readonly class QuotaStorage implements StorageInterface
{
    public function __construct(private StorageInterface $inner, private Quotas $quotas) {}

    public function add(Upload $upload, ?string $groupName = null, /* … */): File
    {
        $this->quotas->assertRoom($upload->size());

        return $this->inner->add($upload, $groupName, /* … */);
    }

    // … остальное делегировать
}
```

Забиндите свой декоратор на `StorageInterface` в слое приложения, а внутренний
фасад принимайте как `Storage`, а не как `StorageInterface`:

```php
// config/common/di/filestorage.php
use Rasuvaeff\Yii3Filestorage\Storage;
use Rasuvaeff\Yii3Filestorage\StorageInterface;

return [
    StorageInterface::class => static fn (Storage $inner, Quotas $quotas): StorageInterface
        => new QuotaStorage($inner, $quotas),
];
```

Ядро биндит два идентификатора на один фасад: `Storage::class` его строит, а
`StorageInterface::class` — алиас на него. `Storage::class` — тот идентификатор,
который продолжает означать «обычный фасад» после того, как приложение
переопределило интерфейс: декоратор, запросивший `StorageInterface`, получил бы
сам себя, и контейнер ответит `CircularReferenceException` на рецепт, который
читается безупречно. Конструктор выше остаётся типизированным как
`StorageInterface`, чтобы класс тестировался любым дублем; конкретный
идентификатор называет только проводка.

Форкать ядро ради этого не нужно.

**Своё хранилище.** У `StoreInterface` теперь есть `layout()` (возвращайте
`DirectoryLayout`, если не задумано иное), а `delete()` удаляет то, что называет
`ObjectLayoutInterface::deletion()`. `MaintenanceStoreInterface` перечисляет
`StoredObject` (id, время изменения, размер — время null, если бэкенд его не
знает, и такой объект `gc` не удалит никогда) и реализует карантин:
`quarantine(ObjectSet, $now)` переносит существующие элементы набора под одну
запись `QuarantinedObject`, `restore()` возвращает их, не перезаписывая ключ,
который снова существует, `purge()` стирает запись, `quarantined()` перечисляет
записи от старых к новым, а `quarantineProblem()` сообщает `filestorage:check`,
что не так с конфигурацией. Карантин не должен попадать в `objects()` и не должен
быть публично читаемым. `ReferenceAuthority` в политике группы — единственное,
что приложение настраивает для ссылок, которыми владеет само.

## Тестирование своего кода

Тестовые двойники лежат в `src/`, а не в `tests/`, — чтобы они действительно
устанавливались:

| Класс | Зачем |
|---|---|
| `Test\InMemoryStore` | Хранилище без диска. Реализует только базовый контракт и maintenance — **не** URL и не Range, чтобы можно было проверить поведение кода, когда хранилище не умеет presign |
| `Test\UrlCapableInMemoryStore` | Вариант с URL, композицией над `InMemoryStore` — `StoreUrlProviderInterface` с переключателями `publicUrls`/`temporaryUrls`, чтобы проверять лестницу фолбэков `urlFor()` (публичный → временный → прокси) без объектного хранилища |
| `Test\MemoryRepository` | Метаданные в массиве |
| `Test\MemoryBlobLedger` | Машина состояний дедупликации в массиве: оживление, истечение резерваций, перехват lease, условное завершение. Чего он не воспроизводит — конкурентности: у PHP-массива нет уровней изоляции, поэтому доказывать корректность гонки двух писателей всё равно нужно на БД |

Двойника часов здесь сознательно нет: `InMemoryStore` и `Storage` принимают
любые PSR-20-часы, а в Yii-приложении уже есть
`Yiisoft\Test\Support\Clock\StaticClock`. Свой второй был бы дублированием,
а не удобством.

```php
$store = new InMemoryStore('test', $streamFactory, new StaticClock($now));
$storage = new Storage(
    stores: new StoreRegistry([$store]),
    repository: new MemoryRepository(),
    // …
);

$file = $storage->add(Upload::fromStream($stream, 'a.txt', $streamFactory));

Assert::same($store->writeCount(), 1);
Assert::same($store->bytesAt($file->relativePath), 'hello');
```

## Безопасность

| Граница | Правило |
|---|---|
| Media type | Авторитетен только вывод `finfo`. Тип от клиента сохраняется для диагностики и никогда не попадает ни в политику, ни в путь, ни в заголовок ответа. Тело, которое останавливается внутри окна определения типа (пустое чтение до конца), — это `UploadFailedException`, и ничего не записывается: тип пришедшего фрагмента не есть тип файла. Сохранённый тип, который не является медиатипом (`Mime\WellFormedMediaType`), отдаётся как `application/octet-stream` и на скачивание |
| Пути | Всегда генерируются, никогда не берутся из запроса. `StoredObjectId` отвергает `..`, NUL, обратные слеши и абсолютные пути; локальные хранилища перепроверяют вложенность через `realpath()` после разрешения, поэтому подложенный симлинк не даст прочитать что-то вне корня |
| Исходное имя файла | Только метаданные. В путь оно не попадает; `Upload` смотрит только на его первые 4 KiB (плюс расширение), удаляет управляющие символы, bidi и прочие невидимые символы форматирования (кроме ZWJ и ZWNJ), разделители строк и абзацев и обрезает имя до 255 символов |
| Размер на входе | Неперематываемая загрузка буферизуется с конечным лимитом; ничего сверх `maxBytes` группы не остаётся опубликованным: локальное хранилище останавливает копирование на пределе, удалённое может проверить после загрузки и удалить |
| Decompression bomb | `maxPixels` проверяется по заголовку изображения; JPEG проходится маркер за маркером, так что набивка метаданными не спрячет заголовок кадра; кадр GIF больше своего экрана отвергается; каталог TIFF находится, где бы он ни лежал. JPEG/PNG/GIF/WebP/TIFF, чьи размеры установить не удалось, отвергается; прочие форматы меряются только по префиксу 256 KiB. Пиксели не декодируются никогда |
| Активный контент | Один список, `Mime\ActiveMediaTypes` (исполняемые браузером: HTML, XHTML, SVG, XML и любой тип `+xml`, XSLT, MathML, JavaScript, RSS/Atom; плагины: PDF, Flash), один экземпляр, настроенный параметром `activeMediaTypes`. Его несёт `DeliveryPolicyRegistry`, поэтому `DeliveryOptions` ставит для них всех `attachment` и подписанная ссылка никогда не отдаёт их inline; `check` запрещает на публичных URL всё, кроме уровня плагинов; `ExtensionMap` сохраняет исполняемые браузером типы как `.bin` |
| Публичные пути по содержимому | Ключ дедуплицированного объекта — SHA-256 его байтов (`blobs/ab/cd/<sha>.<ext>`). В публичном хранилище любой, у кого есть те же байты, вычислит URL, узнает, хранит ли их сайт, — и скачает. Случайные ключи (128 бит) не угадать; ключи содержимого угадываемы по замыслу. Не кладите группы с приватными файлами в публичное хранилище с адресацией по содержимому |
| Прямые публичные URL | Выключены по умолчанию. `filestorage:check` **падает**, когда группа сочетает их с разрешительным списком или с исполняемым браузером типом — и когда зарегистрировано публично читаемое хранилище, для каждой группы: оно отдаёт объекты по пути независимо от `allowDirectPublicUrl`. Хранилище сообщает об этом через `Store\PubliclyReadableStoreInterface::isPubliclyReadable()`: `PublicFileSystemStore` — всегда, хранилище бакета — когда оно настроено как публичное (ответа `publicUrl()` недостаточно: S3-адаптер строит URL объектов и для приватных бакетов) |
| Подписанные URL | HMAC-SHA256 по версии, id ключа, сроку и каноническому payload; строгие проверки длины и схемы; `hash_equals()`; ротация через связку ключей; ключ короче 32 байт — ошибка конфигурации |
| Дедупликация | Владение — это физический `BlobId`, а не счётчик по хешу: хеш есть идентичность содержимого и ничего не говорит о том, кому принадлежат байты |

То, что `finfo` распознал `image/svg+xml`, ничего не говорит о безопасности
инлайновой отдачи: SVG с вашего origin — это примитив для stored XSS. Держите
SVG вне групп, которым разрешены прямые публичные URL, и дайте `-web`
принудить скачивание. Приложение, которое действительно отдаёт публичные SVG
через `<img>`, явно возвращает расширение `.svg`:
`'extensionOverrides' => ['image/svg+xml' => 'svg']`.

Загруженные изображения сохраняют EXIF, а там на большинстве телефонных фото
есть GPS-координаты. Никто не ожидает, что загрузка аватара опубликует его
домашний адрес, — вырезайте метаданные или перекодируйте, если файлы будут
отдаваться публично.

## Консоль

| Команда | Что делает |
|---|---|
| `filestorage:check` | Показывает проводку, раскладку и возможности каждого хранилища, тенантный режим и правила каждой группы; падает на небезопасном сочетании выдачи, на тенантном режиме без scoped-резолвера, на двух хранилищах с одним карантином и на генераторе путей, который раскладка хранилища не умеет удалять по одному; предупреждает о генераторе ключей содержимого, который раскладка не умеет удалять по одному (на любом хранилище: в какое пишет дедупликация, знает только `-db`, и его фабрика такую пару отвергает); предупреждает о `PublicFileSystemStore`, владеющем всем корнем или без `webRoot`, о генераторе ключей содержимого, теряющем тенанта при привязанном провайдере скоупа, и о группе со ссылками приложения без проверяльщика ссылок. Публично читаемые хранилища показывают возможность `public` |
| `filestorage:stat` | Количество и размер по группам плюс то, сколько сэкономило разделение объектов (физические цифры не выводятся в тенантном режиме) |
| `filestorage:verify` | Показывает строки, у которых пропал объект; `--deep` перечитывает каждый и сверяет хэш — `corrupt` для чужих байтов или длины, `unreadable` для чтения, оборванного до EOF, и для хранилища, которое не смогло ответить |
| `filestorage:backfill-hash` | Проставляет `contentHash` строкам, записанным до включения хэширования; оборванное чтение или чтение с длиной, отличной от строки, ничего не пишет |
| `filestorage:gc` | Собирает неиспользуемые общие блобы, а с `--orphans` — объекты, на которые не ссылается ни одна строка, и файлы `.part`, оставленные упавшими записями |
| `filestorage:import <dir>` | Загружает дерево каталогов обычным путём записи, пропуская то, что манифест уже записал как импортированное |

`gc`, `backfill-hash` и `deduplicate` из пакета `-db` **по умолчанию только
отчитываются и действуют лишь с `--apply`**. Команда, которая удаляет с первого
запуска, рано или поздно запускается не на той базе. У `verify` `--apply` нет
вовсе: что делать с пропавшим объектом — восстановить, перезалить, удалить
строку — команда решать за вас не должна.

Четыре отчётные команды (`check`, `stat`, `verify`, `gc`) принимают
`--format=json`: stdout становится ровно одним машиночитаемым объектом —
стабильные ключи, счётчики и строки вместо таблиц, — а всё, что текстовый
режим напечатал бы, приезжает внутри него под `log`: дашборд или cron-обёртка
парсит, а не скрейпит. Оболочка у всех четырёх одна, и каждый ключ есть в любом
режиме, `null` — когда сказать нечего:

| Ключ | Смысл |
|---|---|
| `ok` | Вердикт прогона |
| `errors` | Почему команда отказалась или не закончила; находки `verify` лежат в его `problems` |
| `nextCursor` | `{"store": …, "after": …}` — опции, продолжающие прогон, или null, если он дошёл до конца |
| `log` | То, что напечатал бы текстовый режим |

`verify` завершается ненулевым кодом при любой находке, `backfill-hash` — если
строку не удалось прочитать, `gc` — если отказался, не смог прочитать настроенный
карантин или оставил в нём неразобранную запись. `--limit` и `--max-scan` — положительные целые числа: ноль
отвергается, а не означает «без предела».

`verify`, `backfill-hash` и `stat` идут по id страницами и печатают, где
остановились, так что таблица, слишком большая для одного прогона,
обрабатывается серией ограниченных:

```bash
./yii filestorage:verify --limit=10000
# Last id: 019603f2-…
./yii filestorage:verify --limit=10000 --after=019603f2-…
./yii filestorage:stat --limit=100000 --after=019603f2-…   # JSON: nextCursor
```

`stat` по окну (`--after` или остановка по `--limit`) говорит об этом: уникальные
объекты и экономия посчитаны только внутри окна (JSON: `windowed`).
Чтобы посчитать уникальные объекты, `stat` держит в памяти по записи на каждую
строку прогона (в тенантном режиме, где физические цифры не выводятся, — ни
одной): на таблице в десятки миллионов строк ограничивайте прогон через `--limit`.

`gc --orphans` листает хранилище по путям: `--max-scan=N` ограничивает число
просмотренных объектов, и когда он или `--limit` останавливает подметание
раньше, печатается `Resume with --orphans --store=<name> --after=<path>`
(JSON: `nextCursor`). Курсор принадлежит одному хранилищу, а прогон без
`--store` всегда начинает с первого — поэтому при нескольких хранилищах ставьте
подметание в cron по хранилищу:

```bash
./yii filestorage:gc --apply --orphans --store=uploads --max-scan=50000
./yii filestorage:gc --apply --orphans --store=private --max-scan=50000
```

Когда `--limit` израсходован освобождёнными строками и блобами, подметание не
начинается и говорит об этом (`Orphan sweep skipped`, JSON
`orphanSweepSkipped: true`), а не сообщает о нуле orphans. `nextCursor` при этом
тоже null: обхода не было.

`gc`, `verify`, `backfill-hash` и `stat` требуют бэкенда, реализующего
`MaintenanceRepositoryInterface` (`-db` реализует). `gc` вдобавок собирает общие
блобы только когда привязан `BlobLedgerInterface`; без него он всё равно
подметает orphans. С `--apply` это **единственное** место в семействе, которое
удаляет байты, нужные другому запросу, и делает это под эксклюзивной арендой блоба с
истечением — см. раздел про дедупликацию в `-db`.

**Как удаляет `gc` (0.9).** Любое удаление двухфазное. Байты сначала
переносятся в **карантин** хранилища (`MaintenanceStoreInterface::quarantine()`),
решение фиксируется, и только потом они стираются — или возвращаются с
семантикой put-if-absent, если решение оказалось неверным. Каждый прогон
начинается с того, что доделывает оставленное там прошлыми. Без карантина
(`quarantinePath` у `FileSystemStore`) `gc` не может удалять из хранилища, и
`filestorage:check` об этом предупреждает.

| Правило | Зачем |
|---|---|
| Общий блоб стирается только после успешного `completeDeletion()`; если он отказал, байты возвращаются, а повторная публикация писателя сохраняется | Сборщик, вставший дольше срока аренды, удалял байты, которые писатель за это время опубликовал заново |
| Orphan — кандидат, только если он старше `--min-age` (по умолчанию `PT1H`), *считая от момента, когда прочитаны строки его страницы*; объект без времени изменения кандидатом не бывает | Загрузка между публикацией байт и сохранением строки или закоммиченная, пока обход был в другом месте, теряла байты. Останавливать загрузки для `--orphans --apply` больше не нужно, пока путь «публикация → строка» укладывается в `--min-age` |
| `gc` отказывается работать, включая dry run, когда два хранилища делят один карантин: два локальных хранилища с одним `quarantinePath` или два любых хранилища, показывающих одну и ту же запись | Запись не говорит, из какого она хранилища. Каждое хранилище разбирало чужие записи по своим строкам и стирало ту, на которую снова ссылалась строка другого хранилища |
| Orphans и освобождённые файлы групп с ссылками приложения лежат в карантине `--retention` (по умолчанию `P7D`); удаления блобов, зафиксированные ledger, стираются сразу — если не привязан `ReferenceCheckerInterface`: тогда собранный блоб тоже лежит весь срок и возвращается, как только на него снова сослались | Ошибочное подметание обратимо неделю. Карантин должен лежать вне всего, что раздаёт веб-сервер: хранилище проверяет свой корень, `PublicFileSystemStore(webRoot:)` — корень документов |
| Запись, которую ledger ещё знает, возвращается на место, если только другой сборщик не держит на неё живую аренду | Восстановление сборщика, упавшего между двумя фазами |
| Любая другая запись на каждом прогоне, независимо от возраста, сверяется со строками (через раскладку) и `ReferenceCheckerInterface`; запись, на которую есть ссылка, возвращается сразу, с предупреждением | Освобождение, прерванное между карантином и удалением строки, оставляет живую строку над байтами в карантине — следующий прогон их вернёт (и, если на файл никто не ссылается, доведёт освобождение); ошибочно освобождённый файл возвращается, как только на него снова сослались |
| При привязанном `FileScopeProviderInterface`, который отвечает скоупом, запись карантина возвращается при совпадении строки, но никогда не стирается (предупреждение) | Строки — одного тенанта: промах ничего не доказывает. Стирайте из точки входа без привязанного провайдера или там, где он не отвечает скоупом (`globalMaintenanceAccess` в `-db`) |
| Запись, которую не удалось вернуть или стереть, пропускается и считается (JSON `quarantine.failed`), как и собранный blob, который не удалось стереть; неудачный возврат после отказанной фиксации или неудавшегося удаления строки — предупреждение, следующий прогон вернёт байты: на них всё ещё смотрит ledger или строка | Одна битая запись останавливала весь карантин на каждом прогоне, а один неудачный возврат обрывал прогон |
| Карантин, сорвавшийся на полпути, возвращает уже перенесённое | Строка, чей оригинал наполовину ушёл в карантин, потеряла бы его по истечении срока |
| Запись локального карантина, в которой есть каталоги, но нет файла, удаляется через час после последнего изменения | Её оставляет убитый прогон. Более свежая может принадлежать другому `gc`, который вот-вот перенесёт в неё файл |
| Инвентарь для orphans никогда не содержит скрытых записей и имён с обратной косой чертой (ни один путь хранилища её не содержит), а при `ownedPrefixes` — только эти поддеревья | Корень публичного хранилища часто общий с файлами самого приложения |
| Ключ, который раскладка отвергает, остаётся с предупреждением и никогда не удаляется вместе со своим каталогом | Плоский ключ под `DirectoryLayout` уносил с собой всю корзину |
| Карантин orphan убирает опустевший каталог его ключа (`DirectoryLayout`), но никогда — каталог корзины. Производная, уходящая после своего `original.*`, забирает каталог с собой, если оба уходят в одном прогоне; пережившая прогон (слишком новая или отрезанная `--limit`) оставляет его пустым | На каждый подметённый orphan оставался пустой `<group>/ab/cd/<key>/`. По одному имени производной не видно, что её каталог — каталог ключа, поэтому хранилище судит по тому, что видело уход оригинала |
| С `--orphans`, когда обход хранилища завершён, файлы `.part`, в которые не писали дольше `--min-age`, удаляются сразу (JSON `abandonedPartials`), в пределах `--limit` | Краш посреди записи оставлял их навсегда — их не видел ни один листинг, а публичный корень их раздавал. Хранилища включаются через `Store\AbandonedPartialsInterface`; оба локальных это делают. Это единственное удаление мимо карантина, и `.part` другой программы под корнем, который хранилище с ней делит, выглядит так же, как свой: объявите там `ownedPrefixes` |

**Стоимость.** Каждый прогон читает весь карантин: на страницу из 500 записей —
один запрос строк, один вызов проверяльщика и один запрос к ledger — один вызов,
если ledger реализует `Store\BlobLedgerBatchLookupInterface` (`Test\MemoryBlobLedger`
реализует), иначе по одному на объект. После `deduplicate --apply` и
`gc --orphans --apply` в карантине лежит по записи на объект весь срок хранения,
так что ledger без пакетного поиска — это столько же запросов на прогон. С
`--orphans` поиск `.part` обходит каждое завершённое хранилище второй раз.

Чтобы вручную отменить ошибочное подметание в пределах срока хранения, верните
объекты из `<quarantinePath>/<token>/<relative path>` в `<rootPath>/<relative path>`;
токен начинается с Unix-времени попадания в карантин.

| Опция | По умолчанию | Смысл |
|---|---|---|
| `--apply` | выкл. | Действительно удалять |
| `--orphans` | выкл. | Подметать ещё и объекты без строк |
| `--store=<name>` | все хранилища | Подметать только одно хранилище |
| `--after=<path>` | — | Продолжить подметание этого хранилища (нужны `--orphans --store`) |
| `--limit=N` | 1000 | Остановиться после N удалений (освобождения, блобы и orphans вместе) |
| `--max-scan=N` | без предела | Остановить подметание после N просмотренных объектов |
| `--min-age=<ISO 8601>` | `PT1H` | Минимальный возраст объекта-orphan или освобождаемой строки |
| `--retention=<ISO 8601>` | `P7D` | Сколько orphans и освобождённые файлы можно вернуть из карантина |

Значения по умолчанию берутся из параметров `gc`; конструктор отвергает нулевую
или отрицательную аренду, отсрочку и срок хранения.

После включения дедупликации порядок важен: `deduplicate --apply` перенаправляет
строки, а объекты, на которые они указывали, становятся orphans — их забирает
`gc --orphans --apply`. В тенантном режиме последний шаг переезжает: `deduplicate`
прогоняется по разу на арендатора в окружающей области, а подметание
отказывается работать при привязанном провайдере областей и запускается один раз
с непривязанным (см. ниже).

### Импорт существующего дерева каталогов

`filestorage:import` обходит каталог и прогоняет каждый файл через `add()` — та
же проверка политики, то же определение MIME, та же запись в хранилище и та же
строка метаданных, что и у живой загрузки. Он никогда не вставляет строку и не
пишет объект напрямую — поэтому приложение, включившее дедупликацию, получает
дедуплицированный импорт бесплатно: команда резолвит `StorageInterface`, а это
ровно тот ключ, который такое приложение переопределило.

```bash
./yii filestorage:import /srv/legacy/invoices                          # отчёт
./yii filestorage:import /srv/legacy/invoices --group=documents --apply
./yii filestorage:import /srv/legacy/avatars  --group=avatars   --apply
```

| Опция | По умолчанию | Смысл |
|---|---|---|
| `--apply` | выкл | Без неё ничего не импортируется и манифест не трогается |
| `--group` | `defaultGroup` | Одна группа на весь прогон. Разные группы — разные прогоны по разным подкаталогам |
| `--store` | хранилище по умолчанию | В какое физическое хранилище писать |
| `--limit` | 1000 | Файлов за прогон. Ограничивает работу, но не память — список строится и сортируется заранее, то есть пропорционален всему дереву |
| `--manifest` | `runtime/filestorage-import.jsonl` | Куда записываются завершённые импорты и откуда читаются, чтобы их пропустить |

**Безопасность повторного прогона держится на манифесте.** У `add()` нет
естественного ключа, поэтому без манифеста повторный прогон запишет вторую
строку **и** второй объект на каждый файл. Манифест — JSON Lines, по
`{"source":…,"path":…,"id":…}` на завершённый файл, со сбросом на диск по ходу
дела: прогон, убитый на середине, оставляет записанным то, что успел, а
следующий подхватывает только новое. Храните его, иначе поздний прогон
продублирует всё. Сопоставление идёт по `source` — абсолютному пути, — поэтому
**один манифест обслуживает несколько корней**: две команды выше делят манифест
по умолчанию и не пропускают файлы друг друга, даже когда в обоих деревьях есть
`notes.txt`.

Файл, отвергнутый политикой, показывается, пропускается и **не** записывается в
манифест — поэтому прогон после расширения политики повторит ровно его. При
любых сбоях команда завершается ненулевым кодом.

Символические ссылки не разыменовываются (ссылка в легаси-дереве может указывать
за пределы названного каталога), записи, начинающиеся с точки, пропускаются на
любой глубине, а исходный путь сохраняется в `metadata['importSource']` строки.

### Тенантный режим и подметание orphans

> Термины: **арендатор** — тенант, значение `FileScopeProviderInterface`.
> **Аренда** — исключительно `BlobLease`, эксклюзивный захват блоба сборщиком.
> Это разные механизмы, и слово «аренда» здесь всегда про второй.

`filestorage:check` сообщает, в каком режиме вы находитесь, и **падает**, когда
привязан `FileScopeProviderInterface`, а `ScopedFileResolverInterface` не
привязан никем: у подписанной загрузки тогда нет способа разрешить файл в
пределах области, а разрешение по одному id читает любой файл, чей id утёк.
Поставьте бэкенд репозитория с резолвером (`-db` его даёт) либо отвяжите
провайдер областей, если установка не multi-tenant. Обратное — резолвер без
провайдера областей — обычный одно-областной случай, и это нормально.

**`gc --orphans` отказывается работать, когда привязан
`FileScopeProviderInterface`**, и это осознанный отказ, а не ограничение,
которое надо обойти. Объект — orphan, когда на него не ссылается *ни одна*
строка нигде. Множество ссылок берётся из репозитория, который фильтрует по
текущему арендатору; перечисление объектов физическое и не фильтрует ни по
чему. Сравнение этих двух в тенантном режиме объявляет orphan'ами все объекты остальных
арендаторов, а `--apply` их удаляет. Арендатора, «от имени» которого это можно
запустить, не существует: строки одного арендатора не доказывают, что объект
никому не нужен.

Запускайте подметание из обслуживающей точки входа, где провайдер областей не
привязан и репозиторий видит все строки. С `-db` 0.4 привязанный провайдер,
отвечающий `null` (консольный процесс без тенанта), больше не значит «все
тенанты»: `DbRepository` бросает `MissingScopeException`, поэтому `gc`, `stat`,
`verify` и `backfill-hash` там падают, если точка входа не отвязывает провайдер
или не включает параметр `globalMaintenanceAccess` из `-db` — он действует только
на привязки `MaintenanceRepositoryInterface` и `BlobLedgerInterface` (см.
`UPGRADE.md` в `-db`). Скелет такой точки входа — отдельный
набор консольного конфига без привязки провайдера:

```php
// config/console-maintenance/di/filestorage.php — скелет без scope:
// те же сторы, тот же репозиторий, БЕЗ привязки FileScopeProviderInterface.
// Стор, умеющий перечислять И помещать объекты в карантин: gc --orphans --apply
// обходит его и переносит каждый orphan в карантин — read-only
// привязка подметать не сможет.
StoreInterface::class => /* продакшн-стор, с перечислением + удалением */,
RepositoryInterface::class => /* репозиторий -db */,
// FileScopeProviderInterface: сознательно НЕ привязан здесь.
```

```bash
APP_CONFIG_ROOT=config/console-maintenance ./yii filestorage:check   # должен напечатать "Single-scope"
APP_CONFIG_ROOT=config/console-maintenance ./yii filestorage:gc --orphans --apply
```

Сбор блобов это не затрагивает: реестр
ключуется физической идентичностью, а не арендатором, поэтому обычный
`gc --apply` работает в установке любого вида.

`filestorage:stat` читает через тот же ограниченный репозиторий и делится по той
же линии, но мягче. Количества и суммы байт — *логические*: они описывают
строки, а строки одного арендатора и есть верный ответ на вопрос «сколько у
этого арендатора», поэтому они по-прежнему печатаются, под заголовком
`Group (current scope)`. «Distinct objects» и экономия от разделения —
*физические*: они утверждают, сколько объектов существует и сколько строк
указывает на каждый, а обход с фильтром по арендатору не видит строк других
областей, указывающих на те же объекты. Он показал бы больше различных объектов,
чем есть, и меньше разделения, чем на самом деле, — поэтому при привязанном
провайдере областей **обе цифры не выводятся** вместо того, чтобы быть
прикинутыми. Физические цифры получаются запуском `stat` с непривязанным
провайдером.

## Примеры

Исполняемые скрипты — в [examples/](examples/README.md).

## Разработка

```bash
make build          # validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

PHP на хосте нет — всё гоняется в Docker-образе `composer:2`.

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
