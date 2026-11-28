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
