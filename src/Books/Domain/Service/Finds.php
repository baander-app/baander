<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\Find;
use App\Books\Domain\ValueObject\ReadableText;
use App\Books\Domain\ValueObject\SectionText;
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
     * @param SectionText $passage a part of a section
     * @param int         $start   where the part begins in the section
     *
     * @return list<Find> in the order of the text
     */
    public static function in(SectionText $passage, int $section, int $start, SearchedWords $words): array
    {
        $text = ReadableText::of($passage);
        $groups = [];
        $first = null;
        foreach (self::matches($text->text, $words) as [$offset, $length, $term]) {
            if ($first === null || mb_strlen(substr($text->text, $first, $offset - $first)) >= self::REACH) {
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

        return array_map(static function (array $group) use ($text, $section, $start, $words): Find {
            $characters = mb_strlen(substr($text->text, 0, $group[0][0]));
            $places = [];
            foreach ($group as [$offset, $length]) {
                $from = $characters + mb_strlen(substr($text->text, $group[0][0], $offset - $group[0][0]));
                [$begin, $end] = $text->placesOf($from, $from + mb_strlen(substr($text->text, $offset, $length)));
                $places[] = [$start + $begin, $start + $end];
            }

            return new Find($section, $places, FoundLine::at($text->text, $group[0][0], $words));
        }, $best);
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
