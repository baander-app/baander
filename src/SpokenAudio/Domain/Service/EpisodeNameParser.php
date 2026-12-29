<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\EpisodeName;
use DateTimeImmutable;

/**
 * Splits the name of an episode's file into its title and the date, season and number that stand
 * before it. A date may also stand at the end. A day that does not exist stays in the title.
 */
final readonly class EpisodeNameParser
{
    private const string GAP = '(?:\s*[-–—:.,]+\s*|\s+)';

    /** An ISO date, also without its hyphens and with a time behind it, or a day-first date with dots. */
    private const string DATE = '(?:(?<year>(?:19|20)\d\d)(?<separator>[-. ]?)(?<month>\d\d)\k<separator>(?<day>\d\d)'
        . '|(?<day>\d\d?)\.(?<month>\d\d?)\.(?<year>(?:19|20)\d\d))(?!\d)'
        . '(?:[ T]\d{6}(?:[ ](?-i:[A-Z]{3,4}))?(?![\p{L}\p{N}]))?';

    private const string NUMBER = '(?:(?:' . NameReading::SEASON . ')[\s.]*(?<season>\d{1,4})[\s,.-]*)?'
        . '(?:(?:' . NameReading::EPISODE . ')[\s.]*\#?|\#)\s*(?<number>\d{1,5})(?![\p{L}\p{N}])';

    /** A number without a word needs a separator behind it, or it is part of a title such as "12 Lanterns". */
    private const string BARE_NUMBER = '(?!' . NameReading::YEAR . ')(?<number>\d{1,4})(?:\s+[-–—]\s+|[-–—.:]+\s*(?![\s\d])|$)';

    private const string DATE_AT_END = '~(?<=\S)(?:' . self::GAP . '|\s*[(\[])' . self::DATE . '[)\]]?$~iuDJ';

    /**
     * @param string  $name without the extension
     * @param ?string $show the show's title, which some programs write before that of the episode
     */
    public function parse(string $name, ?string $show = null): EpisodeName
    {
        $name = $rest = NameReading::readable($name);
        // Without a show the pattern matches nowhere.
        $showName = $show !== null ? preg_quote($show, '~') : '(*FAIL)';
        $leading = "~^(?:{$showName}\s+[-–—]\s+|(?:" . self::DATE . '|' . self::NUMBER . ')(?:' . self::GAP . '|$))~iuDJ';

        $date = $season = $number = null;
        while (preg_match($leading, $rest, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            if ($match['year'] !== null) {
                $day = self::day($match);
                if ($date !== null || $day === null) {
                    break;
                }
                $date = $day;
            } elseif ($match['number'] !== null) {
                if ($number !== null) {
                    break;
                }
                $season = $match['season'];
                $number = $match['number'];
            }

            $behind = substr($rest, strlen((string) $match[0]));
            if ($behind === '') {
                break;
            }
            $rest = $behind;
        }

        if ($number === null && $date === null && preg_match("~^(?:{$showName}\s+)?" . self::BARE_NUMBER . '~iuD', $rest, $match) === 1) {
            $number = $match['number'];
            $rest = substr($rest, strlen($match[0])) ?: $rest;
        }
        if ($date === null && preg_match(self::DATE_AT_END, $rest, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            $date = self::day($match);
            $rest = $date !== null ? substr($rest, 0, -strlen((string) $match[0])) : $rest;
        }

        return new EpisodeName(
            title: self::title($name, $rest),
            date: $date,
            season: $season !== null ? (int) $season : null,
            number: $number !== null ? (int) $number : null,
        );
    }

    /** @param array<array-key, ?string> $match */
    private static function day(array $match): ?DateTimeImmutable
    {
        [$year, $month, $day] = [(int) $match['year'], (int) $match['month'], (int) $match['day']];

        return checkdate($month, $day, $year) ? new DateTimeImmutable(sprintf('%d-%02d-%02dT00:00:00Z', $year, $month, $day)) : null;
    }

    /** Hyphens and dots separate the words of a title only in a name that has no spaces. */
    private static function title(string $name, string $rest): string
    {
        return str_contains($name, ' ') || preg_match('/\p{L}/u', $rest) !== 1 ? $rest : str_replace(['-', '.'], ' ', $rest);
    }
}
