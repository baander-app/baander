<?php

declare(strict_types=1);

namespace App\Shared\Domain\Service;

use Normalizer;

/** Writes the letters of Europe without their accents, so that `cafe` finds `café`. */
final readonly class UnaccentedText
{
    /** Letters of their own, for which a search writes two. */
    private const string LETTERS = 'åäöüÅÄÖÜ';

    /** @return string with a character for each of the text, which is normalized */
    public static function of(string $text): string
    {
        static $letters = self::letters();

        return mb_check_encoding($text, 'ASCII') ? $text : strtr($text, $letters);
    }

    /** @return array<string, string> the letter alone by each one that carries accents */
    private static function letters(): array
    {
        $letters = [];
        // Latin, Greek and Cyrillic.
        foreach ([...range(0xC0, 0x24F), ...range(0x370, 0x52F), ...range(0x1E00, 0x1FFF)] as $code) {
            $letter = mb_chr($code);
            if (preg_match('/^(\P{M})([\x{300}-\x{36F}])[\x{300}-\x{36F}]*$/u', (string) Normalizer::normalize($letter, Normalizer::FORM_D), $parts) === 1) {
                $own = (string) Normalizer::normalize($parts[1] . $parts[2]);
                $letters[$letter] = str_contains(self::LETTERS, $own) ? $own : $parts[1];
            }
        }

        return $letters;
    }
}
