<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Domain\Sound;

use App\Recommendation\Domain\Sound\SoundFeatures;
use App\Recommendation\Domain\Sound\SoundMeasure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SoundFeaturesTest extends TestCase
{
    private const int BANDS = 40;
    private const int PART = 512;

    /** Where the rhythm of the lowest bands starts, after the timbre and three higher ranges of pitch. */
    private const int LOW_RHYTHM = 60 + 3 * 16;

    public function testAnEvenPictureHasALevelAndNeitherTimbreNorRhythm(): void
    {
        $features = SoundFeatures::of(self::picture(static fn (): int => 100), self::BANDS, self::PART);

        self::assertCount(SoundFeatures::COUNT, $features);
        self::assertEqualsWithDelta(100 * sqrt(self::BANDS), $features[0], 0.001);
        self::assertEqualsWithDelta(array_fill(0, SoundFeatures::COUNT - 1, 0.0), array_slice($features, 1), 0.001);
    }

    public function testTheBalanceOfHighAndLowShowsInTheTimbre(): void
    {
        $bright = SoundFeatures::of(self::picture(static fn (int $band): int => 200 - 4 * $band), self::BANDS, self::PART);
        $dark = SoundFeatures::of(self::picture(static fn (int $band): int => 44 + 4 * $band), self::BANDS, self::PART);

        self::assertGreaterThan(100, $bright[1]);
        self::assertEqualsWithDelta(-$bright[1], $dark[1], 0.001);
    }

    public function testABeatInTheBassShowsInTheRangeOfItsTempoAndPitch(): void
    {
        // Sixty beats in half a minute, two per second.
        $features = SoundFeatures::of(self::picture(
            static fn (int $band, int $column): int => $band >= 30 && fmod($column * 60 / self::PART, 1) < 0.5 ? 200 : 50,
        ), self::BANDS, self::PART);
        $rhythm = array_slice($features, 60);
        arsort($rhythm);

        // The eleventh to twelfth range holds 48 to 64 cycles.
        self::assertSame(self::LOW_RHYTHM - 60 + 11, array_key_first($rhythm));
        self::assertEqualsWithDelta(array_fill(0, 48, 0.0), array_slice($features, 60, 48), 0.001);
    }

    public function testThePartsOfALongPictureAreAveraged(): void
    {
        $quiet = SoundFeatures::of(self::picture(static fn (): int => 50), self::BANDS, self::PART);
        $loud = SoundFeatures::of(self::picture(static fn (): int => 150), self::BANDS, self::PART);
        $both = SoundFeatures::of(self::picture(static fn (int $band, int $column): int => $column < self::PART ? 50 : 150, 2 * self::PART), self::BANDS, self::PART);

        self::assertEqualsWithDelta(($quiet[0] + $loud[0]) / 2, $both[0], 0.001);
        self::assertEqualsWithDelta(0.0, $both[20], 0.001);
    }

    public function testAShortSongIsDescribedAndAFewSecondsAreRefused(): void
    {
        self::assertCount(SoundFeatures::COUNT, SoundFeatures::of(self::picture(static fn (): int => 100, 128), self::BANDS, self::PART));

        $this->expectException(InvalidArgumentException::class);
        SoundFeatures::of(self::picture(static fn (): int => 100, 127), self::BANDS, self::PART);
    }

    public function testTheMeasureReducesTheFeaturesToFiniteNumbersAndCutsOffExtremes(): void
    {
        $ordinary = SoundFeatures::of(self::picture(static fn (int $band, int $column): int => 60 + 2 * $band + $column % 7), self::BANDS, self::PART);
        $sound = SoundMeasure::measure($ordinary);
        self::assertCount(SoundMeasure::COUNT, $sound);
        self::assertNotContains(false, array_map(is_finite(...), $sound));

        self::assertSame(SoundMeasure::measure(array_fill(0, SoundFeatures::COUNT, 1e6)), SoundMeasure::measure(array_fill(0, SoundFeatures::COUNT, 1e9)));

        $this->expectException(InvalidArgumentException::class);
        SoundMeasure::measure(array_slice($ordinary, 1));
    }

    /** @param callable(int, int): int $level the level of a band and a column; the first band is the highest */
    private static function picture(callable $level, int $columns = self::PART): string
    {
        $bytes = '';
        for ($band = 0; $band < self::BANDS; $band++) {
            for ($column = 0; $column < $columns; $column++) {
                $bytes .= chr($level($band, $column));
            }
        }

        return $bytes;
    }
}
