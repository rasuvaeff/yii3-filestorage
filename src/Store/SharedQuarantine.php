<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store;

use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\FileSystemStore;
use Rasuvaeff\Yii3Filestorage\Store\FileSystem\PublicFileSystemStore;

/**
 * Finds two stores that keep their quarantine in one place.
 *
 * An entry in a quarantine does not say which store it came from. Each store
 * sweeps every entry it lists, and decides by its own rows: the entry of
 * store `b` that a row of `b` references again is, to store `a`, an entry no
 * row references — and `a` purges it. So a shared quarantine is refused
 * wherever it would be acted on.
 *
 * Two signs, either is enough: two local stores resolving to one quarantine
 * directory, and two stores of any kind listing the same entry — a token is a
 * timestamp and sixteen random hex digits, so two quarantines never hold the
 * same one.
 *
 * @internal
 */
final class SharedQuarantine
{
    /**
     * @return non-empty-string|null What is shared and by whom, or null.
     */
    public static function problem(StoreRegistry $stores): ?string
    {
        $paths = [];
        $tokens = [];

        foreach ($stores->names() as $name) {
            $store = $stores->get($name);
            if (!$store instanceof MaintenanceStoreInterface) {
                continue;
            }

            $path = $store instanceof FileSystemStore || $store instanceof PublicFileSystemStore
                ? $store->quarantinePath()
                : null;
            if ($path !== null) {
                if (isset($paths[$path])) {
                    return self::describe($paths[$path], $name, "the quarantine directory \"{$path}\"");
                }

                $paths[$path] = $name;
            }

            $token = self::oldestToken($store);
            if ($token !== null) {
                if (isset($tokens[$token])) {
                    return self::describe($tokens[$token], $name, "a quarantine: both list the entry \"{$token}\"");
                }

                $tokens[$token] = $name;
            }
        }

        return null;
    }

    /**
     * @return non-empty-string|null
     */
    private static function oldestToken(MaintenanceStoreInterface $store): ?string
    {
        try {
            foreach ($store->quarantined(null, 1) as $entry) {
                return $entry->token;
            }
        } catch (StoreException) {
            // A quarantine that cannot be listed is reported where it is swept.
        }

        return null;
    }

    /**
     * @return non-empty-string
     */
    private static function describe(string $first, string $second, string $what): string
    {
        return "Stores \"{$first}\" and \"{$second}\" share {$what}. An entry does not say which store it came from, "
            . 'so each store would purge the other\'s entries by its own rows. Give every store a quarantine of its own.';
    }
}
