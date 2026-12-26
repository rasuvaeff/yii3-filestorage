<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Mime;

use Rasuvaeff\Yii3Filestorage\Mime\WellFormedMediaType;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(WellFormedMediaType::class)]
final class WellFormedMediaTypeTest
{
    #[DataProvider('typeProvider')]
    public function aTypeIsUsedWholeOrNotAtAll(?string $stored, ?string $expected): void
    {
        Assert::same(WellFormedMediaType::of($stored), $expected);
    }

    public static function typeProvider(): iterable
    {
        yield 'a plain type' => ['image/png', 'image/png'];
        yield 'a suffix' => ['image/svg+xml', 'image/svg+xml'];
        yield 'surrounding blanks' => [" \timage/png\t ", 'image/png'];
        yield 'a parameter' => ['text/plain; charset=utf-8', 'text/plain; charset=utf-8'];
        yield 'a quoted parameter' => ['text/plain;a="b \\" c"', 'text/plain;a="b \\" c"'];
        yield 'two parameters' => ['a/b;c=d ; e=f', 'a/b;c=d ; e=f'];
        yield 'null' => [null, null];
        yield 'empty' => ['', null];
        yield 'blank' => ['  ', null];
        yield 'no subtype' => ['image', null];
        yield 'an empty subtype' => ['image/', null];
        yield 'a line break inside' => ["text/ht\r\nml", null];
        yield 'a line break at the end' => ["text/html\n", null];
        yield 'a NUL' => ["text/html\0", null];
        yield 'a parameter without a value' => ['text/html; charset', null];
        yield 'not ASCII' => ['текст/html', null];
    }
}
