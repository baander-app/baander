<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use Normalizer;

/**
 * What the readers of folder and file names share: the words that stand beside a number, in Danish,
 * English, German, Norwegian and Swedish, as alternatives of a regular expression that ignores case.
 */
final readonly class NameReading
{
    public const string DISC = 'cd|dis[ck]|skiv[ea]|plade|plate';
    public const string PART = 'part|pt|del|teil';
    public const string CHAPTER = 'chapter|chap|ch|kapitel|kapittel|kap';
    public const string TRACK = 'track|spor|spår|spur|titel';
    public const string VOLUME = 'volume|vol|book|bind|bog|bok|band|bd|buch';
    public const string SEASON = 'season|sæson|staffel|säsong|sesong|s';
    public const string EPISODE = 'episode|ep|e|folge|afsnit|avsnitt';

    /** A number that names a year and counts nothing. */
    public const string YEAR = '(?:1[89]|20)\d\d(?!\d)';

    /** A name in lower case that underscores separate is that of a file, which some programs write into tags. */
    public const string FILE_NAME = '~^[^\p{Lu}\s]*_[^\p{Lu}\s]*$~u';

    /** The name in valid UTF-8 and composed form, which the words above need; macOS writes names decomposed. */
    public static function readable(string $name): string
    {
        $composed = (string) Normalizer::normalize(mb_scrub($name));

        return preg_replace('/[\s_]+/u', ' ', $composed) |> strval(...) |> mb_trim(...);
    }

    /** The name of the last folder of a path for a title: also when it consists of spaces and underscores alone. */
    public static function folderTitle(string $folder): string
    {
        $name = self::last($folder);

        return self::readable($name) ?: mb_trim(mb_scrub($name)) ?: "\"{$name}\"";
    }

    /** The name of a file for a title: without its extension, unless nothing but spaces and underscores would be left. */
    public static function fileTitle(string $path): string
    {
        $stem = pathinfo($path, PATHINFO_FILENAME);

        return self::readable($stem) !== '' ? $stem : self::last($path) |> mb_scrub(...) |> mb_trim(...);
    }

    /** The name of the last folder of a path. */
    public static function lastFolder(string $folder): string
    {
        return self::last($folder) |> self::readable(...);
    }

    /** Orders paths folder by folder, by the value of the numbers in them and without regard to case. */
    public static function sortKey(string $path): string
    {
        $extension = strrpos($path, '.');
        if ($extension !== false && $extension > (int) strrpos($path, '/')) {
            $path[$extension] = "\1";
        }

        $padded = preg_replace_callback('/\d+/', static fn (array $number): string => self::padded($number[0]), $path);

        return strtr((string) $padded, '/', "\0") |> mb_strtolower(...);
    }

    /** The numbers of a name as text that sorts by their values. */
    public static function numbersKey(string $name): string
    {
        preg_match_all('/\d+/', $name, $numbers);

        return implode('/', array_map(self::padded(...), $numbers[0]));
    }

    private static function last(string $path): string
    {
        return strrchr("/{$path}", '/') |> strval(...) |> (static fn (string $name): string => substr($name, 1));
    }

    private static function padded(string $digits): string
    {
        return str_pad(ltrim($digits, '0'), 10, '0', STR_PAD_LEFT);
    }
}
