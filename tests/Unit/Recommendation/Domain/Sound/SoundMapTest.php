<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Domain\Sound;

use App\Recommendation\Domain\Sound\SoundMap;
use App\Recommendation\Domain\Sound\SoundMeasure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SoundMapTest extends TestCase
{
    public function testTheNearestComeFirstAndSongsBeyondTheLimitAreLeftOut(): void
    {
        $map = self::map(['a' => 0.0, 'far' => SoundMap::LIMIT, 'near' => 0.25 * SoundMap::LIMIT, 'nearer' => -0.1 * SoundMap::LIMIT, 'same' => 0.0]);

        $near = $map->near('a', 15, 3);

        self::assertSame(['same', 'nearer', 'near'], array_keys($near));
        self::assertEqualsWithDelta([1.0, 0.9, 0.75], array_values($near), 0.0001);
    }

    public function testEveryNumberCountsTowardTheDistance(): void
    {
        $map = new SoundMap();
        $map->add('a', 'album', array_fill(0, SoundMeasure::COUNT, 0.0));
        $map->add('near', 'album', array_fill(0, SoundMeasure::COUNT, 0.5 * SoundMap::LIMIT / sqrt(SoundMeasure::COUNT)));
        $map->add('far', 'album', array_fill(0, SoundMeasure::COUNT, 1.01 * SoundMap::LIMIT / sqrt(SoundMeasure::COUNT)));

        self::assertEqualsWithDelta(['near' => 0.5], $map->near('a', 15, 3), 0.0001);
    }

    public function testAnAlbumTakesFewPlaces(): void
    {
        $map = self::map(['a' => 0.0, 'b' => 0.1, 'c' => 0.2, 'd' => 0.3, 'e' => 0.4], 'one');
        foreach (['f' => 0.5, 'g' => 0.6] as $song => $position) {
            $map->add($song, 'two', self::at($position));
        }

        self::assertSame(['b', 'c', 'f', 'g'], array_keys($map->near('a', 15, 2)));
        self::assertSame(['b', 'c', 'f'], array_keys($map->near('a', 3, 2)));
    }

    public function testTheNearestAreFoundAmongManySongsThatSoundAlike(): void
    {
        $map = new SoundMap();
        $map->add('asked', 'asked', self::at(0.0));
        // The nearest come last, after far more songs within the limit than a search keeps.
        for ($index = 1500; $index > 0; $index--) {
            $map->add('song ' . $index, 'album ' . $index, self::at($index / 1500));
        }

        self::assertSame(['song 1', 'song 2', 'song 3', 'song 4'], array_keys($map->near('asked', 4, 3)));
    }

    public function testASongThatWasNotMeasuredHasNoNeighbours(): void
    {
        self::assertSame([], self::map(['a' => 0.0, 'b' => 0.1])->near('unmeasured', 15, 3));
    }

    public function testASoundOfAnotherLengthIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SoundMap()->add('a', 'album', [0.0, 1.0]);
    }

    /** @param array<string, float> $positions along the first direction */
    private static function map(array $positions, ?string $album = null): SoundMap
    {
        $map = new SoundMap();
        foreach ($positions as $song => $position) {
            $map->add($song, $album ?? 'album of ' . $song, self::at($position));
        }

        return $map;
    }

    /** @return list<float> */
    private static function at(float $position): array
    {
        return [$position, ...array_fill(0, SoundMeasure::COUNT - 1, 0.0)];
    }
}
