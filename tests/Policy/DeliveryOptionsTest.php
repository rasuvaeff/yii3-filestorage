<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Policy;

use DateTimeImmutable;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Mime\ActiveMediaTypes;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryOptions;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryPolicy;
use Rasuvaeff\Yii3Filestorage\Store\DerivativeDescriptor;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(DeliveryOptions::class)]
final class DeliveryOptionsTest
{
    public function carriesTheFilesNameAndTypeAndTheGroupsDisposition(): void
    {
        $options = DeliveryOptions::fromFile(
            $this->file(originalName: 'report.pdf', mimeType: 'application/pdf'),
            new DeliveryPolicy(forceDownload: true),
        );

        Assert::same($options->downloadName, 'report.pdf');
        Assert::same($options->responseMediaType, 'application/pdf');
        Assert::true($options->forceDownload);
    }

    /**
     * An unknown type is delivered as an opaque download rather than as
     * whatever a browser decides to sniff it into.
     */
    public function anUnknownTypeBecomesAnOpaqueStream(): void
    {
        $options = DeliveryOptions::fromFile($this->file(mimeType: null), new DeliveryPolicy());

        Assert::same($options->responseMediaType, 'application/octet-stream');
    }

    public function forceDownloadFollowsThePolicy(): void
    {
        Assert::false(
            DeliveryOptions::fromFile($this->file(), new DeliveryPolicy(forceDownload: false))->forceDownload,
        );
    }

    /**
     * A filename reaches a response header, and a header cannot contain a line
     * break without becoming two headers.
     */
    #[DataProvider('injectionProvider')]
    public function lineBreaksAndNulsAreStrippedFromTheName(string $name, string $expected): void
    {
        $options = DeliveryOptions::fromFile($this->file(originalName: $name), new DeliveryPolicy());

        Assert::same($options->downloadName, $expected);
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-string}>
     */
    public static function injectionProvider(): iterable
    {
        yield 'CRLF header injection' => ["a.txt\r\nX-Evil: 1", 'a.txtX-Evil: 1'];
        yield 'bare LF' => ["a\nb.txt", 'ab.txt'];
        yield 'bare CR' => ["a\rb.txt", 'ab.txt'];
        yield 'NUL byte' => ["a\0b.txt", 'ab.txt'];
    }

    /**
     * A name made up entirely of stripped characters must still yield a usable
     * filename rather than an empty one.
     */
    public function aNameThatStripsToNothingFallsBack(): void
    {
        $options = DeliveryOptions::fromFile($this->file(originalName: "\r\n\0"), new DeliveryPolicy());

        Assert::same($options->downloadName, 'file');
    }

    /**
     * A rendition carries the group's disposition, its own authoritative media
     * type, and the original's name wearing the rendition's extension — a WebP
     * thumbnail of "photo.jpg" downloads as "photo.webp".
     */
    public function forVariantTakesTypeAndExtensionFromTheRendition(): void
    {
        $options = DeliveryOptions::forVariant(
            $this->file(originalName: 'photo.jpg', mimeType: 'image/jpeg'),
            new DeliveryPolicy(forceDownload: true),
            new DerivativeDescriptor(name: 'thumb-v2', extension: 'webp', mediaType: 'image/webp'),
        );

        Assert::true($options->forceDownload);
        Assert::same($options->responseMediaType, 'image/webp');
        Assert::same($options->downloadName, 'photo.webp');
    }

    /**
     * The original's extension is replaced, not appended to — and a name with
     * no extension, or one that strips to nothing, still yields a usable file
     * name.
     */
    #[DataProvider('variantNameProvider')]
    public function forVariantRenamesTheExtension(string $originalName, string $expected): void
    {
        $options = DeliveryOptions::forVariant(
            $this->file(originalName: $originalName),
            new DeliveryPolicy(),
            new DerivativeDescriptor(name: 'thumb-v1', extension: 'webp', mediaType: 'image/webp'),
        );

        Assert::same($options->downloadName, $expected);
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-string}>
     */
    public static function variantNameProvider(): iterable
    {
        yield 'extension is replaced' => ['photo.jpeg', 'photo.webp'];
        yield 'no extension' => ['photo', 'photo.webp'];
        yield 'strips to nothing' => ["\r\n\0", 'file.webp'];
    }

    /**
     * Review 1.0 A5 (summary): a presigned URL carries this disposition, and a
     * signed S3 link used to serve `image/svg+xml` and `text/html` inline from
     * the bucket — stored XSS wherever the bucket shares an origin. Active
     * content is an attachment whatever the group's policy says, exactly as the
     * `-web` proxy has always answered.
     */
    #[DataProvider('activeTypeProvider')]
    public function activeContentIsAnAttachmentWhateverThePolicySays(string $mediaType): void
    {
        $options = DeliveryOptions::fromFile($this->file(mimeType: $mediaType), new DeliveryPolicy(forceDownload: false));

        Assert::true($options->forceDownload);
        Assert::same($options->responseMediaType, $mediaType);
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function activeTypeProvider(): iterable
    {
        yield 'svg' => ['image/svg+xml'];
        yield 'html' => ['text/html'];
        yield 'javascript' => ['text/javascript'];
        yield 'pdf, the plugin tier' => ['application/pdf'];
    }

    public function anActiveRenditionIsAnAttachmentToo(): void
    {
        $options = DeliveryOptions::forVariant(
            $this->file(),
            new DeliveryPolicy(forceDownload: false),
            new DerivativeDescriptor('vector', 'svg', 'image/svg+xml'),
        );

        Assert::true($options->forceDownload);
    }

    /**
     * Review 1.0 pass 2, N4: the list was built inside, so neither an
     * application's extra types nor a PDF the operator lets out reached a
     * presigned URL. The configured list is passed in.
     */
    public function theConfiguredListDecidesWhatIsActive(): void
    {
        $inline = new DeliveryPolicy(forceDownload: false);
        $types = ActiveMediaTypes::fromConfig(['extra' => ['application/x-custom'], 'allowInline' => ['application/pdf']]);

        Assert::false(DeliveryOptions::fromFile($this->file(mimeType: 'application/pdf'), $inline, $types)->forceDownload);
        Assert::true(DeliveryOptions::fromFile($this->file(mimeType: 'application/x-custom'), $inline, $types)->forceDownload);
        Assert::true(DeliveryOptions::fromFile($this->file(mimeType: 'image/svg+xml'), $inline, $types)->forceDownload);
        Assert::true(DeliveryOptions::forVariant(
            $this->file(),
            $inline,
            new DerivativeDescriptor('custom', 'cst', 'application/x-custom'),
            $types,
        )->forceDownload);
        Assert::false(DeliveryOptions::forVariant(
            $this->file(),
            $inline,
            new DerivativeDescriptor('print', 'pdf', 'application/pdf'),
            $types,
        )->forceDownload);
    }

    public function inertContentKeepsThePolicysInlineChoice(): void
    {
        $options = DeliveryOptions::fromFile($this->file(mimeType: 'image/png'), new DeliveryPolicy(forceDownload: false));

        Assert::false($options->forceDownload);
    }

    private function file(string $originalName = 'thing.bin', ?string $mimeType = 'text/plain'): File
    {
        return File::create(
            id: 'f-1',
            storeName: 'upload',
            groupName: 'common',
            relativePath: 'common/a/b/key/original.bin',
            originalName: $originalName,
            size: 1,
            createdAt: new DateTimeImmutable('2026-08-06T12:00:00.000000+00:00'),
            mimeType: $mimeType,
        );
    }

    /**
     * A stored type is validated only as non-empty and ends up in a header.
     * Taking the line breaks out of one glues its tokens into a type no list
     * knows, so it is not repaired: the file is a download of unknown bytes.
     */
    #[DataProvider('malformedTypeProvider')]
    public function aStoredTypeThatIsNoMediaTypeIsAForcedDownload(string $stored): void
    {
        $options = DeliveryOptions::fromFile($this->file(mimeType: $stored), new DeliveryPolicy(forceDownload: false));

        Assert::same($options->responseMediaType, 'application/octet-stream');
        Assert::true($options->forceDownload);
    }

    public static function malformedTypeProvider(): iterable
    {
        yield 'a line break inside' => ["text/ht\r\nml"];
        yield 'a second header' => ["image/svg+xml\r\nX: y"];
        yield 'no subtype' => ['image'];
    }

    public function aStoredTypeIsTrimmedAndKeepsItsParameters(): void
    {
        $options = DeliveryOptions::fromFile(
            $this->file(mimeType: ' text/plain; charset=utf-8 '),
            new DeliveryPolicy(forceDownload: false),
        );

        Assert::same($options->responseMediaType, 'text/plain; charset=utf-8');
        Assert::false($options->forceDownload);
    }
}
