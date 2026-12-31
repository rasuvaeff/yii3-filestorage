<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Store\FileSystem;

use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\Exception\StoreException;
use Rasuvaeff\Yii3Filestorage\Exception\UploadSizeException;
use RuntimeException;

/**
 * The `.part` file every write of a local store goes through before it is
 * published under its real name.
 *
 * @internal
 */
final readonly class StagingFile
{
    /**
     * The staging name is derived from the target, not randomised. Two writers
     * racing for one target would otherwise each stage under their own name and
     * both rename successfully — the loser's bytes silently discarded while its
     * `StoreResult` claimed success. A fixed name makes `fopen(…, 'xb')` refuse
     * the second writer instead, which is the honest outcome.
     *
     * The cost, recorded so it is a trade rather than an oversight: a crashed
     * write leaves a `.part` that blocks any later write to *that same target*
     * until `filestorage:gc --orphans` removes it, once it is older than
     * `--min-age` ({@see ObjectInventory::sweepAbandonedPartials()}). The built-in generators
     * never reuse a target, so this only bites a consumer whose own
     * `PathGeneratorInterface` is deterministic — and there, failing loudly on
     * a leftover from a crash is the behaviour you want anyway.
     */
    public const string SUFFIX = '.part';
    public const int CHUNK = 262_144;

    /**
     * @param non-empty-string $name The store's name, for messages.
     */
    public function __construct(private string $name) {}

    /**
     * The staging suffix is this store's own: the inventory never lists such
     * a name and the sweep of abandoned staging files removes it by age
     * alone, so an object published under it would be deleted as a leftover.
     *
     * @throws StoreException
     */
    public function assertNotStagingName(string $relativePath): void
    {
        if (str_ends_with($relativePath, self::SUFFIX)) {
            throw new StoreException(
                "Path \"{$relativePath}\" ends in \"" . self::SUFFIX . "\", the suffix store \"{$this->name}\" "
                . 'keeps for its staging files: an object under it would be swept as an abandoned write',
            );
        }
    }

    /**
     * Copies with the byte cap enforced *during* the copy, removing the partial
     * output when it is crossed.
     *
     * @param non-empty-string $relativePath For the message only.
     *
     * @return int<0, max>
     *
     * @throws StoreException
     * @throws UploadSizeException
     */
    public function copy(StreamInterface $source, string $partial, int $maxBytes, string $relativePath): int
    {
        $handle = @fopen($partial, 'xb');
        if ($handle === false) {
            throw new StoreException("Could not open a staging file for \"{$relativePath}\"");
        }

        $written = 0;

        try {
            while (!$source->eof()) {
                try {
                    $chunk = $source->read(self::CHUNK);
                } catch (RuntimeException $e) {
                    throw new StoreException("Could not read \"{$relativePath}\"", 0, $e);
                }

                if ($chunk === '') {
                    if ($source->eof()) {
                        break;
                    }

                    throw new StoreException("Could not read \"{$relativePath}\" before EOF");
                }

                $written += \strlen($chunk);
                if ($maxBytes > 0 && $written > $maxBytes) {
                    throw new UploadSizeException(
                        "Upload exceeds the {$maxBytes} byte limit for this group",
                    );
                }

                $offset = 0;
                $length = \strlen($chunk);
                while ($offset < $length) {
                    $remaining = substr($chunk, $offset);
                    $accepted = @fwrite($handle, $remaining);
                    if ($accepted === false || $accepted <= 0 || $accepted > \strlen($remaining)) {
                        throw new StoreException("Could not write \"{$relativePath}\" to store \"{$this->name}\"");
                    }

                    $offset += $accepted;
                }
            }
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($partial);

            throw $e;
        }

        // The final flush happens here, so a full disk surfaces at fclose()
        // and nowhere earlier. Ignoring it would rename a truncated .part into
        // place and call it published.
        if (!fclose($handle)) {
            @unlink($partial);

            throw new StoreException(
                "Could not flush \"{$relativePath}\" to store \"{$this->name}\"; the partial file was removed",
            );
        }

        return $written;
    }
}
