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

    /** Mistakes that are mended. Behind them the feed breaks off. */
    private const int MOST_MENDED = 100_000;

    /** libxml compares each attribute of a tag with all others, in the version that Debian has. */
    private const int TAG_BYTES = 8192;

    /** Entities in one text. libxml measures what it has of the text before it adds the next one. */
    private const int MOST_SIGNS = 50_000;

    /** Tags and marked texts. A feed with 5,000 entries has about 400,000. */
    private const int MOST_TAGS = 1_000_000;

    private const string TAG = '~\G<[^<>"\']*+(?:"[^"]*+"[^<>"\']*+|\'[^\']*+\'[^<>"\']*+)*+>~';

    /** @param \Closure(): void $breathe called between the parts */
    public static function mend(string $path, \Closure $breathe): void
    {
        $rest = '';
        $isMarked = false;
        $left = self::MOST_MENDED;
        self::rewrite($path, 0, static function (string $part, bool $isLast) use (&$rest, &$isMarked, &$left, $breathe): string {
            $breathe();
            $text = $rest . preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/', '', $part);
            $mended = '';
            $at = 0;
            while (true) {
                $end = strpos($text, $isMarked ? self::MARKED_END : self::MARKED, $at);
                if ($end === false) {
                    break;
                }
                $end += strlen($isMarked ? self::MARKED_END : self::MARKED);
                $next = substr($text, $at, $end - $at);
                $mended .= $isMarked ? $next : self::entities($next, $left);
                $at = $end;
                $isMarked = !$isMarked;
            }
            $text = substr($text, $at);
            $cut = $isLast ? strlen($text) : max(0, strlen($text) - self::TAIL_BYTES);
            // An entity that begins before the cut stays whole.
            $from = max(0, $cut - self::TAIL_BYTES);
            $tail = substr($text, $from, $cut - $from);
            $begun = strrpos($tail, '&');
            $cut = $isLast || $begun === false ? $cut : $from + $begun;
            $rest = substr($text, $cut);
            $next = substr($text, 0, $cut);

            return $mended . ($isMarked ? $next : self::entities($next, $left));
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

    /**
     * Ends the file before what no feed has and what costs a reader minutes or hours: a declaration, a tag or a text of
     * many parts, and more tags than the longest feed has.
     *
     * @param \Closure(): void $breathe called between the parts
     *
     * @return bool whether it did
     */
    public static function cutCrafted(string $path, \Closure $breathe): bool
    {
        $file = fopen($path, 'r+b') ?: throw new \RuntimeException('The feed cannot be read.');
        try {
            $text = '';
            $begin = $at = $tags = $signs = 0;
            // What ends the marked text, the comment or the instruction in which the reading stands.
            $closing = null;
            while (true) {
                if (strlen($text) - $at <= self::TAG_BYTES && !feof($file)) {
                    $breathe();
                    $begin += $at;
                    $text = substr($text, $at) . stream_get_contents($file, self::PART_BYTES);
                    $at = 0;
                }
                $next = strpos($text, $closing ?? '<', $at);
                // The end of what closes can stand in the next part.
                $until = $next === false ? max($at, strlen($text) - 2) : $next;
                $signs = $closing !== null ? 0 : $signs + ($until === $at ? 0 : substr_count($text, '&', $at, $until - $at));
                if ($next === false && feof($file) && $signs <= self::MOST_SIGNS) {
                    return false;
                }
                if (++$tags > self::MOST_TAGS || $signs > self::MOST_SIGNS) {
                    break;
                }
                $at = $until;
                if ($next === false) {
                    continue;
                }
                $signs = 0;
                if ($closing !== null) {
                    $at += strlen($closing);
                    $closing = null;
                    continue;
                }
                $sign = $text[$at + 1] ?? '';
                if ($sign === '!' || $sign === '?') {
                    $closing = match (true) {
                        $sign === '?' => '?>',
                        substr_compare($text, self::MARKED, $at, strlen(self::MARKED)) === 0 => self::MARKED_END,
                        substr_compare($text, '<!--', $at, 4) === 0 => '-->',
                        default => null,
                    };
                    if ($closing === null) {
                        break;
                    }
                    continue;
                }
                $length = preg_match(self::TAG, $text, $tag, 0, $at) === 1 ? strlen($tag[0]) : 0;
                if ($length > self::TAG_BYTES || ($length === 0 && strlen($text) - $at > self::TAG_BYTES && preg_match('~[a-z_:/]~i', $sign) === 1)) {
                    break;
                }
                $at += max(1, $length);
            }
            ftruncate($file, $begin + $at);

            return true;
        } finally {
            fclose($file);
        }
    }

    /** @param int $left how many mistakes are still mended */
    private static function entities(string $text, int &$left): string
    {
        if ($left <= 0) {
            return $text;
        }
        $mended = (string) preg_replace_callback(
            '/&(?!(?:amp|lt|gt|quot|apos|#\d{1,7}|#x[0-9a-f]{1,6});)(?:([a-z][a-z0-9]{1,31});)?/i',
            static function (array $found): string {
                $character = isset($found[1]) ? html_entity_decode($found[0], ENT_QUOTES | ENT_HTML5) : $found[0];

                return $character === $found[0] ? '&amp;' . substr($found[0], 1) : $character;
            },
            $text,
            $left,
            $count,
        );
        $left -= $count;

        return $mended;
    }

    /** @param \Closure(string, bool): string $change gets each part, and whether it is the last */
    private static function rewrite(string $path, int $from, \Closure $change): void
    {
        $changed = tempnam(dirname($path), 'feed-') ?: throw new \RuntimeException('The feed cannot be rewritten.');
        [$old, $new] = [fopen($path, 'rb'), fopen($changed, 'wb')];
        try {
            if ($old === false || $new === false) {
                throw new \RuntimeException('The feed cannot be rewritten.');
            }
            fseek($old, $from);
            do {
                $part = (string) stream_get_contents($old, self::PART_BYTES);
                $next = $change($part, feof($old));
                if (fwrite($new, $next) !== strlen($next)) {
                    throw new \RuntimeException('The feed cannot be rewritten.');
                }
            } while (!feof($old));
        } catch (\Throwable $failure) {
            unlink($changed);

            throw $failure;
        } finally {
            array_map(fclose(...), array_filter([$old, $new], is_resource(...)));
        }
        rename($changed, $path);
    }
}
