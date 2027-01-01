<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Domain\Service\UnaccentedText;
use Normalizer;

/**
 * What a table keeps of a text that is only searched. The index knows no accents, and divides a text of Thai, Lao,
 * Khmer or Burmese, which has no spaces between words, at the marks inside of syllables. With each character on its
 * own a word of them is a phrase, which stands anywhere.
 */
final readonly class IndexedText
{
    private const string DIVIDED = '[\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]';

    /** @param string $text in any form, with what nobody sees in it, such as the hyphens inside of words */
    public static function ofAny(string $text): string
    {
        return self::of((string) preg_replace('/[\p{Cf}\p{Co}\p{Cn}]+/u', '', (string) Normalizer::normalize($text, Normalizer::FORM_KC)));
    }

    /** @param string $text normalized */
    public static function of(string $text): string
    {
        return trim((string) preg_replace('/(?=' . self::DIVIDED . ')|(?<=' . self::DIVIDED . ')/u', ' ', UnaccentedText::of($text)));
    }
}
