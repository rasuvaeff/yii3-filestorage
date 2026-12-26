<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store;

use DateTimeImmutable;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Policy\DeliveryOptions;

/**
 * A derivative-aware store that can also hand out URLs to a rendition.
 *
 * Separate from {@see StoreUrlProviderInterface} because the two answers differ:
 * a store may be able to presign originals and not renditions, or the other way
 * round when renditions live on a CDN-backed public prefix and originals do not.
 *
 * @api
 */
interface DerivativeUrlProviderInterface extends DerivativeAwareStoreInterface
{
    /**
     * @return non-empty-string|null
     *
     * @throws \Rasuvaeff\Yii3Filestorage\Exception\StoreException When the
     *         file's path does not fit the store's layout.
     */
    public function publicDerivativeUrl(File $file, DerivativeDescriptor $derivative): ?string;

    /**
     * @param DeliveryOptions $options What the URL has to carry, as for an original
     *        ({@see StoreUrlProviderInterface::temporaryUrl()}). A store that cannot bind them
     *        to the URL answers null, and the rendition goes through the proxy.
     *
     * @return non-empty-string|null
     *
     * @throws \Rasuvaeff\Yii3Filestorage\Exception\StoreException When the
     *         file's path does not fit the store's layout.
     */
    public function temporaryDerivativeUrl(
        File $file,
        DerivativeDescriptor $derivative,
        DateTimeImmutable $expiresAt,
        DeliveryOptions $options,
    ): ?string;
}
