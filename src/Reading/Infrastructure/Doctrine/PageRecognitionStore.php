<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Reading\Application\DTO\PageToRecognize;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Infrastructure\Doctrine\Query\IssueCopyResolver;
use App\Reading\Infrastructure\Doctrine\Query\ReadingCatalogQuery;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\IndexedText;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** SQL because DQL has no lateral joins and no upsert. */
final readonly class PageRecognitionStore implements PageRecognitionStoreInterface
{
    /**
     * The best copies of magazines that have a page without text behind the last one that was looked at. A file that
     * a scan found changed waits for its import. Counting the texts of a copy reads its primary key alone.
     */
    private const string WAITING = <<<'SQL'
        FROM publication_issues issue
        CROSS JOIN LATERAL (
            SELECT copy.id, copy.library_id, copy.path, copy.hash, copy.page_count, copy.condition, copy.fully_read,
                file.hash AS file_hash, file.size, file.modified_at
        SQL
        . "\n" . IssueCopyResolver::COPIES_BEST_FIRST . "\n" . <<<'SQL'
            LIMIT 1
        ) best
        LEFT JOIN issue_copy_recognitions looked ON looked.copy_id = best.id
        WHERE issue.kind = 'magazine' AND best.file_hash = best.hash AND best.condition = 'readable' AND best.fully_read
            AND best.page_count - COALESCE(looked.page, 0)
                > (SELECT count(*) FROM issue_page_texts text WHERE text.copy_id = best.id AND text.page > COALESCE(looked.page, 0))
        SQL;

    private const string DUE = '(looked.retry_at IS NULL OR looked.retry_at <= clock_timestamp())';

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function next(?Uuid $copy = null): ?PageToRecognize
    {
        return ($copy === null ? null : $this->first('issue.id = (SELECT known.issue_id FROM issue_copies known WHERE known.id = :copy)', ['copy' => $copy->toString()]))
            ?? $this->first('TRUE', []);
    }

    /** @param array<string, string> $parameters */
    private function first(string $issues, array $parameters): ?PageToRecognize
    {
        [$waiting, $due, $newestFirst] = [self::WAITING, self::DUE, ReadingCatalogQuery::NEWEST_FIRST];
        $row = $this->connection->fetchAssociative(
            <<<SQL
                SELECT found.*, (
                    SELECT page.number
                    FROM generate_series(found.looked + 1, found.page_count) AS page (number)
                    WHERE NOT EXISTS (SELECT 1 FROM issue_page_texts text WHERE text.copy_id = found.id AND text.page = page.number)
                    ORDER BY page.number
                    LIMIT 1
                ) AS page
                FROM (
                    SELECT best.id, best.library_id, best.path, best.hash, best.size, best.modified_at, best.page_count, COALESCE(looked.page, 0) AS looked
                    {$waiting} AND {$due} AND {$issues}
                    ORDER BY {$newestFirst}
                    LIMIT 1
                ) found
                SQL,
            $parameters,
        );

        return $row === false ? null : new PageToRecognize(
            copyId: Uuid::fromString($row['id']),
            libraryId: Uuid::fromString($row['library_id']),
            path: $row['path'],
            hash: $row['hash'],
            size: $row['size'],
            modifiedAt: $row['modified_at'],
            page: $row['page'],
        );
    }

    #[\Override]
    public function hold(PageToRecognize $page): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM issue_copies WHERE id = :copy AND hash = :hash FOR NO KEY UPDATE',
            ['copy' => $page->copyId->toString(), 'hash' => $page->hash],
        ) !== false;
    }

    #[\Override]
    public function keep(PageToRecognize $page, string $text, array $words): void
    {
        $this->passOver($page);
        if ($text === '') {
            return;
        }
        // Two rounds that ran beside each other for a moment can have read the same page.
        $this->change(
            'INSERT INTO issue_page_texts (copy_id, page, text, searched, words) VALUES (:copy, :page, :text, :searched, :words) ON CONFLICT (copy_id, page) DO NOTHING',
            $page,
            ['page' => $page->page, 'text' => $text, 'searched' => IndexedText::ofAny($text), 'words' => array_map(
                static fn (array $word): array => [$word['text'], ...$word['box'], $word['line'], $word['block']],
                $words,
            )],
        );
        // Each page moves the time, by which PublicationLanguageStore knows that words have come.
        $this->change('UPDATE issue_copies SET has_recognized_text = TRUE, updated_at = clock_timestamp() WHERE id = :copy', $page);
    }

    #[\Override]
    public function putOff(PageToRecognize $page): void
    {
        $this->change(
            "INSERT INTO issue_copy_recognitions (copy_id, retry_at) VALUES (:copy, clock_timestamp() + interval '1 day')"
            . ' ON CONFLICT (copy_id) DO UPDATE SET retry_at = EXCLUDED.retry_at',
            $page,
        );
    }

    #[\Override]
    public function putOffPage(PageToRecognize $page, int $attempts): void
    {
        $this->putOff($page);
        $this->change('UPDATE issue_copy_recognitions SET attempts = attempts + 1 WHERE copy_id = :copy', $page);
        $tried = $this->connection->fetchOne('SELECT attempts FROM issue_copy_recognitions WHERE copy_id = :copy', ['copy' => $page->copyId->toString()]);
        if ($tried >= $attempts) {
            $this->passOver($page);
        }
    }

    #[\Override]
    public function progress(): array
    {
        [$waiting, $due] = [self::WAITING, self::DUE];

        /** @var array{waitingIssues: int, putOffIssues: int, recognizedPages: int} */
        return $this->connection->fetchAssociative(
            <<<SQL
                SELECT count(*) FILTER (WHERE due) AS "waitingIssues", count(*) FILTER (WHERE NOT due) AS "putOffIssues",
                    (SELECT count(*) FROM issue_page_texts WHERE words IS NOT NULL) AS "recognizedPages"
                FROM (SELECT {$due} AS due {$waiting}) found
                SQL,
        );
    }

    private function passOver(PageToRecognize $page): void
    {
        $this->change(
            'INSERT INTO issue_copy_recognitions (copy_id, page) VALUES (:copy, :page) ON CONFLICT (copy_id) DO UPDATE'
            . ' SET page = GREATEST(issue_copy_recognitions.page, EXCLUDED.page), attempts = 0, retry_at = NULL',
            $page,
            ['page' => $page->page],
        );
    }

    /** @param array<string, int|string|list<list<int|string>>> $values */
    private function change(string $statement, PageToRecognize $page, array $values = []): void
    {
        $this->connection->executeStatement($statement, ['copy' => $page->copyId->toString(), ...$values], ['words' => Types::JSON]);
    }
}
