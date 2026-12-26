<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Support;

/**
 * Builds ICO files for the dimension tests: a directory whose entries may say
 * one size while the image they point at says another.
 *
 * @internal
 */
final class Ico
{
    /**
     * @param list<array{int, int, string}> $images Width and height written into the directory entry, then
     *                                              the bytes of the image the entry points at.
     */
    public static function of(array $images, int $type = 1): string
    {
        $directory = '';
        $data = '';
        $offset = 6 + 16 * \count($images);

        foreach ($images as [$width, $height, $image]) {
            $directory .= pack('CCCCvvVV', $width, $height, 0, 0, 1, 32, \strlen($image), $offset + \strlen($data));
            $data .= $image;
        }

        return pack('vvv', 0, $type, \count($images)) . $directory . $data;
    }

    public static function png(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . "\x08\x06\x00\x00\x00";
    }

    /**
     * A bitmap as an icon holds it: the height counts the image and its mask.
     */
    public static function bitmap(int $width, int $height, int $headerSize = 40): string
    {
        return pack('VVV', $headerSize, $width, 2 * $height) . str_repeat("\x00", $headerSize - 12);
    }
}
