<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

use Normalizer;

/**
 * Tells the language of many pages by counting: first the letters of scripts that one language uses, then the words of
 * FrequentWords. An answer that is not clear is none, because a screen reader reads a text in a wrong language worse
 * than in an unnamed one.
 */
final readonly class TextLanguage
{
    /** What belongs to one language has to be so many times as much as what speaks for another one. */
    private const float CLEARLY_MORE = 1.5;

    private const int LEAST_HITS = 200;

    /**
     * The share of all words that are frequent ones of the language. Prose has 18 to 24 % of them in Finnish, Russian and
     * Polish and 34 to 45 % in the other languages. Most related languages without a list stay below the limit: 6 % of
     * the words of an Estonian text are on the Finnish list, 8 % of a Ukrainian one on the Russian and 13 % of a
     * Romanian one on the Spanish.
     */
    private const float LEAST_SHARE = 0.15;

    /** About the letters of LEAST_HITS words. */
    private const int LEAST_LETTERS = 1_000;

    /** The letters of a script that one language uses, by its code. Japanese has Chinese characters besides. */
    private const array SCRIPTS = [
        'ja' => '[\p{Hiragana}\p{Katakana}]',
        'ko' => '\p{Hangul}',
        'el' => '\p{Greek}',
        'he' => '\p{Hebrew}',
        'th' => '\p{Thai}',
    ];

    /** The share of kana in Japanese text, which a Chinese one that quotes some does not reach. */
    private const float LEAST_KANA = 0.2;

    /**
     * @param list<string> $pages
     *
     * @return string|null a code of two letters
     */
    public function of(array $pages): ?string
    {
        $text = implode("\n", $pages)
            |> (static fn (string $text): string => (string) Normalizer::normalize($text, Normalizer::FORM_KC))
            // Nobody sees the hyphens inside of words.
            |> (static fn (string $text): string => (string) preg_replace('/\p{Cf}+/u', '', $text))
            |> mb_strtolower(...);
        $letters = self::count('\p{L}', $text);
        foreach (self::SCRIPTS as $language => $script) {
            $own = self::count('(?=\p{L})' . $script, $text);
            $own += $language === 'ja' ? self::charactersBeside($own, $text) : 0;
            $others = $letters - $own;
            if ($own >= self::CLEARLY_MORE * $others) {
                return $own >= self::LEAST_LETTERS ? $language : null;
            }
            if ($others < self::CLEARLY_MORE * $own) {
                return null;
            }
        }

        return self::byWords($text);
    }

    /** @return int the Chinese characters of a Japanese text; 0 when the text has too few kana to be one */
    private static function charactersBeside(int $kana, string $text): int
    {
        $characters = self::count('\p{Han}', $text);

        return $kana > 0 && $kana >= self::LEAST_KANA * ($kana + $characters) ? $characters : 0;
    }

    private static function byWords(string $text): ?string
    {
        preg_match_all('/\p{L}[\p{L}\p{M}]+/u', $text, $words);
        $counts = array_count_values($words[0]);
        $lists = FrequentWords::byLanguage();
        $needed = max(self::LEAST_HITS, self::LEAST_SHARE * count($words[0]));
        $known = array_filter($lists, static fn (array $list): bool => self::hits($counts, $list) >= $needed);

        return array_find_key($known, static fn (array $list, string $language): bool => array_all(
            $lists,
            static fn (array $other, string $code): bool => $code === $language || self::isClearlyMore(
                self::hits($counts, array_diff_key($list, $other)),
                self::hits($counts, array_diff_key($other, $list)),
            ),
        ));
    }

    private static function isClearlyMore(int $own, int $theirs): bool
    {
        return $own > 0 && $own >= self::CLEARLY_MORE * $theirs;
    }

    /**
     * @param array<array-key, int>  $counts how often each word stands in the text
     * @param array<array-key, true> $list
     */
    private static function hits(array $counts, array $list): int
    {
        return array_sum(array_intersect_key($counts, $list));
    }

    private static function count(string $pattern, string $text): int
    {
        return (int) preg_match_all('/' . $pattern . '/u', $text);
    }
}
