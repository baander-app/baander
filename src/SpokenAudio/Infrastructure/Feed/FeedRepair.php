<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

/**
 * Mends in a file what programs write into feeds and XML does not allow: entities of HTML, ampersands that are not written
 * as one, and control characters. Each of them ends the reading of a feed.
 */
final readonly class FeedRepair
{
    private const int PART_BYTES = 262_144;
    private const string MARKED = '<![CDATA[';
    private const string MARKED_END = ']]>';

    /** The longest thing that two parts can divide: an entity, or the beginning of a marked text. */
    private const int TAIL_BYTES = 40;

    public static function mend(string $path): void
    {
        $rest = '';
        $isMarked = false;
        self::rewrite($path, 0, static function (string $part, bool $isLast) use (&$rest, &$isMarked): string {
            $text = $rest . preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/', '', $part);
            $mended = '';
            while (true) {
                $end = strpos($text, $isMarked ? self::MARKED_END : self::MARKED);
                if ($end === false) {
                    break;
                }
                $end += strlen($isMarked ? self::MARKED_END : self::MARKED);
                $mended .= $isMarked ? substr($text, 0, $end) : self::entities(substr($text, 0, $end));
                $text = substr($text, $end);
                $isMarked = !$isMarked;
            }
            $cut = $isLast ? strlen($text) : max(0, strlen($text) - self::TAIL_BYTES);
            // An entity that begins before the cut stays whole.
            $from = max(0, $cut - self::TAIL_BYTES);
            $tail = substr($text, $from, $cut - $from);
            $begun = strrpos($tail, '&');
            $cut = $isLast || $begun === false ? $cut : $from + $begun;
            $rest = substr($text, $cut);

            return $mended . ($isMarked ? substr($text, 0, $cut) : self::entities(substr($text, 0, $cut)));
        });
    }

    /** Some programs write empty lines before the declaration, where XML allows nothing. */
    public static function dropLeadingSpace(string $path): void
    {
        $head = (string) file_get_contents($path, length: 4096);
        $space = strspn($head, " \t\r\n");
        if ($space > 0 && $space < strlen($head)) {
            self::rewrite($path, $space, static fn (string $part): string => $part);
        }
    }

    private static function entities(string $text): string
    {
        return (string) preg_replace_callback(
            '/&(?!(?:amp|lt|gt|quot|apos|#\d{1,7}|#x[0-9a-f]{1,6});)(?:([a-z][a-z0-9]{1,31});)?/i',
            static function (array $found): string {
                $character = isset($found[1]) ? html_entity_decode($found[0], ENT_QUOTES | ENT_HTML5) : $found[0];

                return $character === $found[0] ? '&amp;' . substr($found[0], 1) : $character;
            },
            $text,
        );
    }

    /** @param \Closure(string, bool): string $change gets each part, and whether it is the last */
    private static function rewrite(string $path, int $from, \Closure $change): void
    {
        $changed = tempnam(dirname($path), 'feed-');
        [$old, $new] = [fopen($path, 'rb'), $changed === false ? false : fopen($changed, 'wb')];
        if ($old === false || $new === false) {
            throw new \RuntimeException('The feed cannot be rewritten.');
        }
        fseek($old, $from);
        do {
            $part = (string) stream_get_contents($old, self::PART_BYTES);
            $next = $change($part, feof($old));
            fwrite($new, $next);
        } while (!feof($old));
        fclose($old);
        fclose($new);
        rename((string) $changed, $path);
    }
}
