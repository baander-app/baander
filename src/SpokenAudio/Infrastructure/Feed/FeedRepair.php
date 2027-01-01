<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

/**
 * Makes a file from outside one that libxml reads in seconds and to its end. Programs write into feeds what XML does not
 * allow: entities of HTML, ampersands that are not written as one, and control characters.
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

    /** Counted by their signs, of which addresses hold some too. */
    private const int MOST_ATTRIBUTES = 200;

    /** For each name with a prefix it looks through all namespaces that the tags around it declare. */
    private const int MOST_LEVELS = 40;
    private const int MOST_NAMESPACES = 5;

    /** The tags that hold all others declare most of them. */
    private const int FREE_LEVELS = 2;

    /** Entities in one text. libxml measures what it has of the text before it adds the next one. */
    private const int MOST_SIGNS = 50_000;

    /** Tags, their attributes and marked texts. A feed with 5,000 entries has about 400,000. */
    private const int MOST_TAGS = 1_000_000;

    /** Encodings beside UTF-8 and UTF-16 that are read. In each of them the bytes of SPLITS are those signs and nothing else. */
    private const array ENCODINGS = [
        'iso-8859-1', 'iso-8859-2', 'iso-8859-3', 'iso-8859-4', 'iso-8859-5', 'iso-8859-6', 'iso-8859-7', 'iso-8859-8', 'iso-8859-9', 'iso-8859-10',
        'iso-8859-13', 'iso-8859-14', 'iso-8859-15', 'windows-1250', 'windows-1251', 'windows-1252', 'windows-1253', 'windows-1254', 'windows-1255',
        'windows-1256', 'windows-1257', 'windows-1258', 'koi8-r', 'koi8-u', 'shift_jis', 'euc-jp', 'euc-kr', 'gb2312', 'gbk', 'gb18030', 'big5',
    ];

    /** A file whose signs are one byte long is in UTF-8 whatever it says. */
    private const array UTF_8 = ['utf-8', 'utf8', 'us-ascii', 'ascii', 'utf-16', 'utf-16le', 'utf-16be', 'unicode'];
    private const string SPLITS = "\n\r\t >";

    /** libxml gives up what it has read last when a file ends early, so this stands there. */
    private const int PADDING_BYTES = 1024;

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

    /**
     * Writes the file in UTF-8, without its declaration and the empty lines that some programs write before it, and with
     * some space behind it. libxml then reads the signs that are measured here. It would follow a declaration to encodings
     * such as UTF-7, in which the bytes say nothing of the tags.
     *
     * @param \Closure(): void $breathe called between the parts
     *
     * @return bool false for an encoding that is not read, and for what does not begin with a tag
     */
    public static function toUtf8(string $path, \Closure $breathe): bool
    {
        $head = (string) file_get_contents($path, length: 4096);
        [$encoding, $mark] = match (true) {
            str_starts_with($head, "\xEF\xBB\xBF") => ['utf-8', 3],
            str_starts_with($head, "\xFF\xFE") => ['utf-16le', 2],
            str_starts_with($head, "\xFE\xFF") => ['utf-16be', 2],
            preg_match('~\A(?:\s\x00)*+<\x00~', $head) === 1 => ['utf-16le', 0],
            preg_match('~\A(?:\x00\s)*+\x00<~', $head) === 1 => ['utf-16be', 0],
            default => [self::declared($head), 0],
        };
        if ($encoding === null) {
            return false;
        }
        $rest = '';
        $isBegun = false;
        self::rewrite($path, $mark, static function (string $part, bool $isLast) use ($encoding, $breathe, &$rest, &$isBegun): string {
            $breathe();
            $text = $rest . $part;
            $whole = $isLast ? strlen($text) : self::wholeSigns($text, strlen($rest), $encoding);
            $rest = substr($text, $whole);
            $text = substr($text, 0, $whole);
            if ($encoding !== 'utf-8') {
                $text = (string) \UConverter::transcode($text, 'UTF-8', $encoding);
            }
            if (!$isBegun && $text !== '') {
                $isBegun = true;
                $text = (string) preg_replace('~\A\s*+(?:<\?xml\s[^>]{0,1000}\?>\s*+)?~', '', $text);
            }

            return $isLast && $isBegun ? $text . str_repeat(' ', self::PADDING_BYTES) : $text;
        });

        return preg_match('~\A<(?!\?xml\s|\x00)~', (string) file_get_contents($path, length: 8)) === 1;
    }

    /** The encoding that a file with signs of one byte says it has. Null for one that is not read. */
    private static function declared(string $head): ?string
    {
        $name = preg_match('~\A\s*+<\?xml\s[^>]*?\sencoding\s*=\s*["\']([\w.:-]+)["\']~', $head, $found) === 1 ? strtolower($found[1]) : 'utf-8';

        return match (true) {
            in_array($name, self::UTF_8, true) => 'utf-8',
            in_array($name, self::ENCODINGS, true) => $name,
            default => null,
        };
    }

    /** @return int how many bytes of a text end with a whole sign; what stood before $known has no end of one */
    private static function wholeSigns(string $text, int $known, string $encoding): int
    {
        if ($encoding === 'utf-8') {
            return strlen($text);
        }
        if ($encoding === 'utf-16le' || $encoding === 'utf-16be') {
            $whole = strlen($text) - strlen($text) % 2;
            $high = $whole === 0 ? 0 : ord($text[$whole - ($encoding === 'utf-16le' ? 1 : 2)]);

            // The first half of a sign that has two.
            return $high >= 0xD8 && $high <= 0xDB ? $whole - 2 : $whole;
        }
        $added = substr($text, $known);
        $open = strcspn(strrev($added), self::SPLITS);

        return $open === strlen($added) ? 0 : strlen($text) - $open;
    }

    /**
     * Ends the file before what no feed has and what costs a reader minutes or hours: a declaration, a tag or a text of
     * many parts, tags in many others, and more tags than the longest feed has.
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
            $begin = $at = $tags = $signs = $level = 0;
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
                // Everything else ends the reading.
                $isTag = preg_match('~[a-z_:/\x80-\xFF]~i', $sign) === 1;
                $length = $isTag && preg_match(self::TAG, $text, $tag, 0, $at) === 1 ? strlen($tag[0]) : 0;
                if ($length > self::TAG_BYTES || ($length === 0 && $isTag && strlen($text) - $at > self::TAG_BYTES)) {
                    break;
                }
                if ($length > 0) {
                    $attributes = substr_count($tag[0], '=');
                    $namespaces = $attributes === 0 || $level < self::FREE_LEVELS ? 0 : substr_count($tag[0], 'xmlns');
                    $tags += $attributes;
                    $level += $sign === '/' ? -1 : ($tag[0][-2] === '/' ? 0 : 1);
                    if ($level > self::MOST_LEVELS || $namespaces > self::MOST_NAMESPACES || $attributes > self::MOST_ATTRIBUTES) {
                        break;
                    }
                }
                $at += max(1, $length);
            }
            ftruncate($file, $begin + $at);
            fseek($file, 0, SEEK_END);
            fwrite($file, str_repeat(' ', self::PADDING_BYTES));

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
