<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

/** Finds web addresses in texts that members read. */
final readonly class WebAddress
{
    private const string ADDRESS = '<?(?:[a-z][a-z0-9+.-]*://|www\.)\S+';

    /** Whether a text is nothing but one address or several, as download programs write that of the page into the comment. */
    public static function isAll(string $text): bool
    {
        return preg_match('~^\s*(?:' . self::ADDRESS . '\s*)+$~iuD', $text) === 1;
    }

    /** What can be a key: a long value in the query, or a long part of the path that is no name made of words. */
    private const string KEYS = '~[?&](?:[^=&/?]{1,40}=)?([^&/?]{16,})|/(?=[^/?]*\d)([a-z0-9_]{20,}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})(?=[/?.]|$)~iD';

    /**
     * A text without the address of the feed from which its file came, which can hold the key of a
     * subscriber. Its scheme does not matter, because podcast programs write `feed:` or `pcast:` too.
     *
     * @return ?string null when nothing else is left
     */
    public static function withoutFeed(?string $text, ?string $feed): ?string
    {
        $place = preg_replace('~^(?:[a-z][a-z0-9+.-]*:(?://)?)+~i', '', trim($feed ?? '')) |> strval(...) |> (static fn (string $place): string => rtrim($place, '/'));
        // Without a host the tag holds no address, and its words can stand in any text.
        if ($text === null || preg_match('~^[^\s/]+\.[^\s/]~', $place) !== 1) {
            return $text;
        }
        $left = str_ireplace([$place, htmlspecialchars($place), rawurlencode($place)], "\0", $text)
            |> (static fn (string $text): ?string => preg_replace('~(?:[a-z][a-z0-9+.-]*(?::(?://)?|%3A(?:%2F%2F)?))*\0/?~i', '', $text))
            |> strval(...);
        preg_match_all(self::KEYS, $place, $found);
        foreach (array_filter([...$found[1], ...$found[2]]) as $key) {
            // In another spelling of the address, the key stands in it all the same.
            $left = str_contains($left, $key) ? (string) preg_replace('~\S*' . preg_quote($key, '~') . '\S*~u', '', $left) : $left;
        }
        $left = mb_trim($left);

        return $left === '' ? null : $left;
    }
}
