<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use App\Reading\Domain\Service\PublicationTitleKey;
use Normalizer;

/**
 * The words that a member searches on the pages of issues, each in all of its spellings: `ø` like
 * `oe`, `å` like `aa` and so on, as in titles. A page has to hold every word.
 */
final readonly class SearchedWords
{
    /** Shorter words begin too many others. */
    private const int SHORTEST_BEGINNING = 3;

    private const string LETTER = '[\p{L}\p{M}\p{N}]';

    /** How Danish and Norwegian, Swedish, and German, the last with two ways to write `ss`, spell a transcription. */
    private const array NATIVE_SPELLINGS = [
        ['aa' => 'å', 'ae' => 'æ', 'oe' => 'ø'],
        ['aa' => 'å', 'ae' => 'ä', 'oe' => 'ö'],
        ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü'],
        ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü', 'ss' => 'ß'],
    ];

    /** @param list<non-empty-list<string>> $spellings of each word, in lower case and in letters and digits alone */
    private function __construct(public array $spellings)
    {
    }

    public static function in(string $query): self
    {
        $composed = Normalizer::normalize(mb_scrub($query), Normalizer::FORM_KC);
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower((string) $composed), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return new self(array_map(self::spellingsOf(...), array_unique($words)) |> array_values(...));
    }

    public function isEmpty(): bool
    {
        return $this->spellings === [];
    }

    /** Whether the spelling also finds the longer words that begin with it, such as compounds and inflections. */
    public static function findsBeginnings(string $spelling): bool
    {
        return mb_strlen($spelling) >= self::SHORTEST_BEGINNING && !ctype_digit($spelling);
    }

    /** @return list<string> for each word a caseless expression, without delimiters, for the words of a text it finds */
    public function patterns(): array
    {
        return array_map(static function (array $spellings): string {
            $found = array_map(
                static fn (string $spelling): string => $spelling
                    . (self::findsBeginnings($spelling) ? self::LETTER . '*+' : '(?!' . self::LETTER . ')'),
                $spellings,
            );

            return '(?<!' . self::LETTER . ')(?:' . implode('|', $found) . ')';
        }, $this->spellings);
    }

    /** @return non-empty-list<string> */
    private static function spellingsOf(string $word): array
    {
        $transcribed = new PublicationTitleKey()->of($word);
        $native = array_map(static fn (array $letters): string => strtr($transcribed, $letters), self::NATIVE_SPELLINGS);

        return array_unique([$word, $transcribed, ...$native]) |> array_values(...);
    }
}
