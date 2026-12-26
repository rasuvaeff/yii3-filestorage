<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Command;

use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * One meaning for a bounding option in every command: a positive whole
 * number. Zero and anything else are refused rather than clamped — `0` used to
 * mean "no limit" in one command and "one row" in the others, and a mistyped
 * number silently became one row under `--apply`.
 *
 * @internal
 */
final class Numbers
{
    /**
     * @return int<1, max>|null Null when the option was left out and has no default.
     *
     * @throws InvalidOptionException
     */
    public static function positive(InputInterface $input, string $name): ?int
    {
        $options = $input->getOptions();
        $value = $options[$name] ?? null;
        if ($value === null) {
            return null;
        }

        $number = \is_scalar($value) && preg_match('/^[0-9]{1,18}\z/', (string) $value) === 1 ? (int) $value : 0;
        if ($number < 1) {
            throw new InvalidOptionException(sprintf(
                '--%s must be a positive whole number, got "%s"',
                $name,
                \is_scalar($value) ? (string) $value : get_debug_type($value),
            ));
        }

        return $number;
    }
}
