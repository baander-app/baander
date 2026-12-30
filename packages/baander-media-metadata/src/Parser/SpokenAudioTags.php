<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Parser;

use Baander\MediaMetadata\Model\ExtractedMetadata;

/** Fills the facts of audiobooks and podcast episodes. */
final class SpokenAudioTags
{
    /**
     * Where each fact stands, the most exact place first: the names that iTunes free-form atoms, ID3 user text frames
     * and Vorbis comments share in capitals, then the atoms of MP4 and the frames of ID3.
     */
    private const array NARRATOR = ['NARRATOR', "\xA9nrt", ...self::COMPOSER];
    /** Many tools have no tag for the narrators and name them here. */
    private const array COMPOSER = ['COMPOSER', "\xA9wrt"];
    private const array SERIES = ['SERIES', "\xA9mvn", 'MVNM'];
    private const array SERIES_PLACE = ['SERIES-PART', "\xA9mvi", 'MVIN'];
    private const array SUBTITLE = ['SUBTITLE', "\xA9st3", 'TIT3'];
    private const array PUBLISHER = ['PUBLISHER', "\xA9pub", 'TPUB'];
    private const array DESCRIPTION = ['ldes', 'desc', 'TDES', 'DESCRIPTION'];
    private const array RELEASED = ['RELEASEDATE', 'TDRL', "\xA9day", 'YEAR', 'DATE'];
    private const array ASIN = ['ASIN', 'AUDIBLE_ASIN', 'CDEK'];
    private const array ISBN = ['ISBN'];
    private const array SEASON = ['SEASON', 'tvsn', 'TVSN'];
    private const array EPISODE = ['EPISODE', 'tves', 'TVES'];
    private const array FEED = ['purl', 'WFED', 'PODCASTURL'];
    private const array EPISODE_ID = ['egid', 'TGID', 'PODCASTID'];

    /** The forms of a date in tags, and what comes out of each: a time without a zone is UTC, as in ID3v2.4. */
    private const array DATES = [
        '!Y-m-d' => 'Y-m-d',
        '!Ymd' => 'Y-m-d',
        '!Y-m-d\TH' => DATE_ATOM,
        '!Y-m-d\TH:i' => DATE_ATOM,
        '!Y-m-d\TH:i:s' => DATE_ATOM,
        '!Y-m-d\TH:iP' => DATE_ATOM,
        '!Y-m-d\TH:i:sP' => DATE_ATOM,
        '!d M Y H:i O' => DATE_ATOM,
        '!d M Y H:i:s O' => DATE_ATOM,
    ];

    /** @param \Closure(string): list<string> $values every value that the file has under a name */
    public static function fill(ExtractedMetadata $metadata, \Closure $values): void
    {
        $all = static function (array $names) use ($values): array {
            foreach ($names as $name) {
                if ($values($name) !== []) {
                    return $values($name);
                }
            }

            return [];
        };
        $first = static fn (array $names): ?string => $all($names)[0] ?? null;
        $every = static fn (array $names): array => array_map($values, $names) |> (static fn (array $lists): array => array_merge(...$lists));

        $metadata->setNarrators($all(self::NARRATOR));
        $metadata->setSeries($first(self::SERIES));
        $first(self::SERIES_PLACE) |> self::place(...) |> $metadata->setSeriesPlace(...);
        $metadata->setSubtitle($first(self::SUBTITLE));
        $metadata->setPublisher($first(self::PUBLISHER));
        $metadata->setLongDescription($first(self::DESCRIPTION));
        $every(self::RELEASED) |> self::firstDate(...) |> $metadata->setReleasedAt(...);
        $metadata->setAsin($first(self::ASIN));
        $metadata->setIsbn($first(self::ISBN));
        $every(self::SEASON) |> self::firstNumber(...) |> $metadata->setSeason(...);
        $every(self::EPISODE) |> self::firstNumber(...) |> $metadata->setEpisode(...);
        $metadata->setFeedUrl($first(self::FEED));
        $metadata->setEpisodeId($first(self::EPISODE_ID));
    }

    /** `Book 02.5` and `2.5` are the place `2.5`, and `1/4` is the place `1`. */
    private static function place(?string $text): ?string
    {
        return preg_match('/\d+(?:\.\d+)?/', (string) $text, $match) === 1 ? (string) (float) $match[0] : null;
    }

    /** @param list<string> $texts */
    private static function firstNumber(array $texts): ?int
    {
        return array_find(array_map(intval(...), $texts), static fn (int $number): bool => $number > 0);
    }

    /** @param list<string> $texts */
    private static function firstDate(array $texts): ?string
    {
        foreach ($texts as $text) {
            // The day of the week adds nothing, and a wrong one would move the date.
            $date = preg_replace(['/^[a-z]{3},\s*/i', '/^(\d{4}-\d\d-\d\d) (?=\d)/', '/(:\d\d)\.\d+/'], ['', '$1T', '$1'], $text) |> strval(...) |> self::date(...);
            if ($date !== null) {
                return $date;
            }
        }

        return null;
    }

    private static function date(string $text): ?string
    {
        foreach (self::DATES as $read => $write) {
            $date = \DateTimeImmutable::createFromFormat($read, $text, new \DateTimeZone('UTC'));
            // A day that the month does not have only gives a warning.
            if ($date !== false && \DateTimeImmutable::getLastErrors() === false) {
                return $date->format($write);
            }
        }

        return null;
    }
}
