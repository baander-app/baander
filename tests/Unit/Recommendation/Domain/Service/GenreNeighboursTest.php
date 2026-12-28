<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Domain\Service;

use App\Recommendation\Domain\Service\GenreNeighbours;
use PHPUnit\Framework\TestCase;

final class GenreNeighboursTest extends TestCase
{
    public function testSongsWithTheSameGenresAreSuggestedEquallyOftenAndSuggestEachOther(): void
    {
        $songs = array_map(static fn (int $number): string => 'song ' . $number, range(1, 200));
        $neighbours = self::neighbours(array_fill_keys($songs, ['Rock']), 14);

        $suggested = array_fill_keys($songs, 0);
        foreach ($songs as $song) {
            $of = $neighbours->of($song);
            self::assertCount(14, $of);
            self::assertArrayNotHasKey($song, $of);
            foreach ($of as $neighbour => $overlap) {
                self::assertSame(1.0, $overlap);
                self::assertArrayHasKey($song, $neighbours->of($neighbour));
                $suggested[$neighbour]++;
            }
        }

        self::assertSame(array_fill_keys($songs, 14), $suggested);
    }

    public function testALargerOverlapComesFirstAndASmallOneNotAtAll(): void
    {
        $songs = [
            'asked' => ['Rock', 'Metal'],
            'half' => ['Metal'],
            'third' => ['Rock', 'Pop'],
            'fifth' => ['Metal', 'Jazz', 'Funk', 'Soul'],
            'same' => ['Metal', 'Rock', 'Metal'],
            'other' => ['Jazz'],
        ];
        $neighbours = self::neighbours($songs);

        self::assertEqualsWithDelta(['same' => 1.0, 'half' => 0.5, 'third' => 1 / 3], $neighbours->of('asked'), 0.0001);
        self::assertSame(['same', 'half', 'third'], array_keys($neighbours->of('asked')));
        self::assertSame(['same'], array_keys(self::neighbours($songs, 1)->of('asked')));
        unset($songs['same']);
        self::assertSame(['half'], array_keys(self::neighbours($songs, 1)->of('asked')));
    }

    public function testASmallGroupIsTakenWholeAndOnce(): void
    {
        $neighbours = self::neighbours(['a' => ['Folk'], 'b' => ['Folk'], 'c' => ['Folk'], 'd' => ['Folk']]);

        self::assertEqualsCanonicalizing(['a', 'c', 'd'], array_keys($neighbours->of('b')));
    }

    public function testAGenreNamedLikeANumberIsAGenre(): void
    {
        $neighbours = self::neighbours(['a' => ['80'], 'b' => ['80'], 'c' => ['90']]);

        self::assertSame(['b' => 1.0], $neighbours->of('a'));
    }

    /** MusicBrainz names several tags for each recording, so hardly two songs may have the same. */
    public function testALibraryWhereEverySongHasTagsOfItsOwnTakesLittleMemory(): void
    {
        $before = memory_get_usage();
        $neighbours = new GenreNeighbours(15);
        for ($song = 0; $song < 5_000; $song++) {
            // Three of ten common tags, and two rare ones.
            $neighbours->add('song ' . $song, ['tag ' . $song % 10, 'tag ' . ($song + 1) % 10, 'tag ' . ($song + 3) % 10, 'rare ' . $song % 71, 'rare ' . $song % 67]);
        }
        for ($song = 0; $song < 5_000; $song += 25) {
            self::assertCount(15, $neighbours->of('song ' . $song));
        }

        self::assertLessThan(8_000_000, memory_get_usage() - $before);
    }

    public function testASongWithoutGenresHasNoNeighbours(): void
    {
        $neighbours = self::neighbours(['a' => [], 'b' => ['Rock']]);

        self::assertSame([], $neighbours->of('a'));
        self::assertSame([], $neighbours->of('unknown'));
    }

    /** @param array<string, list<string>> $songs */
    private static function neighbours(array $songs, int $count = 15): GenreNeighbours
    {
        $neighbours = new GenreNeighbours($count);
        foreach ($songs as $song => $genres) {
            $neighbours->add($song, $genres);
        }

        return $neighbours;
    }
}
