<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Support;

use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use RuntimeException;

use function Rasuvaeff\Understudy\when;

/**
 * A stream whose `read()` throws from the given call on, as PSR-7 allows.
 *
 * @internal
 */
final class UnreadableStream
{
    public static function atRead(StreamInterface $body, int $number, bool $seekable = true): StreamInterface
    {
        $reads = 0;
        $stream = Understudy::for(StreamInterface::class);
        Understudy::forwarding($stream, $body);
        when(static fn() => $stream->isSeekable())->returns($seekable);
        when(static fn() => $stream->read(Arg::any()))->answers(static function (Invocation $call) use (&$reads, $body, $number): string {
            if (++$reads >= $number) {
                throw new RuntimeException('Unable to read from stream');
            }

            return $body->read(...$call->args);
        });

        return $stream;
    }
}
