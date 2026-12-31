<?php

declare(strict_types=1);

namespace App\Shared\Domain\Service;

use Normalizer;

/** Tells which spellings are one name or title, and what a search compares. */
final readonly class NameKey
{
    public const array TRANSCRIPTIONS = [
        'æ' => 'ae',
        'ø' => 'oe',
        'å' => 'aa',
        'ä' => 'ae',
        'ö' => 'oe',
        'ü' => 'ue',
        'ß' => 'ss',
    ];

    /**
     * Two names are one when their keys are equal: `H.G. Wells`, `H. G. Wells` and `HG WELLS`. The key
     * ignores case, accents, spaces and signs, and writes `ø` like `oe`, `å` like `aa`, and so on.
     */
    public static function of(string $name): string
    {
        return str_replace(' ', '', self::words($name));
    }

    /** The text folded in the same way, with one space between its words, as titles are compared. */
    public static function words(string $text): string
    {
        $lowercase = (string) Normalizer::normalize($text) |> mb_strtolower(...);
        $decomposed = Normalizer::normalize(strtr($lowercase, self::TRANSCRIPTIONS), Normalizer::FORM_D);
        // Only the accents of European letters: the marks of other scripts are vowels.
        $words = preg_replace(['/[\x{0300}-\x{036F}\'’]+/u', '/[^\p{L}\p{M}\p{N}]+/u'], ['', ' '], (string) $decomposed) |> strval(...) |> trim(...);

        // A name of signs alone has no words; an empty key would make all such names one.
        return $words !== '' ? $words : trim($lowercase);
    }

    /**
     * The words by which a search finds a book. A person's name stands in it twice, because `HG` is
     * one word to the reader and two in the name.
     *
     * @param list<string>  $people
     * @param list<?string> $titles
     */
    public static function ofBook(array $titles, array $people): string
    {
        return implode(' ', [
            ...array_map(self::words(...), array_filter($titles, is_string(...))),
            ...array_map(self::words(...), $people),
            ...array_map(self::of(...), $people),
        ]);
    }
}
