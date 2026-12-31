<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

/**
 * What one run of {@see CheckCommand} found, in the order it is printed.
 *
 * @internal
 */
final class CheckFindings
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<string> */
    public array $warnings = [];
}
