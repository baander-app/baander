<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\ValueObject;

use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ListeningSpeedTest extends TestCase
{
    #[TestWith([0.5, 50])]
    #[TestWith([1.0, 100])]
    #[TestWith([1.15, 115])]
    #[TestWith([2.950000047683716, 295])]
    #[TestWith([3.0, 300])]
    public function testAStepIsAWholeNumber(float $factor, int $hundredths): void
    {
        $speed = ListeningSpeed::ofFactor($factor);

        self::assertSame($hundredths, $speed->hundredths);
        self::assertSame((float) ($hundredths / 100), $speed->factor());
    }

    #[TestWith([0.45])]
    #[TestWith([3.05])]
    #[TestWith([1.02])]
    #[TestWith([1.001])]
    #[TestWith([0.0])]
    #[TestWith([-1.0])]
    #[TestWith([1e30])]
    #[TestWith([NAN])]
    #[TestWith([INF])]
    public function testOtherSpeedsAreRefused(float $factor): void
    {
        $this->expectException(InvalidArgumentException::class);

        ListeningSpeed::ofFactor($factor);
    }
}
