<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\EpisodeNameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type Facts array{date?: string, season?: int, number?: int}
 */
final class EpisodeNameParserTest extends TestCase
{
    /** @param Facts $facts */
    #[DataProvider('dates')]
    #[DataProvider('numbers')]
    #[DataProvider('unreadNames')]
    public function testReadsTitleDateAndNumber(string $name, string $title, array $facts = []): void
    {
        $episode = new EpisodeNameParser()->parse($name, 'Harbour Talk');

        self::assertSame($title, $episode->title);
        self::assertSame(
            [...['date' => null, 'season' => null, 'number' => null], ...$facts],
            ['date' => $episode->date?->format('Y-m-d'), 'season' => $episode->season, 'number' => $episode->number],
        );
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: Facts}> */
    public static function dates(): iterable
    {
        $date = ['date' => '2026-03-01'];

        yield 'ISO date and a title in hyphens' => ['2026-03-01-the-old-pier', 'the old pier', $date];
        yield 'ISO date and a title in dots' => ['2026-03-01.The.Old.Pier.328', 'The Old Pier 328', $date];
        yield 'podcast-dl: compact date' => ['20260301-The Old Pier', 'The Old Pier', $date];
        yield 'podcast-archiver: date and title' => ['2026-03-01 - The Old Pier', 'The Old Pier', $date];
        yield 'podcast-archiver: date, time and title' => ['2026-03-01 123456 UTC - The Old Pier', 'The Old Pier', $date];
        yield 'podcast-archiver: date and original name' => ['2026-03-01 ts001-old-pier', 'ts001-old-pier', $date];
        yield 'gPodder: date, show and title' => ['2026-03-01 - Harbour Talk - The Old Pier', 'The Old Pier', $date];
        yield 'Plex: show, date and title' => ['Harbour Talk - 2026-03-01 - The Old Pier', 'The Old Pier', $date];
        yield 'underscores' => ['2026_03_01_The_Old_Pier', 'The Old Pier', $date];
        yield 'dots, day first' => ['01.03.2026 - The Old Pier', 'The Old Pier', $date];
        yield 'date at the end' => ['The Old Pier 2026-03-01', 'The Old Pier', $date];
        yield 'date in parentheses at the end' => ['The Old Pier (2026-03-01)', 'The Old Pier', $date];
        yield 'date alone' => ['2026-03-01', '2026-03-01', $date];
        yield 'date and a title that starts with a number' => ['2026-03-01-12-lanterns', '12 lanterns', $date];
        yield 'date and number' => ['2026-03-01 - #12 - The Old Pier', 'The Old Pier', [...$date, 'number' => 12]];
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: Facts}> */
    public static function numbers(): iterable
    {
        yield 'Audiobookshelf: number sign and dash' => ['#219 – The Old Pier', 'The Old Pier', ['number' => 219]];
        yield 'Audiobookshelf: number sign and hyphen' => ['#69 - The Old Pier', 'The Old Pier', ['number' => 69]];
        yield 'Plex: show, season and episode' => ['Harbour Talk - s02e03 - The Old Pier', 'The Old Pier', ['season' => 2, 'number' => 3]];
        yield 'number and hyphen' => ['012 - The Old Pier', 'The Old Pier', ['number' => 12]];
        yield 'number in a name in hyphens' => ['012-the-old-pier', 'the old pier', ['number' => 12]];
        foreach (['Episode', 'Ep.', 'E', 'Folge', 'Afsnit', 'Avsnitt', 'Avsnitt #'] as $word) {
            yield "{$word} 12" => ["{$word} 12 - The Old Pier", 'The Old Pier', ['number' => 12]];
        }
        foreach (['Season 2 Episode 3', 'Season 2, Episode 3', 'Staffel 2 Folge 3', 'Sæson 2 afsnit 3', 'Säsong 2 avsnitt 3', 'Sesong 2 episode 3', 'S2 E3', 'S02E03'] as $words) {
            yield $words => ["{$words} - The Old Pier", 'The Old Pier', ['season' => 2, 'number' => 3]];
        }
        yield 'LibriVox: show and number' => ['harbour_talk_123', 'harbour talk 123', ['number' => 123]];
        yield 'show, number and title' => ['Harbour Talk 12 - The Old Pier', 'The Old Pier', ['number' => 12]];
        yield 'number alone' => ['012', '012', ['number' => 12]];
        yield 'episode number alone' => ['Episode 12', 'Episode 12', ['number' => 12]];
        yield 'episode number after the show' => ['Harbour Talk - Episode 12', 'Episode 12', ['number' => 12]];
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: Facts}> */
    public static function unreadNames(): iterable
    {
        yield 'gPodder: title alone' => ['The Old Pier', 'The Old Pier'];
        yield 'Podgrab: title in hyphens' => ['the-old-pier', 'the old pier'];
        yield 'a title that starts with a number' => ['12 Lanterns', '12 Lanterns'];
        yield 'a title that starts with a year' => ['2026 - Looking Ahead', '2026 - Looking Ahead'];
        yield 'a title with a pair of numbers' => ['24-7 Harbour', '24-7 Harbour'];
        yield 'a day that does not exist' => ['2026-02-31 - The Old Pier', '2026-02-31 - The Old Pier'];
        yield 'the show and a title that starts with a number' => ['Harbour Talk 12 Lanterns', 'Harbour Talk 12 Lanterns'];
        yield 'the show without an episode' => ['Harbour Talk', 'Harbour Talk'];
        yield 'bytes that are no UTF-8' => ["Fj\xF8rd", 'Fj?rd'];
    }
}
