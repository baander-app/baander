<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Query;

use App\Books\Application\Exception\WordsTooCommonException;
use App\Books\Application\Port\PassageSearchInterface;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\SearchedWords;
use App\Shared\Infrastructure\Doctrine\WordIndex;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has no PGroonga score, common table expressions, window functions or lateral joins. The expressions are
 * materialized, since the planner cannot tell how many passages hold a word.
 */
#[AsAlias(PassageSearchInterface::class)]
final readonly class PassageSearchQuery implements PassageSearchInterface
{
    /** @param int $most how many passages can hold the words */
    public function __construct(private Connection $connection, private int $most = self::MOST_PASSAGES)
    {
    }

    #[\Override]
    public function books(SearchedWords $words, SearchOptions $options, LibraryReadScope $scope): array
    {
        if ($words->isEmpty()) {
            return ['total' => 0, 'books' => []];
        }
        [$files, $allowed] = [BookFileResolver::FILES_BEST_FIRST, BookCatalogQuery::inScope($scope)];
        $rows = WordIndex::rows(
            $this->connection,
            <<<SQL
                WITH hit AS MATERIALIZED (
                    SELECT file_id, section, start_index, end_index, pgroonga_score(tableoid, ctid) AS score
                    FROM book_passages
                    WHERE text &@~ :words
                    LIMIT :most + 1
                ), hits AS MATERIALIZED (
                    SELECT count(*) AS count FROM hit
                ), found AS MATERIALIZED (
                    SELECT file_id, count(*) AS passages, max(score) AS score
                    FROM hit
                    WHERE (SELECT count FROM hits) <= :most
                    GROUP BY file_id
                ), answered AS MATERIALIZED (
                    SELECT book.public_id, best.id AS file_id, found.passages, count(*) OVER () AS total,
                        row_number() OVER (ORDER BY found.passages DESC, found.score DESC, book.title, book.id) AS place
                    FROM found
                    JOIN book_files file ON file.id = found.file_id
                    JOIN books book ON book.id = file.book_id
                    CROSS JOIN LATERAL (
                        SELECT file.id, known.id IS NOT NULL AS available
                        {$files}
                        LIMIT 1
                    ) best
                    WHERE best.id = found.file_id AND best.available AND {$allowed}
                    ORDER BY place
                    LIMIT :limit OFFSET :offset
                ), passage AS (
                    SELECT answered.*, hit.section, hit.start_index, hit.end_index,
                        row_number() OVER (PARTITION BY hit.file_id ORDER BY hit.score DESC, hit.section, hit.start_index) AS rank
                    FROM answered
                    JOIN hit USING (file_id)
                )
                SELECT hits.count AS hits, public_id, passages, total, section, start_index, end_index
                FROM hits
                LEFT JOIN passage ON rank <= :best
                ORDER BY place, section, start_index
                SQL,
            [
                'words' => WordIndex::query($words, isIndexedText: true),
                'libraries' => $scope->getLibraryIds(),
                'limit' => $options->getLimit(),
                'offset' => $options->getOffset(),
                'best' => self::BEST_PASSAGES,
                'most' => $this->most,
            ],
            ['libraries' => ArrayParameterType::STRING, 'most' => ParameterType::INTEGER],
        );
        if ($rows[0]['hits'] > $this->most) {
            throw new WordsTooCommonException();
        }
        $books = [];
        foreach ($rows[0]['public_id'] === null ? [] : $rows as $row) {
            $books[$row['public_id']] ??= ['book' => $row['public_id'], 'passages' => $row['passages'], 'best' => []];
            $books[$row['public_id']]['best'][] = ['section' => $row['section'], 'start' => $row['start_index'], 'end' => $row['end_index']];
        }

        return ['total' => $rows[0]['total'] ?? 0, 'books' => array_values($books)];
    }
}
