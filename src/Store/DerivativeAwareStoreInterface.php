<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store;

use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\Exception\SizeLimitExceededException;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\File;

/**
 * A store that can hold renditions beside an original.
 *
 * Defined now although nothing generates derivatives yet, because a derivative
 * has no `File` row and therefore no existing store method can address it.
 * Introducing this interface later would break every third-party store — a
 * major release for the whole package family — so it is part of the contract
 * from the start.
 *
 * @api
 */
interface DerivativeAwareStoreInterface extends StoreInterface
{
    /**
     * @throws StoreException When the file's path does not fit the store's
     *         layout — never an `InvalidArgumentException` from the layout.
     */
    public function hasDerivative(File $file, DerivativeDescriptor $derivative): bool;

    /**
     * @throws StoreException When the file's path does not fit the store's layout.
     */
    public function derivativeStream(File $file, DerivativeDescriptor $derivative): ?StreamInterface;

    /**
     * Publishes atomically and enforces `$maxBytes` before anything is
     * published, exactly like {@see StoreInterface::write()}: a reader never
     * sees a half-written derivative, and one over the cap never appears in
     * the store. Where the bytes are counted is the store's own business — a
     * local store counts while it copies into its staging file, a remote one
     * while it spools, before the upload.
     *
     * @param int $maxBytes Zero means no cap.
     *
     * @throws StoreException
     * @throws SizeLimitExceededException
     */
    public function writeDerivative(
        File $file,
        DerivativeDescriptor $derivative,
        StreamInterface $contents,
        int $maxBytes = 0,
    ): DerivativeObject;
}
