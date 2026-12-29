<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

use Normalizer;

/** Tells which spellings are one title, and which of them to show. */
final readonly class PublicationTitleKey
{
    private const array TRANSCRIPTIONS = [
        'æ' => 'ae',
        'ø' => 'oe',
        'å' => 'aa',
        'ä' => 'ae',
        'ö' => 'oe',
        'ü' => 'ue',
        'ß' => 'ss',
    ];

    /**
     * Two titles are one when their keys are equal. The key ignores case, accents, apostrophes and
     * separators, and writes `ø` like `oe`, `å` like `aa`, and so on.
     */
    public function of(string $title): string
    {
        $lowercase = self::composed($title) |> mb_strtolower(...);
        $decomposed = Normalizer::normalize(strtr($lowercase, self::TRANSCRIPTIONS), Normalizer::FORM_D);
        $words = preg_replace(["/\p{Mn}+|['’]/u", '/[^\p{L}\p{N}]+/u'], ['', ' '], (string) $decomposed);
        $key = trim((string) $words);

        // A title of symbols alone has no words; an empty key would join all such titles.
        return $key !== '' ? $key : trim($lowercase);
    }

    /** The spelling with more native letters, then the one in mixed case, else the current one. */
    public function preferredSpelling(string $current, string $candidate): string
    {
        return self::spellingRank($candidate) > self::spellingRank($current) ? $candidate : $current;
    }

    /** @return array{int, bool} */
    private static function spellingRank(string $title): array
    {
        $title = self::composed($title);

        return [
            (int) preg_match_all('/(?![A-Za-z])\p{L}/u', $title),
            $title !== mb_strtoupper($title) && $title !== mb_strtolower($title),
        ];
    }

    private static function composed(string $title): string
    {
        return (string) Normalizer::normalize($title);
    }
}
