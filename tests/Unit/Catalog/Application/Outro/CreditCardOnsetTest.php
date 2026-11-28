<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Outro;

use App\Catalog\Application\Outro\CreditCardOnset;
use App\Catalog\Application\Outro\OutroFrame;
use PHPUnit\Framework\TestCase;

final class CreditCardOnsetTest extends TestCase
{
    public function testRequiresAVisibleTransitionAndSustainedCenteredText(): void
    {
        $frames = [self::frame(0, []), self::frame(500, []), self::frame(1000, [60, 90]),
            self::frame(1500, [60, 90]), self::frame(2000, [60, 90]), self::frame(2500, [60, 90])];
        self::assertSame(1000, new CreditCardOnset()->find($frames, false));
        self::assertSame(500, new CreditCardOnset()->find([self::frame(0, []), self::frame(500, [40, 79, 120, 145]), self::frame(2000, [40, 79, 120, 145])], false));
        $remaining = array_slice($frames, 2);
        self::assertNull(new CreditCardOnset()->find($remaining, false));
    }

    public function testSubtitlesBlankScreensAndBriefFlashesAreNotCredits(): void
    {
        $clear = self::frame(0, []);
        self::assertNull(new CreditCardOnset()->find([$clear, self::frame(500, [155, 165]), self::frame(2000, [155, 165])], false));
        self::assertNull(new CreditCardOnset()->find([$clear, self::frame(500, []), self::frame(2000, [])], false));
        self::assertNull(new CreditCardOnset()->find([$clear, self::frame(500, [60, 90]), self::frame(1000, [])], false));
        self::assertNull(new CreditCardOnset()->find([$clear, self::frame(500, [85]), self::frame(2000, [85])], false));
        self::assertSame(500, new CreditCardOnset()->find([$clear, self::frame(500, [85]), self::frame(2000, [85])], true, self::frame(1000, [85])));
    }

    public function testCompactTwoLineLogoCannotPrecedeTheActualCreditCard(): void
    {
        $frames = [self::frame(0, [])];
        foreach ([500, 1000, 1500, 2000, 2500] as $time) {
            $frames[] = self::textFrame($time, [[80, 32], [114, 60]]);
        }
        $frames[] = self::frame(3000, []);
        foreach ([3500, 4000, 4500, 5000] as $time) {
            $frames[] = self::textFrame($time, [[48, 96], [60, 192], [72, 112], [84, 176], [96, 184], [108, 80]]);
        }

        self::assertSame(3500, new CreditCardOnset()->find($frames, false));
        $logoOnly = array_slice($frames, 0, 7);
        self::assertNull(new CreditCardOnset()->find($logoOnly, false));
    }

    public function testThreeCompactCreditLinesRemainEligible(): void
    {
        $frames = [self::frame(0, [])];
        foreach ([500, 1000, 1500, 2000] as $time) {
            $frames[] = self::textFrame($time, [[60, 56], [78, 72], [96, 64]]);
        }

        self::assertSame(500, new CreditCardOnset()->find($frames, false));
    }

    /** @param list<array{int,int}> $lines */
    private static function textFrame(int $position, array $lines): OutroFrame
    {
        $pixels = str_repeat("\0", 57_600);
        foreach ($lines as [$top, $width]) {
            $left = 160 - intdiv($width, 2);
            for ($y = $top; $y < $top + 6; ++$y) {
                for ($x = $left; $x < $left + $width; ++$x) {
                    if (($x - $left) % 6 < 4) {
                        $pixels[$y * 320 + $x] = "\xff";
                    }
                }
            }
        }

        return new OutroFrame($position, $pixels, 320, 180);
    }

    /** @param list<int> $rows */
    public static function frame(int $position, array $rows): OutroFrame
    {
        $pixels = str_repeat("\0", 57_600);
        foreach ($rows as $row) {
            for ($y = $row; $y < min($row + 8, 180); ++$y) {
                for ($x = 95; $x < 225; ++$x) {
                    if ($x % 10 < 6) {
                        $pixels[$y * 320 + $x] = "\xff";
                    }
                }
            }
        }

        return new OutroFrame($position, $pixels, 320, 180);
    }
}
