<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

/** Text from tags and from files beside the audio, made fit for the database, which takes no broken UTF-8 and no NUL. */
final class OutsideText
{
    /** Null when nothing is left. */
    public static function clean(?string $text): ?string
    {
        $clean = mb_scrub($text ?? '')
            |> (static fn (string $text): ?string => preg_replace('/[^\P{Cc}\r\n\t]+/u', '', $text))
            |> strval(...)
            |> mb_trim(...);

        return $clean === '' ? null : $clean;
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
