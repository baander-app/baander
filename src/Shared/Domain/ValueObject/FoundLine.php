<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

use App\Shared\Domain\Service\UnaccentedText;
use Normalizer;

/** One line of a text around what a search found there, cut into plain pieces so that no client reads markup. */
final readonly class FoundLine
{
    /** In characters. The line begins shortly before the match, so that a narrow list still shows it. */
    private const int BEFORE = 30;
    private const int AFTER = 90;

    /** @param list<array{text: string, match: bool}> $pieces whose texts together are the line */
    private function __construct(public array $pieces)
    {
    }

    /** The line with the most of the words, the first among equals; the beginning of the text when it holds none. */
    public static function around(string $text, SearchedWords $words): self
    {
        $plain = self::plain($text);
        $compared = UnaccentedText::of($plain);
        $character = mb_strlen(substr($compared, 0, self::bestMatch($compared, $words->patterns())));

        return self::at($plain, $compared, $character, $words);
    }

    /**
     * The line that begins shortly before a match.
     *
     * @param string $text      without characters that a client should not get, such as those that turn the direction of writing
     * @param string $compared  the text in the form in which the words are found, with a character for each of it
     * @param int    $character where the match begins
     */
    public static function at(string $text, string $compared, int $character, SearchedWords $words): self
    {
        $line = self::line($text, $character);
        if ($words->isEmpty()) {
            return new self([['text' => $line, 'match' => false]]);
        }

        $pieces = [];
        $at = 0;
        $found = '/(' . implode('|', $words->patterns()) . ')/iu';
        foreach (preg_split($found, self::line($compared, $character), flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$line] as $index => $piece) {
            if ($piece !== '') {
                $pieces[] = ['text' => mb_substr($line, $at, $length = mb_strlen($piece)), 'match' => $index % 2 === 1];
                $at += $length;
            }
        }

        return new self($pieces);
    }

    private static function line(string $text, int $character): string
    {
        return (string) preg_replace('/\s+/u', ' ', self::before(mb_substr($text, 0, $character)) . self::after(mb_substr($text, $character)));
    }

    /** One line without invisible characters: those that turn the direction of writing would reach the client's own text. */
    private static function plain(string $text): string
    {
        $composed = (string) Normalizer::normalize($text, Normalizer::FORM_KC);

        return trim((string) preg_replace(['/[\p{Cf}\p{Co}\p{Cn}]+/u', '/[\s\p{Cc}]+/u'], ['', ' '], $composed));
    }

    /**
     * @param list<string> $patterns
     *
     * @return int the offset in bytes of the match that has the most different words close behind it
     */
    private static function bestMatch(string $text, array $patterns): int
    {
        $matches = [];
        foreach ($patterns as $word => $pattern) {
            preg_match_all('/' . $pattern . '/iu', $text, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [, $offset]) {
                $matches[] = [$offset, $word];
            }
        }
        sort($matches);

        $best = 0;
        $most = 0;
        foreach ($matches as $index => [$offset]) {
            $words = [];
            for ($next = $index; isset($matches[$next]) && $matches[$next][0] < $offset + self::AFTER; ++$next) {
                $words[$matches[$next][1]] = true;
            }
            if (count($words) > $most) {
                $best = $offset;
                $most = count($words);
            }
        }

        return $best;
    }

    private static function before(string $all): string
    {
        $near = mb_substr($all, -self::BEFORE);

        return $near === $all ? $near : '…' . (string) preg_replace('/^\S*\s/u', '', $near);
    }

    private static function after(string $all): string
    {
        $near = mb_substr($all, 0, self::AFTER);

        return $near === $all ? $near : (string) preg_replace('/\s\S*$/u', '', $near) . '…';
    }
}
