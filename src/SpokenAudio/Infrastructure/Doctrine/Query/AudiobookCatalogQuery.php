<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use App\SpokenAudio\Application\Query\AudiobookDetail;
use App\SpokenAudio\Application\Query\AudiobookFileDetail;
use App\SpokenAudio\Application\Query\AudiobookReview;
use App\SpokenAudio\Application\Query\AudiobookReviewReason;
use App\SpokenAudio\Application\Query\AudiobookSummary;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookChapters;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookField;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\PlayedFile;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has neither ILIKE ALL over a list nor UNION.
 *
 * @phpstan-type BookRow array{
 *     id: string, public_id: string, library_public_id: string, title: string, subtitle: ?string, authors: string, narrators: string,
 *     series: ?string, series_place: ?string, published_year: ?int, publisher: ?string, description: ?string, asin: ?string, isbn: ?string,
 *     locked_fields: string, length_ms: int, cover_public_id: ?string, available: bool, ...
 * }
 */
#[AsAlias(AudiobookCatalogReadInterface::class)]
final readonly class AudiobookCatalogQuery implements AudiobookCatalogReadInterface
{
    /** Whether a file of the row `book` is there. */
    private const string PRESENT = <<<'SQL'
        EXISTS (
            SELECT 1
            FROM audiobook_files file
            JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
            WHERE file.book_id = book.id
        )
        SQL;

    private const string BOOK_COLUMNS = <<<'SQL'
        book.id, book.public_id, library.public_id AS library_public_id, book.title, book.subtitle, book.authors, book.narrators,
        book.series, book.series_place, book.published_year, book.publisher, book.description, book.asin, book.isbn,
        book.locked_fields, book.length_ms, cover.public_id AS cover_public_id
        SQL;

    private const string BOOKS = <<<'SQL'
        FROM audiobooks book
        JOIN libraries library ON library.id = book.library_id
        LEFT JOIN images cover ON cover.id = book.cover_image_id
        SQL;

    private const string REVIEWED = <<<'SQL'
        SELECT file.book_id, file.public_id AS file_public_id, file.relative_path, file.condition AS reason
        FROM audiobook_files file
        JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
        WHERE file.condition <> 'readable'
        UNION ALL
        SELECT file.book_id, NULL, min(file.relative_path), 'no_author'
        FROM audiobook_files file
        JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
        JOIN audiobooks book ON book.id = file.book_id
        WHERE book.authors = '[]' AND NOT book.locked_fields @> '["authors"]'
        GROUP BY file.book_id
        SQL;

    public function __construct(
        private Connection $connection,
        private AudiobookRepositoryInterface $books,
        private BookChapters $chapters,
    ) {}

    #[\Override]
    public function books(SearchOptions $options, ?PublicId $library = null): SearchResult
    {
        $query = $options->getQuery();
        $words = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $patterns = array_map(static fn (string $word): string => '%' . addcslashes($word, '\\%_') . '%', $words);
        $parameters = ['library' => $library?->toString(), 'words' => json_encode($patterns, JSON_THROW_ON_ERROR)];
        $where = ' WHERE (CAST(:library AS text) IS NULL OR library.public_id = :library)'
            . " AND concat_ws(' ', book.title, book.series, book.authors, book.narrators) ILIKE ALL (ARRAY(SELECT jsonb_array_elements_text(CAST(:words AS jsonb))))"
            . ' AND ' . self::PRESENT;
        /** @var list<BookRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::BOOK_COLUMNS . ', TRUE AS available ' . self::BOOKS . $where . ' ORDER BY book.title, book.id LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(
            array_map(self::summary(...), $rows),
            (int) $this->connection->fetchOne('SELECT count(*) ' . self::BOOKS . $where, $parameters),
        );
    }

    #[\Override]
    public function book(PublicId $id): ?AudiobookDetail
    {
        /** @var BookRow|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::BOOK_COLUMNS . ', ' . self::PRESENT . ' AS available ' . self::BOOKS . ' WHERE book.public_id = :id',
            ['id' => $id->toString()],
        );
        if ($row === false) {
            return null;
        }
        $files = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT file.id, file.public_id, file.relative_path, file.size, file.length_ms, file.position, file.condition,
                    file.tags ->> 'title' AS title, known.id IS NOT NULL AS available
                FROM audiobook_files file
                LEFT JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
                WHERE file.book_id = :book
                ORDER BY file.position NULLS LAST, file.relative_path
                SQL,
            ['book' => $row['id']],
        );

        return new AudiobookDetail(
            summary: self::summary($row),
            chapters: $this->chaptersOf(array_filter($files, static fn (array $file): bool => $file['position'] !== null) |> array_values(...)),
            files: array_map(static fn (array $file): AudiobookFileDetail => new AudiobookFileDetail(
                publicId: $file['public_id'],
                path: $file['relative_path'],
                size: $file['size'],
                length: $file['length_ms'],
                position: $file['position'],
                condition: AudioCondition::from($file['condition']),
                available: $file['available'],
            ), $files),
            corrected: array_map(BookField::from(...), json_decode($row['locked_fields'], true, flags: JSON_THROW_ON_ERROR)),
        );
    }

    #[\Override]
    public function reviews(SearchOptions $options): SearchResult
    {
        $rows = $this->connection->fetchAllAssociative(
            'WITH reviewed AS (' . self::REVIEWED . ') SELECT ' . self::BOOK_COLUMNS . ', TRUE AS available, reviewed.file_public_id, reviewed.relative_path, reviewed.reason '
            . self::BOOKS . ' JOIN reviewed ON reviewed.book_id = book.id ORDER BY book.title, reviewed.relative_path, reviewed.reason LIMIT :limit OFFSET :offset',
            ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(
            array_map(static function (array $row): AudiobookReview {
                /** @var BookRow&array{file_public_id: ?string, relative_path: string, reason: string} $row */
                return new AudiobookReview(self::summary($row), $row['file_public_id'], $row['relative_path'], AudiobookReviewReason::from($row['reason']));
            }, $rows),
            (int) $this->connection->fetchOne('SELECT count(*) FROM (' . self::REVIEWED . ') reviewed'),
        );
    }

    /**
     * @param list<array<string, mixed>> $files in playing order
     *
     * @return list<Chapter>
     */
    private function chaptersOf(array $files): array
    {
        $lists = $this->books->findChapters(array_column($files, 'id'));

        return array_map(static fn (array $file): PlayedFile => new PlayedFile(
            $file['length_ms'],
            $file['title'],
            pathinfo($file['relative_path'], PATHINFO_FILENAME),
            $lists[$file['id']] ?? [],
        ), $files) |> $this->chapters->of(...);
    }

    /** @param BookRow $row */
    private static function summary(array $row): AudiobookSummary
    {
        return new AudiobookSummary(
            publicId: $row['public_id'],
            libraryPublicId: $row['library_public_id'],
            facts: new BookFacts(
                title: $row['title'],
                subtitle: $row['subtitle'],
                authors: json_decode($row['authors'], true, flags: JSON_THROW_ON_ERROR),
                narrators: json_decode($row['narrators'], true, flags: JSON_THROW_ON_ERROR),
                series: $row['series'],
                place: $row['series_place'],
                year: $row['published_year'],
                publisher: $row['publisher'],
                description: $row['description'],
                asin: $row['asin'],
                isbn: $row['isbn'],
            ),
            length: $row['length_ms'],
            coverPublicId: $row['cover_public_id'],
            available: $row['available'],
        );
    }
}
