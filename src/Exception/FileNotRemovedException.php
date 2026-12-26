<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Exception;

use RuntimeException;

/**
 * Removing a file was refused or failed before anything was removed: the row
 * and its object are both still there.
 *
 * {@see RemoveException} is the other outcome, where the row is gone and the
 * object is left.
 *
 * @api
 */
final class FileNotRemovedException extends RuntimeException implements FilestorageException {}
