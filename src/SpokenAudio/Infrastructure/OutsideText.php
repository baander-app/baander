<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\SpokenAudio\Domain\Service\WebAddress;
use App\SpokenAudio\Domain\ValueObject\BookFacts;

/**
 * Text from tags and from files beside the audio, made fit for the database, which takes no broken UTF-8
 * and no NUL, and cut to the length of the longest text that is kept.
 */
final class OutsideText
{
    private const string HTML = '~</?(?:a|abbr|article|b|blockquote|br|center|cite|code|dd|div|dl|dt|em|figcaption|figure|font|footer|h[1-6]|header|hr|i|iframe|img|li|main|ol|p|pre|q|s|script|section|small|span|strong|style|sub|sup|table|tbody|td|th|thead|tr|u|ul|video)(?:\s[^>]*)?/?>~i';

    /** Null when nothing is left. */
    public static function clean(?string $text): ?string
    {
        $clean = mb_scrub($text ?? '')
            |> (static fn (string $text): ?string => preg_replace('/[^\P{Cc}\r\n\t]+/u', '', $text))
            |> strval(...)
            |> mb_trim(...)
            |> (static fn (string $text): string => mb_substr($text, 0, BookFacts::DESCRIPTION_LENGTH));

        return $clean === '' ? null : $clean;
    }

    /**
     * The plain text of notes, which feeds and download programs often write in HTML.
     *
     * @return ?string null when nothing is left, or nothing but web addresses
     */
    public static function prose(?string $text): ?string
    {
        $text = self::clean($text);
        if ($text !== null && preg_match(self::HTML, $text) === 1) {
            $text = preg_replace('~<br\s*/?>|</(?:p|div|li|h\d|tr|blockquote)>~i', "\n", $text)
                |> strval(...)
                |> strip_tags(...)
                |> (static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5))
                |> self::clean(...);
        }

        return $text === null || WebAddress::isAll($text) ? null : $text;
    }

    /**
     * @param array<array-key, mixed> $texts
     *
     * @return list<string>
     */
    public static function cleanAll(array $texts): array
    {
        $strings = array_filter($texts, is_string(...));

        return array_map(self::clean(...), $strings)
            |> (static fn (array $texts): array => array_filter($texts, is_string(...)))
            |> array_values(...);
    }
}
