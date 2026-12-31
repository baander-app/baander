<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\Find;
use App\Books\Domain\ValueObject\SearchPassage;
use App\Shared\Domain\ValueObject\FoundLine;
use App\Shared\Domain\ValueObject\SearchedWords;

/** Finds the places of searched words in a passage that the index answered. */
final readonly class Finds
{
    /** How far apart words may begin that are one find, in characters: a line shows as many behind its first word. */
    private const int REACH = 90;

    /**
     * One find for each word or phrase, or for several that one line shows. Of several terms only the finds with
     * the most of them count, and only the first one where no two stand together.
     *
     * @param array<int, true> $listed the characters of the section where a word begins that the passage before this
     *                                 one listed, whose end it repeats
     *
     * @return list<Find> in the order of the text
     */
    public static function in(SearchPassage $passage, int $section, SearchedWords $words, array $listed = []): array
    {
        $text = $passage->text;
        $groups = [];
        $first = null;
        foreach (self::matches($text->compared, $words) as [$offset, $length, $term]) {
            if ($first === null || mb_strlen(substr($text->compared, $first, $offset - $first)) >= self::REACH) {
                $first = $offset;
                $groups[] = [];
            }
            $groups[array_key_last($groups)][] = [$offset, $length, $term];
        }
        $termsOf = static fn (array $group): int => array_column($group, 2) |> array_unique(...) |> count(...);
        $most = $groups === [] ? 0 : max(array_map($termsOf, $groups));
        $best = array_filter($groups, static fn (array $group): bool => $termsOf($group) === $most) |> array_values(...);
        if ($most === 1 && count($words->terms) > 1) {
            $best = array_slice($best, 0, 1);
        }

        $finds = [];
        foreach ($best as $group) {
            $places = [];
            $line = null;
            $characters = mb_strlen(substr($text->compared, 0, $group[0][0]));
            foreach ($group as [$offset, $length]) {
                $from = $characters + mb_strlen(substr($text->compared, $group[0][0], $offset - $group[0][0]));
                [$begin, $end] = $text->placesOf($from, $from + mb_strlen(substr($text->compared, $offset, $length)));
                if (!isset($listed[$passage->start + $begin])) {
                    $places[] = [$passage->start + $begin, $passage->start + $end];
                    $line ??= FoundLine::at($text->text, $text->compared, $from, $words);
                }
            }
            if ($line !== null) {
                $finds[] = new Find($section, $places, $line);
            }
        }

        return $finds;
    }

    /** @return list<array{int, int, int}> the offset and the length of each match in bytes, and the number of its term */
    private static function matches(string $text, SearchedWords $words): array
    {
        $matches = [];
        foreach ($words->patterns() as $term => $pattern) {
            preg_match_all('/' . $pattern . '/iu', $text, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$match, $offset]) {
                $matches[$offset] ??= [$offset, strlen($match), $term];
            }
        }
        ksort($matches);

        return array_values($matches);
    }
}
