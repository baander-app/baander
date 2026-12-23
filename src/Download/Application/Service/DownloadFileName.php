<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Dto\VideoTitle;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\String\UnicodeString;

/**
 * The name a transferred file is saved under: `Title (Year).ext` for a movie and its extras,
 * `Series - S01E02 - Episode.ext` for an episode and `Series - Trailer.ext` for a series' extra. The
 * UTF-8 name replaces the path separators; the fallback for clients that read only `filename` is its
 * ASCII transliteration without `%` or control characters, which Content-Disposition's `filename`
 * cannot carry.
 */
final class DownloadFileName
{
    /** The extension of every converted file; an Original keeps its source's. */
    public const string CONVERTED_EXTENSION = 'mp4';

    /** @return array{string, string} the UTF-8 name and its ASCII fallback, after the download without a title */
    public static function of(?VideoTitle $title, string $extension, PublicId $download): array
    {
        $suffix = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?? '';
        $suffix = $suffix === '' ? '' : '.' . $suffix;
        $fallback = 'Download ' . $download->toString();
        $name = self::clean(self::stem($title)) ?: $fallback;
        $ascii = new UnicodeString($name)->ascii()->toString()
            |> (static fn (string $transliterated): string => preg_replace('/[^\x20-\x7e]|%/', '', $transliterated) ?? '')
            |> self::clean(...);

        return [$name . $suffix, ($ascii ?: $fallback) . $suffix];
    }

    private static function stem(?VideoTitle $title): string
    {
        if ($title === null) {
            return '';
        }
        if ($title->series !== null) {
            $episode = $title->seasonNumber !== null && $title->episodeNumber !== null
                ? sprintf('S%02dE%02d', $title->seasonNumber, $title->episodeNumber)
                : null;

            return implode(' - ', array_filter([$title->series, $episode, $title->title], static fn (?string $part): bool => $part !== null && $part !== ''));
        }

        return $title->year === null ? $title->title : sprintf('%s (%d)', $title->title, $title->year);
    }

    private static function clean(string $name): string
    {
        $name = str_replace(['/', '\\'], '-', $name);
        $name = preg_replace('/\p{Cc}+/u', '', $name) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $name) ?? '', " .");
    }
}
