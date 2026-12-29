<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\BookName;

/**
 * Splits the name of a book's folder or file into the title and what stands around it: the place in
 * the series, the year, the narrator in braces and the ASIN in brackets.
 */
final readonly class BookNameParser
{
    private const string PLACE = '(?<place>\d{1,3}(?:\.\d{1,2})?)';
    private const string PUBLISHED = '(?<year>(?:1\d|20)\d\d)';
    private const string DASH = '\s+[-–—]\s+';

    /** Audible's own ASINs start with B0; the others are ISBN-10 numbers. */
    private const string ASIN = '~\[(?<asin>B0[\dA-Z]{8}|\d{9}[\dX])\]~u';
    private const string NARRATOR = '~\{(?<narrator>[^{}]*[^{}\s][^{}]*)\}~u';
    private const string YEAR = '~[(\[]' . self::PUBLISHED . '[)\]]~u';

    /** The place in brackets, with or without the series: `[Series 2]`, `[Series, Book 2]`, `[Book 2]`. */
    private const string SERIES = '~\[(?!(?:' . NameReading::DISC . '|' . NameReading::PART . '|' . NameReading::CHAPTER . ')\b)'
        . '(?:(?<series>[^\[\]]*?\p{L}[^\[\]]*?),?\s+)??(?:(?:' . NameReading::VOLUME . ')[\s.]*)?' . self::PLACE . '\]~iu';

    private const string LEADING = '~^(?:' . self::PUBLISHED . self::DASH
        . '|(?:(?:' . NameReading::VOLUME . ')[\s.]*)?' . self::PLACE . '(?:' . self::DASH . '|\.\s+|$))~iuD';
    private const string TRAILING = '~(?<=\S)(?:' . self::DASH . '|,\s*)(?:' . NameReading::VOLUME . ')[\s.]*' . self::PLACE . '$~iuD';

    /** @param string $name without the extension of a file */
    public function parse(string $name): BookName
    {
        $name = $rest = NameReading::readable($name);

        $asin = self::take(self::ASIN, $rest)['asin'] ?? null;
        $narrator = self::take(self::NARRATOR, $rest)['narrator'] ?? null;
        $bracket = self::take(self::SERIES, $rest);
        $place = $bracket['place'] ?? null;
        $year = self::take(self::YEAR, $rest)['year'] ?? null;
        $rest = self::trimmed($rest);

        while (preg_match(self::LEADING, $rest, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            if (($match['place'] !== null ? $place : $year) !== null) {
                break;
            }
            $place ??= $match['place'];
            $year ??= $match['year'];

            $behind = substr($rest, strlen((string) $match[0]));
            if ($behind === '') {
                break;
            }
            $rest = $behind;
        }
        $place ??= self::take(self::TRAILING, $rest)['place'] ?? null;

        return new BookName(
            title: self::trimmed($rest) ?: $name,
            series: $bracket['series'] ?? null,
            place: $place !== null ? (string) (float) $place : null,
            year: $year !== null ? (int) $year : null,
            narrator: $narrator !== null ? mb_trim($narrator) : null,
            asin: $asin,
        );
    }

    /**
     * Removes the first match from the name.
     *
     * @return array<array-key, ?string> the groups of the match
     */
    private static function take(string $pattern, string &$name): array
    {
        if (preg_match($pattern, $name, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return [];
        }
        $name = (string) preg_replace($pattern, ' ', $name, 1);

        return $match;
    }

    private static function trimmed(string $name): string
    {
        return preg_replace('/\s+/u', ' ', $name) |> strval(...) |> (static fn (string $name): string => mb_trim($name, ' -–—,'));
    }
}
