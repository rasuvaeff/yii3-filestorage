<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Exception;

use RuntimeException;

/**
 * Metadata could not be persisted after the object had been written.
 *
 * The row, should it have been saved after all, and then the store object have
 * been removed on a best-effort basis. When the repository does not answer, the
 * object stays: a reclaimable orphan rather than a row pointing at missing bytes.
 *
 * @api
 */
final class AddException extends RuntimeException implements FilestorageException {}
