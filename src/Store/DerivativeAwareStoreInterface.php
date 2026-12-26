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
 * A derivative has no `File` row, so no method of the base store can address
 * it: a store that keeps renditions says so through this interface, and
 * `rasuvaeff/yii3-filestorage-images` writes them through it.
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
     * The same rule as {@see StoreInterface::write()}: nothing over
     * `$maxBytes` is ever left published, where the bytes are counted is the
     * store's own business, and a reader does not observe a half-written
     * derivative where the backend can publish atomically.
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
