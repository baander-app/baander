<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\Service\PublicationTitleKey;

/**
 * Reads what a member types to find a title or an issue, such as `harbour weekly week 52` or
 * `harbour 17. december 2026`, as conditions on the rows `publication` and `issue`.
 */
final readonly class NameConditions
{
    /** A date in digits, a week or a number with its word in front, another number, or a word. */
    private const string STATEMENTS = <<<'REGEX'
        ~(?<![\p{L}\p{M}\p{N}])
        (?:
            (?<year>\d{4})-(?<month>\d\d)-(?<day>\d\d)
            | (?<day>\d\d?) (?<separator>[./-]) (?<month>\d\d?) \k<separator> (?<year>\d{4})
            | (?:uge|week|woche|kw|vecka|uke|v|w) [\s.]* (?<week>\d\d?)
            | (?:nr|no|nummer|number|issue|ausgabe|\#) [\s.]* (?<number>\d{1,9})
            | (?<count>\d{1,9}) (?:st|nd|rd|th)?
            | (?<word>[\p{L}\p{M}\p{N}'’]+)
        )
        (?![\p{L}\p{M}\p{N}])~xiuJ
        REGEX;

    /** @param array<string, int|string> $parameters */
    private function __construct(public string $sql, public array $parameters)
    {
    }

    /** Finds the titles that hold every word, whichever way one spells `ø` or `é`. */
    public static function ofTitle(string $query): self
    {
        return self::inTitle(explode(' ', new PublicationTitleKey()->of($query)), 'word');
    }

    /**
     * Finds the issues whose title, day, month, year, week and number hold every word. Null when no
     * word can name an issue, since a title alone finds the title.
     */
    public static function ofIssue(string $query): ?self
    {
        $keys = new PublicationTitleKey();
        preg_match_all(self::STATEMENTS, mb_scrub($query), $statements, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $titleWords = [];
        $conditions = [];
        $naming = [];
        $parameters = [];
        foreach ($statements as $index => $statement) {
            $name = self::nameOf($statement, 'name' . $index);
            $word = $statement['word'] ?? $statement['count'];
            if ($name === null) {
                $titleWords[] = $keys->of((string) $word);
                continue;
            }
            $naming[] = $name->sql;
            $choices = [$name->sql];
            $parameters += $name->parameters;
            if ($word !== null) {
                $inTitle = self::inTitle([$keys->of($word)], 'word' . $index . '_');
                $choices[] = $inTitle->sql;
                $parameters += $inTitle->parameters;
            }
            $conditions[] = '(' . implode(' OR ', $choices) . ')';
        }
        if ($naming === []) {
            return null;
        }
        if ($titleWords !== []) {
            $inTitle = self::inTitle($titleWords, 'title');
            $conditions[] = $inTitle->sql;
            $parameters += $inTitle->parameters;
        }

        return new self(implode(' AND ', $conditions) . ' AND (' . implode(' OR ', $naming) . ')', $parameters);
    }

    /**
     * The condition on what names an issue, or null for a word that can only stand in a title.
     *
     * @param array<array-key, string|null> $statement
     */
    private static function nameOf(array $statement, string $parameter): ?self
    {
        $value = "CAST(:{$parameter} AS integer)";
        if ($statement['day'] !== null) {
            $date = [(int) $statement['year'], (int) $statement['month'], (int) $statement['day']];

            return checkdate($date[1], $date[2], $date[0])
                ? new self(
                    "(issue.date_precision = 'day' AND issue.issue_date = CAST(:{$parameter} AS date))",
                    [$parameter => vsprintf('%04d-%02d-%02d', $date)],
                )
                : new self('FALSE', []);
        }
        if ($statement['week'] !== null) {
            return new self("issue.week = {$value}", [$parameter => $statement['week']]);
        }
        if ($statement['number'] !== null) {
            return new self("issue.number = {$value}", [$parameter => $statement['number']]);
        }
        if ($statement['count'] !== null) {
            return new self(
                <<<SQL
                    ({$value} IN (issue.number, issue.week, issue.year, extract(year FROM issue.issue_date))
                        OR (issue.date_precision = 'day' AND extract(day FROM issue.issue_date) = {$value}))
                    SQL,
                [$parameter => $statement['count']],
            );
        }
        $month = IssueNameParser::monthBeginningWith((string) $statement['word']);

        return $month === null ? null : new self("extract(month FROM issue.issue_date) = {$value}", [$parameter => $month]);
    }

    /**
     * Folds the title as PublicationTitleKey does, except that it keeps its separators, and once for
     * all words.
     *
     * @param non-empty-list<string> $words folded by PublicationTitleKey
     */
    private static function inTitle(array $words, string $parameter): self
    {
        $title = 'lower(publication.title)';
        foreach (PublicationTitleKey::TRANSCRIPTIONS as $letter => $transcription) {
            $title = "replace({$title}, '{$letter}', '{$transcription}')";
        }
        $names = array_map(static fn (int $index): string => $parameter . $index, array_keys($words));
        $patterns = array_map(static fn (string $word): string => '%' . addcslashes($word, '%_\\') . '%', $words);

        return new self(
            "regexp_replace(normalize({$title}, NFD), '[''’\\u0300-\\u036f]', '', 'g') LIKE ALL (ARRAY[:" . implode(', :', $names) . '])',
            array_combine($names, $patterns),
        );
    }
}
