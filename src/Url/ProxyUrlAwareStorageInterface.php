<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Url;

use Rasuvaeff\Yii3Filestorage\StorageInterface;

/**
 * A facade that can be told which generator mints its proxy URLs.
 *
 * The shared generator reads the tenant from the current request. A URL minted
 * outside one — a queue job, a mail — needs a generator pinned to the tenant
 * the file belongs to. A decorator of the facade implements this by handing the
 * call on, so the capability survives however many of them are stacked.
 *
 * @api
 */
interface ProxyUrlAwareStorageInterface extends StorageInterface
{
    /**
     * The same facade with another generator; this one is unchanged. Null
     * leaves it with no proxy route.
     */
    public function withProxyUrls(?ProxyUrlGeneratorInterface $proxyUrls): self;
}
