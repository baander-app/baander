<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

use App\Shared\Domain\Service\NameKey;
use App\Shared\Domain\Service\UnaccentedText;

/** A word, or what stood in quotation marks, in all of its spellings: `ø` like `oe`, `å` like `aa` and so on, as in titles. */
final readonly class SearchedTerm
{
    /** Shorter words begin too many others. */
    private const int SHORTEST_BEGINNING = 3;

    private const string LETTER = '[\p{L}\p{M}\p{N}]';

    /**
     * Of scripts that put no space between words, and of Korean, whose words carry their particles. A word of them can
     * begin and end anywhere, as in the index.
     */
    private const string UNSPACED = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Bopomofo}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}ー]';

    /** How Danish and Norwegian, Swedish, and German, the last with two ways to write `ss`, spell a transcription. */
    private const array NATIVE_SPELLINGS = [
        ['aa' => 'å', 'ae' => 'æ', 'oe' => 'ø'],
        ['aa' => 'å', 'ae' => 'ä', 'oe' => 'ö'],
        ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü'],
        ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü', 'ss' => 'ß'],
    ];

    /**
     * @param non-empty-list<string> $spellings in lower case
     * @param bool                   $isQuoted  whether words are whole and stand next to each other as in the spelling
     */
    private function __construct(public array $spellings, public bool $isQuoted)
    {
    }

    /** @param string $word letters and digits in lower case */
    public static function word(string $word): self
    {
        return new self(self::spellingsOf($word), false);
    }

    /** @param string $words with at least one letter or digit, in lower case; one spelling holds for all of them */
    public static function quoted(string $words): self
    {
        return new self(self::spellingsOf(preg_replace('/\s+/u', ' ', $words) ?? $words), true);
    }

    /** Whether the spelling also finds the longer words that begin with it, such as compounds and inflections. */
    public function findsBeginnings(string $spelling): bool
    {
        return !$this->isQuoted && mb_strlen($spelling) >= self::SHORTEST_BEGINNING && !ctype_digit($spelling) && !self::isUnspaced(mb_substr($spelling, -1));
    }

    /** A caseless expression, without delimiters, for what the term finds in a text. */
    public function pattern(): string
    {
        $found = array_map(fn (string $spelling): string => self::expression($spelling) . $this->end($spelling), $this->spellings);
        $begin = self::isUnspaced(mb_substr($this->spellings[0], 0, 1)) ? '' : '(?:(?<!' . self::LETTER . ')|(?<=' . self::UNSPACED . '))';

        return $begin . '(?:' . implode('|', $found) . ')';
    }

    /** What stands behind the spelling. */
    private function end(string $spelling): string
    {
        return match (true) {
            self::isUnspaced(mb_substr($spelling, -1)) => '',
            $this->findsBeginnings($spelling) => '(?:(?!' . self::UNSPACED . ')' . self::LETTER . ')*+',
            default => '(?:(?!' . self::LETTER . ')|(?=' . self::UNSPACED . '))',
        };
    }

    private static function isUnspaced(string $character): bool
    {
        return preg_match('/' . self::UNSPACED . '/u', $character) === 1;
    }

    /** White space only counts between two words, as in the index, which knows none beside punctuation. */
    private static function expression(string $spelling): string
    {
        $expression = '';
        $isAfterPunctuation = true;
        preg_match_all('/(\s*)(?:(' . self::LETTER . '+)|([^\s]))/u', $spelling, $parts, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($parts as [, $space, $word, $punctuation]) {
            $expression .= match (true) {
                $expression === '' => '',
                $isAfterPunctuation, $punctuation !== null => '\s*',
                $space !== '' => '\s+',
                default => '',
            };
            $expression .= $word ?? preg_quote((string) $punctuation, '/');
            $isAfterPunctuation = $punctuation !== null;
        }

        return $expression;
    }

    /** @return non-empty-list<string> */
    private static function spellingsOf(string $text): array
    {
        $transcribed = (string) preg_replace_callback('/' . self::LETTER . '+/u', static fn (array $word): string => NameKey::words($word[0]), $text);
        $native = array_map(static fn (array $letters): string => strtr($transcribed, $letters), self::NATIVE_SPELLINGS);

        return array_unique([$text, UnaccentedText::of($text), $transcribed, ...$native]) |> array_values(...);
    }
}
