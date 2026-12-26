<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Exception;

use RuntimeException;

/**
 * The metadata row was removed but its physical object was not.
 *
 * The remaining object is a reclaimable orphan: no row references it. A removal
 * that left the row in place is a {@see FileNotRemovedException}.
 *
 * @api
 */
final class RemoveException extends RuntimeException implements FilestorageException {}
