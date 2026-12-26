<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Exception;

use RuntimeException;

/**
 * The upload could not be read: PHP reported it as failed, its body stopped
 * before the end, or what the client sent does not decode. The client's side,
 * not the store's: nothing was written.
 *
 * @api
 */
final class UploadFailedException extends RuntimeException implements FilestorageException {}
