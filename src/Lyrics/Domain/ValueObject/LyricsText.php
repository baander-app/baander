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
    /** Digits are limited to what an integer of milliseconds holds; a longer number is not a time. */
    private const string TIME = '\s*\d{1,6}\s*:\s*\d{1,6}(?:\s*[.:]\s*\d{1,9})?\s*';
    private const string TIMED_LINE = '/^\s*((?:\[' . self::TIME . '\]\s*)+)(.*)$/s';
    private const string OFFSET_TAG = '/^\s*\[offset\s*:\s*([+-]?\d{1,9})\s*\]\s*$/i';
    private const string ID_TAG_LINE = '/^\s*\[(?:ti|ar|al|au|lr|length|by|offset|re|tool|ve|la|#)\s*:[^\]]*\]\s*$/i';

    /** @param list<LyricsLine> $lines the timed lines in the order they are sung; none for plain text */
    private function __construct(
        public string $plain,
        public ?string $synced,
        public array $lines,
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
            : array_map(static fn (LyricsLine $line): string => $line->text, $timed);
        $words = trim(implode("\n", $plain));

        return $words === '' ? null : new self($words, $timed === [] ? null : trim($text), $timed);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<LyricsLine> each timed line, once per time it has, in the order of the times
     */
    private static function timedLines(array $lines): array
    {
        $offset = self::offset($lines);
        $timed = [];
        foreach ($lines as $line) {
            if (preg_match(self::TIMED_LINE, $line, $match) !== 1) {
                continue;
            }
            preg_match_all('/\d+(?:\s*[.:]\s*\d+)+/', $match[1], $times);
            foreach ($times[0] as $time) {
                $timed[] = new LyricsLine(self::milliseconds($time) - $offset, trim($match[2]));
            }
        }
        usort($timed, static fn (LyricsLine $a, LyricsLine $b): int => $a->startMilliseconds <=> $b->startMilliseconds);

        return array_map(
            static fn (LyricsLine $line): LyricsLine => new LyricsLine(max(0, $line->startMilliseconds), $line->text),
            $timed,
        );
    }

    /**
     * The milliseconds in the `[offset:]` tag; a positive offset makes every line start sooner.
     *
     * @param list<string> $lines
     */
    private static function offset(array $lines): int
    {
        foreach ($lines as $line) {
            if (preg_match(self::OFFSET_TAG, $line, $match) === 1) {
                return (int) $match[1];
            }
        }

        return 0;
    }

    /** `mm:ss`, with a fraction after a point or a second colon. */
    private static function milliseconds(string $time): int
    {
        $parts = preg_split('/\s*[.:]\s*/', $time) ?: [];

        return (int) $parts[0] * 60_000 + (int) round((float) (($parts[1] ?? '0') . '.' . ($parts[2] ?? '0')) * 1000);
    }

    private static function withoutWordTimes(string $text): string
    {
        $time = '<' . self::TIME . '>';

        return (string) preg_replace(['/[ \t]+' . $time . '[ \t]+/', '/' . $time . '/'], [' ', ''], $text);
    }
}
