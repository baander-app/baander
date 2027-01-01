<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use App\Shared\Domain\Service\UnaccentedText;
use App\Shared\Domain\ValueObject\SearchedWords;
use Normalizer;

/** The words of a page in the order in which one reads them, with those marked that a search finds. */
final readonly class PageWords
{
    public const int MAX = 5000;

    private const string HYPHENS = '-\x{2010}\x{00AD}';

    /** Words before which a hyphen stands for a left out part, as in `nord- og sydsjællandske`. */
    private const array CONJUNCTIONS = ['og', 'eller', 'samt', 'og/eller', 'och', 'und', 'oder', 'bis', 'sowie', 'and', 'or', 'to'];

    /**
     * @param list<PageWord> $words
     * @param int            $matches how many finds the words hold
     */
    private function __construct(public int $page, public array $words, public int $matches)
    {
    }

    /** @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> $placed as they stand in the file */
    public static function read(int $page, array $placed, SearchedWords $searched): self
    {
        $words = [];
        foreach (array_slice($placed, 0, self::MAX) as $word) {
            $text = self::plain($word['text']);
            if ($text !== '') {
                $words[] = ['text' => $text] + $word;
            }
        }
        $words = self::undivided($words);
        $finds = self::finds($words, $searched);

        return new self($page, array_map(
            static fn (array $word, int $index): PageWord => new PageWord($word['text'], $word['box'], $word['line'], $word['block'], $word['continues'], $finds[$index] ?? null),
            $words,
            array_keys($words),
        ), $finds === [] ? 0 : max($finds));
    }

    /** Without invisible characters, except a soft hyphen at the end, which says that the word goes on. */
    private static function plain(string $text): string
    {
        $composed = (string) Normalizer::normalize(mb_scrub($text), Normalizer::FORM_KC);

        return (string) preg_replace('/(?:(?!\x{00AD}$)[\s\p{C}])+/u', '', $composed);
    }

    /**
     * Joins what the end of a line divided. The hyphen goes where both sides have the same case, stays
     * between numbers and names, and where a conjunction follows nothing was divided.
     *
     * @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> $words
     *
     * @return list<array{text: string, box: array{int, int, int, int}, line: int, block: int, continues: bool}>
     */
    private static function undivided(array $words): array
    {
        $undivided = [];
        foreach ($words as $index => $word) {
            $next = $words[$index + 1] ?? null;
            $isDivided = false;
            if (preg_match('/^(.*([\p{L}\p{N}]))([' . self::HYPHENS . '])$/u', $word['text'], $parts) === 1) {
                [, $stem, $last, $hyphen] = $parts;
                $goesOn = $next !== null && $next['line'] !== $word['line'] && !in_array(mb_strtolower($next['text']), self::CONJUNCTIONS, true);
                $isOneWord = $goesOn && ($hyphen === "\u{00AD}" || self::sameCase($last, $next['text']));
                $isDivided = $isOneWord || ($goesOn && $next['block'] === $word['block'] && preg_match('/^[\p{L}\p{N}]/u', $next['text']) === 1);
                $word['text'] = $isOneWord || $hyphen === "\u{00AD}" ? $stem : $word['text'];
            }
            $undivided[] = $word + ['continues' => $isDivided];
        }

        return $undivided;
    }

    private static function sameCase(string $letter, string $next): bool
    {
        return preg_match('/^(?:\p{Ll}\p{Ll}|\p{Lu}\p{Lu})/u', $letter . $next) === 1;
    }

    /**
     * Finds that share a word are one. A page that lacks a term is not found, so nothing on it is.
     *
     * @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int, continues: bool}> $words
     *
     * @return array<int, int> the number of the find by the index of the word
     */
    private static function finds(array $words, SearchedWords $searched): array
    {
        $text = '';
        $indexes = [];
        foreach ($words as $index => $word) {
            $compared = UnaccentedText::of($word['text']);
            $indexes += array_fill(strlen($text), strlen($compared), $index);
            $text .= $compared . ($word['continues'] ? '' : ' ');
        }
        $ranges = [];
        foreach ($searched->patterns() as $pattern) {
            if ((int) preg_match_all('/' . $pattern . '/iu', $text, $found, PREG_OFFSET_CAPTURE) === 0) {
                return [];
            }
            foreach ($found[0] as [$match, $offset]) {
                $ranges[] = [$indexes[$offset], $indexes[$offset + strlen($match) - 1]];
            }
        }
        sort($ranges);

        $finds = [];
        $number = 0;
        $end = -1;
        foreach ($ranges as [$first, $last]) {
            $number += $first > $end ? 1 : 0;
            $end = max($end, $last);
            $finds += array_fill($first, $last - $first + 1, $number);
        }

        return $finds;
    }
}
