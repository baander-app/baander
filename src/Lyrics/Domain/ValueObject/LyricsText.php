<?php

declare(strict_types=1);

namespace App\Lyrics\Domain\ValueObject;

/**
 * Lyrics as a song itself holds them: an LRC file's text, or plain text.
 *
 * A text with at least one timed line is LRC. Its synced form is the text without the times
 * that enhanced LRC puts before single words, and its plain form is its timed lines in the
 * order they are sung, without tags.
 */
final readonly class LyricsText
{
    private const string TIME = '\s*\d+\s*:\s*\d+(?:\s*[.:]\s*\d+)?\s*';
    private const string TIMED_LINE = '/^\s*((?:\[' . self::TIME . '\]\s*)+)(.*)$/s';
    private const string ID_TAG_LINE = '/^\s*\[(?:ti|ar|al|au|lr|length|by|offset|re|tool|ve|la|#)\s*:[^\]]*\]\s*$/i';

    private function __construct(
        public string $plain,
        public ?string $synced,
    ) {
    }

    /** @return self|null null when the text holds no words */
    public static function parse(string $text): ?self
    {
        $text = self::withoutWordTimes($text);
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $timed = self::timedLines($lines);
        $plain = $timed === []
            ? array_filter($lines, static fn (string $line): bool => preg_match(self::ID_TAG_LINE, $line) !== 1)
            : $timed;
        $words = trim(implode("\n", $plain));

        return $words === '' ? null : new self($words, $timed === [] ? null : trim($text));
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string> the text of each timed line, once per time it has, in the order of the times
     */
    private static function timedLines(array $lines): array
    {
        $timed = [];
        foreach ($lines as $line) {
            if (preg_match(self::TIMED_LINE, $line, $match) !== 1) {
                continue;
            }
            preg_match_all('/\d+(?:\s*[.:]\s*\d+)+/', $match[1], $times);
            foreach ($times[0] as $time) {
                $timed[] = ['at' => self::seconds($time), 'text' => trim($match[2])];
            }
        }
        usort($timed, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return array_column($timed, 'text');
    }

    /** `mm:ss`, with a fraction after a point or a second colon. */
    private static function seconds(string $time): float
    {
        $parts = preg_split('/\s*[.:]\s*/', $time) ?: [];

        return (int) $parts[0] * 60 + (float) (($parts[1] ?? '0') . '.' . ($parts[2] ?? '0'));
    }

    private static function withoutWordTimes(string $text): string
    {
        $time = '<' . self::TIME . '>';

        return (string) preg_replace(['/[ \t]+' . $time . '[ \t]+/', '/' . $time . '/'], [' ', ''], $text);
    }
}
