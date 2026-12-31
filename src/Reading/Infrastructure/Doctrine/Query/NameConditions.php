<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\Service\PublicationTitleKey;

/**
 * Reads what a member types to find a title or an issue, such as `harbour weekly week 52`,
 * `harbour 17. december 2026` or the story of a comic, as conditions on the rows `publication` and `issue`.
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
        $patterns = [];
        foreach (explode(' ', new PublicationTitleKey()->of($query)) as $index => $word) {
            $patterns['word' . $index] = self::pattern($word);
        }

        return new self(self::folded('publication.title') . ' LIKE ' . self::all($patterns), $patterns);
    }

    /**
     * Finds the issues whose title, story, day, month, year, week and number hold every word, and not the
     * title alone, since that finds the title. Null for a query without words.
     *
     * Each title is folded once and not for each of its issues.
     */
    public static function ofIssue(string $query): ?self
    {
        $keys = new PublicationTitleKey();
        preg_match_all(self::STATEMENTS, mb_scrub($query), $statements, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $conditions = [];
        $naming = [];
        $patterns = [];
        $parameters = [];
        foreach ($statements as $index => $statement) {
            $choices = [];
            $name = self::nameOf($statement, 'name' . $index);
            if ($name !== null) {
                $choices[] = $naming[] = $name->sql;
                $parameters += $name->parameters;
            }
            $word = $statement['word'] ?? $statement['count'];
            if ($word !== null) {
                $patterns['word' . $index] = $keys->of($word) |> self::pattern(...);
                array_push($choices, "title.words LIKE :word{$index}", "story.words LIKE :word{$index}");
            }
            $conditions[] = '(' . implode(' OR ', $choices) . ')';
        }
        if ($conditions === []) {
            return null;
        }
        if ($patterns !== []) {
            $naming[] = 'NOT title.words LIKE ' . self::all($patterns);
        }
        $conditions[] = '(' . implode(' OR ', $naming) . ')';
        [$title, $story, $where] = [self::folded('publication.title'), self::folded('issue.name'), implode(' AND ', $conditions)];

        return new self(
            <<<SQL
                issue.id IN (
                    SELECT issue.id
                    FROM (SELECT publication.id, {$title} AS words FROM publications publication OFFSET 0) title
                    JOIN publication_issues issue ON issue.publication_id = title.id
                    CROSS JOIN LATERAL (SELECT {$story} AS words OFFSET 0) story
                    WHERE {$where}
                )
                SQL,
            $parameters + $patterns,
        );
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

    /** Folds a column as PublicationTitleKey does, except that it keeps the separators. */
    private static function folded(string $column): string
    {
        $text = "lower({$column})";
        foreach (PublicationTitleKey::TRANSCRIPTIONS as $letter => $transcription) {
            $text = "replace({$text}, '{$letter}', '{$transcription}')";
        }

        return "regexp_replace(normalize({$text}, NFD), '[''’\\u0300-\\u036f]', '', 'g')";
    }

    /** @param string $word folded by PublicationTitleKey */
    private static function pattern(string $word): string
    {
        return '%' . addcslashes($word, '%_\\') . '%';
    }

    /** @param non-empty-array<string, string> $patterns by parameter */
    private static function all(array $patterns): string
    {
        return 'ALL (ARRAY[:' . implode(', :', array_keys($patterns)) . '])';
    }
}
