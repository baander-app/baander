<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Reading\Application\Port\PageSearchInterface;
use App\Reading\Domain\ValueObject\SearchedTerm;
use App\Reading\Domain\ValueObject\SearchedWords;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has no PGroonga score, common table expressions or lateral joins. Both expressions
 * are materialized, since the planner cannot tell how many pages hold a word. The texts, which are
 * stored apart from their rows, are read for the answered pages alone.
 */
#[AsAlias(PageSearchInterface::class)]
final readonly class PageSearchQuery implements PageSearchInterface
{
    private const string BEST_FIRST = 'hit.score DESC, ' . ReadingCatalogQuery::NEWEST_FIRST . ', hit.page';

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function pages(SearchedWords $words, LibraryReadScope $scope, ?PublicId $issue = null): array
    {
        if ($words->isEmpty()) {
            return ['total' => 0, 'pages' => []];
        }
        [$copies, $bestFirst, $allowed] = [IssueCopyResolver::COPIES_BEST_FIRST, self::BEST_FIRST, ReadingCatalogQuery::inScope($scope, 'issue')];
        $asked = $issue === null ? 'TRUE' : 'issue.public_id = :issue';
        $rows = $this->withIndex(
            <<<SQL
                WITH hit AS MATERIALIZED (
                    SELECT copy_id, page, pgroonga_score(tableoid, ctid) AS score
                    FROM issue_page_texts
                    WHERE text &@~ :words
                ), issue AS MATERIALIZED (
                    SELECT issue.id, issue.public_id, issue.sort_date, issue.sort_number, best.id AS copy_id
                    FROM publication_issues issue
                    CROSS JOIN LATERAL (
                        SELECT copy.id, file.id IS NOT NULL AS available
                        {$copies}
                        LIMIT 1
                    ) best
                    WHERE issue.id IN (SELECT found.issue_id FROM issue_copies found WHERE found.id IN (SELECT copy_id FROM hit))
                        AND best.available AND {$allowed} AND {$asked}
                )
                SELECT answered.public_id, answered.page, answered.total, left(content.text, :characters) AS text
                FROM (
                    SELECT issue.public_id, hit.copy_id, hit.page, count(*) OVER () AS total, row_number() OVER (ORDER BY {$bestFirst}) AS place
                    FROM hit
                    JOIN issue ON issue.copy_id = hit.copy_id
                    ORDER BY place
                    LIMIT :pages
                ) answered
                JOIN issue_page_texts content ON content.copy_id = answered.copy_id AND content.page = answered.page
                ORDER BY answered.place
                SQL,
            [
                'words' => self::groongaQuery($words),
                'libraries' => $scope->getLibraryIds(),
                'issue' => $issue?->toString(),
                'characters' => self::TEXT_LENGTH,
                'pages' => self::MAX_PAGES,
            ],
        );

        return [
            'total' => $rows[0]['total'] ?? 0,
            'pages' => array_map(
                static fn (array $row): array => ['issue' => $row['public_id'], 'page' => $row['page'], 'text' => $row['text']],
                $rows,
            ),
        ];
    }

    /**
     * Runs the query without sequential scans. The planner prefers one on a table of a few pages, where
     * the operator then compares by its own rules instead of the index's, and no page has a score. With
     * its usual threshold Groonga looks for beginnings when no page holds the whole word, so that a short
     * word would find more the fewer pages there are.
     *
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function withIndex(string $sql, array $parameters): array
    {
        return $this->connection->transactional(static function (Connection $connection) use ($sql, $parameters): array {
            $connection->executeStatement('SET LOCAL enable_seqscan = off');
            $connection->executeStatement('SET LOCAL pgroonga.match_escalation_threshold = -1');

            return $connection->fetchAllAssociative($sql, $parameters, ['libraries' => ArrayParameterType::STRING]);
        });
    }

    /**
     * In Groonga's query syntax words with a space between them all have to match. `*` finds what begins
     * with a word; the word itself stands beside it, which counts whole words twice and finds a word of
     * letters and digits, whose parts the index keeps apart. A quoted term is a phrase, whose words follow
     * one another in the index. Letters and digits need no escape, and the operator OR is in upper case.
     */
    private static function groongaQuery(SearchedWords $words): string
    {
        $anySpelling = static function (SearchedTerm $term): string {
            $terms = $term->isQuoted
                ? array_map(static fn (string $spelling): string => '"' . addcslashes($spelling, '"\\') . '"', $term->spellings)
                : [...$term->spellings, ...array_map(static fn (string $spelling): string => $spelling . '*', array_filter($term->spellings, $term->findsBeginnings(...)))];

            return '(' . implode(' OR ', $terms) . ')';
        };

        return implode(' ', array_map($anySpelling, $words->terms));
    }
}
