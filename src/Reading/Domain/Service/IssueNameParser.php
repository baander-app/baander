<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\ParsedIssueName;
use InvalidArgumentException;
use Normalizer;

/**
 * Splits the file name of a magazine or newspaper into its title and its issue.
 *
 * The issue is the last run of statements in the name, such as a number followed by a date. The
 * title is what stands before the run, and what follows it is dropped. A run that states something
 * impossible, such as 31 February or week 54, leaves the whole name unread, so that the title still
 * shows what was not understood.
 *
 * @phpstan-type Statement array{
 *     offset: int, day: ?int, month: ?int, lastMonth: ?int, dateYear: ?int, lastYear: ?int,
 *     week: ?int, number: ?int, year: ?int,
 * }
 */
final readonly class IssueNameParser
{
    private const array MONTH_NAMES = [
        1 => ['januar', 'january', 'januari', 'jan'],
        2 => ['februar', 'february', 'februari', 'feb'],
        3 => ['marts', 'march', 'märz', 'maerz', 'mars', 'mar', 'mär', 'mrz'],
        4 => ['april', 'apr'],
        5 => ['maj', 'may', 'mai'],
        6 => ['juni', 'june', 'jun'],
        7 => ['juli', 'july', 'jul'],
        8 => ['august', 'augusti', 'aug'],
        9 => ['september', 'sept', 'sep'],
        10 => ['oktober', 'october', 'okt', 'oct'],
        11 => ['november', 'nov'],
        12 => ['december', 'dezember', 'desember', 'dec', 'dez', 'des'],
    ];

    private const int SHORTEST_MONTH_NAME = 3;

    /**
     * One statement of an issue. The upper-case groups are the vocabulary. The lookaheads call
     * `date` and `count` as subroutines, which discards what these capture there. What reads like a
     * year after `issue` is one, as in "Summer Issue 2026", unless another year follows.
     */
    private const string STATEMENT = <<<'REGEX'
        ~(?(DEFINE)
            (?<END>    (?![\p{L}\p{N}]) )
            (?<GAP>    [\s._,()[\]–—-]+ )
            (?<LINK>   [\s._,&+–—-]+ )
            (?<YEAR>   (?:1[89]|20)\d\d (?&END) )
            (?<MONTH>  (?:0?[1-9]|1[0-2]) (?&END) )
            (?<DAY>    (?:0?[1-9]|[12]\d|3[01]) (?:st|nd|rd|th)? (?&END) )
            (?<NAME>   (?:MONTH_NAMES) (?&END) )
            (?<OWNYEAR> (?&GAP) (?!(?&date)) (?&YEAR) )
            (?<UNTIL>  (?&LINK) (?!(?&date)) (?!(?&YEAR)) \d{1,6} (?&END) )
        )
        (?<![\p{L}\p{N}])
        (?:
            (?<date>
                (?<dateYear>(?&YEAR)) (?<sep>(?&GAP)) (?<month>(?&MONTH)) \k<sep> (?<day>(?&DAY))
                | (?<day>(?&DAY)) (?<sep>(?&GAP)) (?<month>(?&MONTH)) \k<sep> (?<dateYear>(?&YEAR))
                | (?<day>(?&DAY))
                    (?: (?&GAP) (?<month>(?&NAME)) (?&LINK) (?&DAY) | [&+–—-] (?&DAY) )?
                    (?&GAP) (?<lastMonth>(?&NAME)) (?&GAP) (?<dateYear>(?&YEAR))
                | (?<month>(?&NAME)) (?&GAP) (?<day>(?&DAY))
                    (?: (?&LINK) (?: (?<lastMonth>(?&NAME)) (?&GAP) )? (?&DAY) )?
                    (?&GAP) (?<dateYear>(?&YEAR))
            )
            | (?<month>(?&NAME)) (?: (?&LINK) (?<lastMonth>(?&NAME)) )?
                (?&GAP) (?<dateYear>(?&YEAR)) (?: (?&LINK) (?<lastYear>(?&YEAR)) )?
            | (?<year>(?&YEAR)) (?: [–—-] (?&YEAR) )? (?= (?&GAP) (?&count) (?!(?&OWNYEAR)) )
            | (?<count>
                (?:uge|week|woche|kw|vecka|uke|w) (?&GAP)? (?!(?&date)) (?<week>\d{1,2}) (?&END) (?&UNTIL)?+
                | (?: (?:nr|no|nummer|(?:issue|ausgabe) (?!(?&GAP)? (?&YEAR) (?!(?&OWNYEAR)))) (?&GAP)? \#? | \# ) \s* (?<number>\d{1,6}) (?&END) (?&UNTIL)?+
            )
            (?: (?&GAP) (?!(?&date)) (?<year>(?&YEAR)) (?: (?&LINK) (?!(?&date)) (?&YEAR) )? )?
        )~xiuJ
        REGEX;

    private const string GAP_ONLY = '~^[\s._,()[\]–—-]*$~uD';

    /** A release group is recognized only by the format in front of its hyphen. */
    private const string SUPPLIER_TAGS = <<<'REGEX'
        ~(?: [\s._,()[\]-]+ (?:
            danish|dansk|english|engelsk|german|deutsch|swedish|svensk|norwegian|norsk|nordic
            |web|webrip|retail|true|hybrid|magazine
            |(?:web-?dl|pdf|epub|e-?book) (?:-[\p{L}\p{N}]+ (?=[\s)\]]*$))?
        ) )+ [\s)\]]*$~xiuD
        REGEX;

    private string $statement;

    public function __construct()
    {
        $monthNames = implode('|', array_merge(...self::MONTH_NAMES));
        $this->statement = str_replace('MONTH_NAMES', $monthNames, self::STATEMENT);
    }

    /** @param string $fileName the name without its folders, with or without the extension `.pdf` */
    public function parse(string $fileName): ParsedIssueName
    {
        $stem = (string) preg_replace('/(?<=.)\.pdf$/iDs', '', mb_scrub($fileName));
        // The month names are in composed form; macOS writes names decomposed.
        $name = (string) Normalizer::normalize($stem);

        $run = $this->lastRunOfStatements($name);
        if ($run !== []) {
            $title = self::title($name, substr($name, 0, $run[0]['offset']));
            $designation = self::designation($run);
            if ($title !== '' && $designation !== null) {
                return new ParsedIssueName($title, $designation);
            }
        }

        $title = self::title($name, (string) preg_replace(self::SUPPLIER_TAGS, '', $name));

        // A name of separators alone is its own title, and one of spaces alone is called by its extension.
        $title = array_find([$title, mb_trim($name)], static fn (string $name): bool => $name !== '') ?? mb_trim($fileName);

        return new ParsedIssueName($title, new IssueDesignation());
    }

    /**
     * The last statements of the name that only separators keep apart.
     *
     * @return list<Statement>
     */
    private function lastRunOfStatements(string $name): array
    {
        preg_match_all($this->statement, $name, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        $run = [];
        $end = 0;
        foreach ($matches as $match) {
            [$text, $offset] = $match[0];
            if (preg_match(self::GAP_ONLY, substr($name, $end, $offset - $end)) !== 1) {
                $run = [];
            }
            $end = $offset + strlen((string) $text);
            $run[] = [
                'offset' => $offset,
                'day' => self::number($match['day'][0]),
                'month' => self::monthNumber($match['month'][0]),
                'lastMonth' => self::monthNumber($match['lastMonth'][0]),
                'dateYear' => self::number($match['dateYear'][0]),
                'lastYear' => self::number($match['lastYear'][0]),
                'week' => self::number($match['week'][0]),
                'number' => self::number($match['number'][0]),
                'year' => self::number($match['year'][0]),
            ];
        }

        return $run;
    }

    /**
     * The first date, week, number and year of the run; null when one of them does not exist.
     *
     * @param non-empty-list<Statement> $run
     */
    private static function designation(array $run): ?IssueDesignation
    {
        try {
            $date = $week = $number = $year = null;
            foreach ($run as $statement) {
                $date ??= self::date($statement);
                $week ??= $statement['week'];
                $number ??= $statement['number'];
                $year ??= $statement['year'];
            }
            if ($week !== null && $date !== null) {
                $year ??= self::weekYear($week, $date);
            }

            return new IssueDesignation($date, $week, $number, $year);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @param Statement $statement */
    private static function date(array $statement): ?IssueDate
    {
        $year = $statement['dateYear'];
        $month = $statement['month'] ?? $statement['lastMonth'];
        if ($year === null || $month === null) {
            return null;
        }

        // In "28 December - 3 January 2027" the year is that of the last month.
        if ($statement['lastYear'] === null && $month > ($statement['lastMonth'] ?? $month)) {
            --$year;
        }

        return $statement['day'] !== null
            ? IssueDate::day($year, $month, $statement['day'])
            : IssueDate::month($year, $month);
    }

    /** The ISO week year of a week that a name gives beside a date, where the date alone states a year. */
    private static function weekYear(int $week, IssueDate $date): int
    {
        $year = (int) $date->firstDay->format('Y');
        $month = (int) $date->firstDay->format('n');

        return match (true) {
            $month === 12 && $week <= 4 => $year + 1,
            $month === 1 && $week >= 49 => $year - 1,
            default => $year,
        };
    }

    /** Hyphens separate the words of a title only in a name that has no other separator. */
    private static function title(string $name, string $part): string
    {
        $separators = preg_match('/[\s._]/', $name) === 1 ? '/[\s._]+/u' : '/[\s._–—-]+/u';
        $words = (string) preg_replace($separators, ' ', $part);

        return mb_ltrim(mb_rtrim($words, ' ,([–—-'), ' –—-');
    }

    /** The month that a word names or begins to name, in any of the languages the names are read in. */
    public static function monthBeginningWith(string $word): ?int
    {
        $word = mb_strtolower($word);

        return mb_strlen($word) < self::SHORTEST_MONTH_NAME ? null : array_find_key(
            self::MONTH_NAMES,
            static fn (array $names): bool => array_any($names, static fn (string $name): bool => str_starts_with($name, $word)),
        );
    }

    private static function monthNumber(?string $text): ?int
    {
        return $text === null || ctype_digit($text)
            ? self::number($text)
            : array_find_key(
                self::MONTH_NAMES,
                static fn (array $names): bool => in_array(mb_strtolower($text), $names, true),
            );
    }

    private static function number(?string $digits): ?int
    {
        return $digits !== null ? (int) $digits : null;
    }
}
