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
        $left = str_ireplace([$place, htmlspecialchars($place)], "\0", $text)
            |> (static fn (string $text): ?string => preg_replace('~(?:[a-z][a-z0-9+.-]*:(?://)?)*\0/?~i', '', $text))
            |> strval(...)
            |> mb_trim(...);

        return $left === '' ? null : $left;
    }
}
