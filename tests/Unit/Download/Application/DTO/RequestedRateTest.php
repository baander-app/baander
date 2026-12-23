<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\DTO;

use App\Download\Application\DTO\RequestedRate;
use App\Download\Domain\Model\RateMode;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestedRateTest extends TestCase
{
    /** @return iterable<string, array{RateMode, int}> each mode's highest rate */
    public static function highest(): iterable
    {
        yield 'the best quality level' => [RateMode::Quality, 5];
        yield 'one gigabit a second' => [RateMode::Bitrate, 1_000_000_000];
        yield 'one tebibyte' => [RateMode::Size, 1024 ** 4];
    }

    #[DataProvider('highest')]
    public function testEachModeTakesARateUpToItsHighest(RateMode $mode, int $highest): void
    {
        self::assertSame($mode, RequestedRate::mode($mode->value, $highest));

        $this->expectException(InvalidArgumentException::class);
        RequestedRate::mode($mode->value, $highest + 1);
    }

    public function testAnUnknownModeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RequestedRate::mode('lossless', 1);
    }
}
