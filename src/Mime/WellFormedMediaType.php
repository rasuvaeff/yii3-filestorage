<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Mime;

/**
 * RFC 9110 §8.3.1 `media-type` — `type "/" subtype *( OWS ";" OWS parameter )`,
 * parameter values a token or a quoted-string, ASCII only.
 *
 * `File` validates a stored media type only as non-empty, and a response or an
 * object's metadata echoes it back as a header. A type is used whole or not at
 * all: stripping the line breaks out of `image/svg+xml\r\nX: y` glued the
 * tokens into `image/svg+xmlX: y`, in no active list and parsed by no browser.
 *
 * @api
 */
final readonly class WellFormedMediaType
{
    private const string TOKEN = "[!#$%&'*+.^_`|~0-9A-Za-z-]+";
    private const string QUOTED = '"(?:[\t \x21\x23-\x5B\x5D-\x7E]|\\\\[\t \x21-\x7E])*"';

    private function __construct() {}

    /**
     * The type with surrounding spaces and tabs trimmed, or null when it is
     * not a media type.
     *
     * @return non-empty-string|null
     */
    public static function of(?string $mediaType): ?string
    {
        if ($mediaType === null) {
            return null;
        }

        $mediaType = trim($mediaType, " \t");
        $pattern = '{^' . self::TOKEN . '/' . self::TOKEN
            . '(?:[ \t]*;[ \t]*' . self::TOKEN . '=(?:' . self::TOKEN . '|' . self::QUOTED . '))*$}D';

        return $mediaType !== '' && preg_match($pattern, $mediaType) === 1 ? $mediaType : null;
    }
}
