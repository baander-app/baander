<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\PageWord;
use App\Reading\Domain\ValueObject\PageWords;
use App\Shared\Domain\ValueObject\SearchedWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageWordsTest extends TestCase
{
    /** @param list<list<string>> $blocks the lines of each */
    #[DataProvider('divisions')]
    public function testTheEndOfALineDividesWordsNumbersAndNamesAndLeavesTheRestAlone(array $blocks, string $read): void
    {
        self::assertSame($read, self::read($blocks)->words |> self::text(...));
    }

    /** @return iterable<string, array{list<list<string>>, string}> */
    public static function divisions(): iterable
    {
        yield 'a word' => [[['om klima-', 'forandringer nu']], 'om klimaforandringer nu'];
        yield 'a word in capitals' => [[['DANMARKS-', 'MESTER']], 'DANMARKSMESTER'];
        yield 'a word that goes on in the next column' => [[['klima-'], ['forandringer']], 'klimaforandringer'];
        yield 'a soft hyphen' => [[["sam\u{AD}", 'men']], 'sammen'];
        yield 'years' => [[['2025-', '2026']], '2025-2026'];
        yield 'a double name' => [[['Hans-', 'Jørgen']], 'Hans-Jørgen'];
        yield 'a part that is left out' => [[['nord-', 'og sydsjællandske']], 'nord- og sydsjællandske'];
        yield 'a hyphen within a line' => [[['e-mail syd- vestlig']], 'e-mail syd- vestlig'];
        yield 'years of two paragraphs' => [[['2025-'], ['2026']], '2025- 2026'];
        yield 'a dash' => [[['nej -', 'ja']], 'nej - ja'];
        yield 'the end of the page' => [[['klima-']], 'klima-'];
    }

    /** @param list<string> $found the words of each find, in their order */
    #[DataProvider('finds')]
    public function testFindsAreCountedAndTheirWordsMarked(string $query, array $found): void
    {
        $page = self::read([
            ['Ghita Nørby om grøn', 'energi og klima-', 'forandringer.'],
            ['Grøn, energi. Energien er', 'grøn, siger André.'],
        ], $query);

        $finds = [];
        foreach ($page->words as $word) {
            if ($word->match !== null) {
                $finds[$word->match][] = $word->text;
            }
        }
        self::assertSame($found, array_map(static fn (array $words): string => implode(' ', $words), $finds) |> array_values(...));
        self::assertSame(count($found), $page->matches);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function finds(): iterable
    {
        yield 'nothing asked' => ['', []];
        yield 'a word and what begins with it' => ['energi', ['energi', 'energi.', 'Energien']];
        yield 'another spelling' => ['noerby', ['Nørby']];
        yield 'without the accent' => ['andre', ['André.']];
        yield 'a divided word' => ['klimaforandringer', ['klima forandringer.']];
        yield 'a phrase over the end of a line, and nowhere else' => ['"grøn energi"', ['grøn energi']];
        yield 'a phrase with its comma' => ['„grøn, energi“', ['Grøn, energi.']];
        yield 'a whole word' => ['"energi"', ['energi', 'energi.']];
        yield 'a phrase around one of the words' => ['"om grøn energi" energi', ['om grøn energi', 'energi.', 'Energien']];
        yield 'a page that lacks one of the words' => ['energi krydsord', []];
    }

    public function testTheFormOfLettersIsUnifiedAndWhatOneCannotSeeIsLeftOut(): void
    {
        $page = PageWords::read(3, [
            ['text' => "\u{FB01}n\u{200B}t", 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0],
            ['text' => "\u{202E}", 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0],
            ['text' => '<b>', 'box' => [5, 6, 7, 8], 'line' => 1, 'block' => 2],
        ], SearchedWords::in('fint'));

        self::assertEquals([new PageWord('fint', [1, 2, 3, 4], 0, 0, false, 1), new PageWord('<b>', [5, 6, 7, 8], 1, 2)], $page->words);
        self::assertSame(3, $page->page);
    }

    /** @param list<list<string>> $blocks */
    private static function read(array $blocks, string $query = ''): PageWords
    {
        $placed = [];
        $line = -1;
        foreach ($blocks as $block => $lines) {
            foreach ($lines as $words) {
                ++$line;
                foreach (explode(' ', $words) as $word) {
                    $placed[] = ['text' => $word, 'box' => [0, 0, 1, 1], 'line' => $line, 'block' => $block];
                }
            }
        }

        return PageWords::read(1, $placed, SearchedWords::in($query));
    }

    /** @param list<PageWord> $words */
    private static function text(array $words): string
    {
        return array_map(static fn (PageWord $word): string => $word->text . ($word->continues ? '' : ' '), $words)
            |> implode(...)
            |> trim(...);
    }
}
