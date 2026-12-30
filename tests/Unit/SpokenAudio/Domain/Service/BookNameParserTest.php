<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\BookNameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type Facts array{series?: string, place?: string, year?: int, narrator?: string, asin?: string}
 */
final class BookNameParserTest extends TestCase
{
    /** @param Facts $facts */
    #[DataProvider('audiobookshelfNames')]
    #[DataProvider('namesOfOtherTools')]
    #[DataProvider('volumeWords')]
    #[DataProvider('titlesWithNumbers')]
    public function testReadsTheTitleAndWhatStandsAroundIt(string $name, string $title, array $facts = []): void
    {
        $book = new BookNameParser()->parse($name);

        self::assertSame($title, $book->title);
        self::assertSame(
            [...['series' => null, 'place' => null, 'year' => null, 'narrator' => null, 'asin' => null], ...$facts],
            ['series' => $book->series, 'place' => $book->place, 'year' => $book->year, 'narrator' => $book->narrator, 'asin' => $book->asin],
        );
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: Facts}> */
    public static function audiobookshelfNames(): iterable
    {
        yield 'Audiobookshelf: title' => ['The Glass Harbour', 'The Glass Harbour'];
        yield 'Audiobookshelf: title and narrator' => ['The Glass Harbour {Dirch Passer}', 'The Glass Harbour', ['narrator' => 'Dirch Passer']];
        yield 'Audiobookshelf: year first' => ['2004 - The Glass Harbour', 'The Glass Harbour', ['year' => 2004]];
        yield 'Audiobookshelf: year in parentheses' => ['(2004) - The Glass Harbour', 'The Glass Harbour', ['year' => 2004]];
        yield 'Audiobookshelf: title and subtitle' => ['The Glass Harbour - A Coast in Winter', 'The Glass Harbour - A Coast in Winter'];
        yield 'Audiobookshelf: year, place, title' => ['2004 - Book 1 - The Glass Harbour', 'The Glass Harbour', ['place' => '1', 'year' => 2004]];
        yield 'Audiobookshelf: place with a period' => ['2004 - Volume 1. The Glass Harbour {Dirch Passer}', 'The Glass Harbour', ['place' => '1', 'year' => 2004, 'narrator' => 'Dirch Passer']];
        yield 'Audiobookshelf: place, year, title' => ['Vol 1 - 2004 - The Glass Harbour', 'The Glass Harbour', ['place' => '1', 'year' => 2004]];
        yield 'Audiobookshelf: place between two books' => ['Vol 2.5 - 2004 - The Glass Harbour {Dirch Passer}', 'The Glass Harbour', ['place' => '2.5', 'year' => 2004, 'narrator' => 'Dirch Passer']];
        yield 'Audiobookshelf: place at the end' => ['2004 - The Glass Harbour - Volume 1', 'The Glass Harbour', ['place' => '1', 'year' => 2004]];
        yield 'Audiobookshelf: place with a hyphen' => ['1 - The Glass Harbour', 'The Glass Harbour', ['place' => '1']];
        yield 'Audiobookshelf: place with a period alone' => ['1. The Glass Harbour', 'The Glass Harbour', ['place' => '1']];
        yield 'Audiobookshelf: ASIN' => ['1. The Glass Harbour [B0SAMPLE01]', 'The Glass Harbour', ['place' => '1', 'asin' => 'B0SAMPLE01']];
        yield 'Audiobookshelf: every part' => [
            'Vol. 1 - 2004 - The Glass Harbour - A Coast in Winter {Dirch Passer} [B0SAMPLE01]',
            'The Glass Harbour - A Coast in Winter',
            ['place' => '1', 'year' => 2004, 'narrator' => 'Dirch Passer', 'asin' => 'B0SAMPLE01'],
        ];
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: Facts}> */
    public static function namesOfOtherTools(): iterable
    {
        yield 'Libation: folder' => ['The Glass Harbour [B0SAMPLE01]', 'The Glass Harbour', ['asin' => 'B0SAMPLE01']];
        yield 'Libation: ASIN of digits' => ['The Glass Harbour [123456789X]', 'The Glass Harbour', ['asin' => '123456789X']];
        yield 'Libation: full title with a place' => ['The Glass Harbour꞉ Tides, Book 2 [B0SAMPLE01]', 'The Glass Harbour꞉ Tides', ['place' => '2', 'asin' => 'B0SAMPLE01']];
        yield 'm4b-tool: series part and title' => ['1 - The Glass Harbour', 'The Glass Harbour', ['place' => '1']];
        yield 'Plex guide: folder' => ['2004 - The Glass Harbour [Tides 2]', 'The Glass Harbour', ['series' => 'Tides', 'place' => '2', 'year' => 2004]];
        yield 'Plex guide: file' => ['The Glass Harbour (2004) [Tides 2.5]', 'The Glass Harbour', ['series' => 'Tides', 'place' => '2.5', 'year' => 2004]];
        yield 'Plex guide: series and a volume word' => ['The Glass Harbour [Tides, Book 2]', 'The Glass Harbour', ['series' => 'Tides', 'place' => '2']];
        yield 'volume in brackets without a series' => ['The Glass Harbour [Book 2]', 'The Glass Harbour', ['place' => '2']];
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: Facts}> */
    public static function volumeWords(): iterable
    {
        foreach (['Bind', 'Bog', 'Band', 'Bd.', 'Buch', 'Bok', 'VOLUME'] as $word) {
            yield $word => ["{$word} 03 - The Glass Harbour", 'The Glass Harbour', ['place' => '3']];
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: Facts}> */
    public static function titlesWithNumbers(): iterable
    {
        yield 'a title that is a year' => ['1984', '1984'];
        yield 'a title that is a number' => ['7', '7', ['place' => '7']];
        yield 'a volume without a title' => ['Vol 2', 'Vol 2', ['place' => '2']];
        yield 'a title that starts with a number' => ['12 Lanterns', '12 Lanterns'];
        yield 'a title that ends in a number' => ['The Paper Book 2', 'The Paper Book 2'];
        yield 'a disc in brackets is no series' => ['The Glass Harbour [Disc 1]', 'The Glass Harbour [Disc 1]'];
        yield 'a word of ten letters in brackets is no ASIN' => ['The Glass Harbour [UNABRIDGED]', 'The Glass Harbour [UNABRIDGED]'];
        yield 'underscores' => ['The_Glass_Harbour', 'The Glass Harbour'];
        yield 'decomposed letters' => ["Ha\u{030A}bets by", 'Håbets by'];
        yield 'bytes that are no UTF-8' => ["H\xE5bets by", 'H?bets by'];
        yield 'nothing but a narrator' => ['{Dirch Passer}', '{Dirch Passer}', ['narrator' => 'Dirch Passer']];
    }
}
