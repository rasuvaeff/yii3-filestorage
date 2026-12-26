<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store;

use DateTimeImmutable;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\Exception\SizeLimitExceededException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadSizeException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadTooLargeException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Path\PathGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectLayoutInterface;
use Rasuvaeff\Yii3Filestorage\Upload;

/**
 * Where the bytes actually live.
 *
 * Everything optional a backend might support — permanent URLs, presigned
 * URLs, range reads, content-addressed writes, inventory, derivatives — is a
 * separate capability interface. A store implements the ones it can honour,
 * and callers ask with `instanceof` instead of calling a method that returns
 * null or throws "not supported".
 *
 * There is deliberately no `content()` here. Reading a whole object is the
 * facade's capped concern; putting it on the store would hand every adapter a
 * way to exhaust memory.
 *
 * @api
 */
interface StoreInterface
{
    /**
     * @return non-empty-string
     */
    public function name(): string;

    /**
     * Streams an upload to a newly generated, unique path.
     *
     * Nothing over `$maxBytes` is ever left published: an implementation
     * refuses such a body and removes whatever it wrote of it. Where the bytes
     * are counted is the store's own business — a local store counts while it
     * copies into its staging file, so that an unknown-length body is stopped
     * before it is written in full; a remote one may count while it spools, or
     * check after the upload and delete. A reader never observes a
     * half-written file where the backend can publish atomically; a store that
     * must guarantee it is a {@see ContentAddressableStoreInterface}. A
     * generated-path collision is an error: the base store never infers
     * sharing from an object already being there. A body over the cap is an
     * {@see UploadSizeException}, the same class the policy throws for a known
     * size, and nothing else: {@see UploadTooLargeException}
     * belongs to the ingress (the spool cap), never to a store.
     *
     * @param non-empty-string $groupName
     * @param non-empty-string|null $mediaType Detected type, for the extension.
     * @param int $maxBytes Zero means no policy cap; the ingress spool cap still applies.
     *
     * @throws StoreException
     * @throws SizeLimitExceededException
     */
    public function write(
        Upload $upload,
        string $groupName,
        PathGeneratorInterface $pathGenerator,
        ?string $mediaType = null,
        int $maxBytes = 0,
    ): StoreResult;

    /**
     * Where this store puts derivatives and what {@see delete()} removes.
     * Fixed for the lifetime of the store's data.
     */
    public function layout(): ObjectLayoutInterface;

    /**
     * Deletes everything {@see ObjectLayoutInterface::deletion()} names for
     * the file — the object and every derivative stored with it. Under the
     * default {@see \Rasuvaeff\Yii3Filestorage\Store\Layout\DirectoryLayout}
     * that is the file's key directory.
     *
     * Deleting only the object would leak every preview generated for it,
     * indistinguishably from a live file, forever.
     *
     * @throws StoreException
     */
    public function delete(File $file): void;

    /**
     * False means the object is not there. A store that cannot tell — the
     * backend is unreachable — throws; answering false during an outage
     * would make every file look deleted.
     *
     * @throws StoreException
     */
    public function exists(File $file): bool;

    /**
     * @return int<0, max>|null Null when the object is missing, and only then.
     *
     * @throws StoreException When the store could not find out.
     */
    public function size(File $file): ?int;

    /**
     * @return DateTimeImmutable|null Null when the object is missing or the
     *         backend keeps no modification time for it.
     *
     * @throws StoreException When the store could not find out.
     */
    public function lastModified(File $file): ?DateTimeImmutable;

    /**
     * @return StreamInterface|null Null when the object is missing, and only then.
     *
     * @throws StoreException When the object could not be opened.
     */
    public function stream(File $file): ?StreamInterface;
}
