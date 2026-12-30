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
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\BookField;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has neither LIKE ALL over a list nor UNION.
 *
 * @phpstan-import-type BookRow from AudiobookRows
 */
#[AsAlias(AudiobookCatalogReadInterface::class)]
final readonly class AudiobookCatalogQuery implements AudiobookCatalogReadInterface
{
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
        private BookTimelineQuery $timelines,
    ) {}

    #[\Override]
    public function books(SearchOptions $options, ?PublicId $library = null): SearchResult
    {
        [$named, $parameters] = AudiobookRows::named('book.search_key', $options->getQuery());
        $parameters['library'] = $library?->toString();
        $where = ' WHERE (CAST(:library AS text) IS NULL OR library.public_id = :library)'
            . ' AND ' . $named . ' AND ' . AudiobookRows::PRESENT;
        /** @var list<BookRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . AudiobookRows::COLUMNS . ', TRUE AS available ' . AudiobookRows::BOOKS . $where . ' ORDER BY book.title, book.id LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(
            array_map(AudiobookRows::summary(...), $rows),
            (int) $this->connection->fetchOne('SELECT count(*) ' . AudiobookRows::BOOKS . $where, $parameters),
        );
    }

    #[\Override]
    public function book(PublicId $id): ?AudiobookDetail
    {
        /** @var (BookRow&array{locked_fields: string})|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT ' . AudiobookRows::COLUMNS . ', ' . AudiobookRows::DETAIL_COLUMNS . ', ' . AudiobookRows::PRESENT . ' AS available ' . AudiobookRows::BOOKS . ' WHERE book.public_id = :id',
            ['id' => $id->toString()],
        );
        if ($row === false) {
            return null;
        }
        /** @var list<array{id: string, public_id: string, relative_path: string, size: int, length_ms: int, position: ?int, condition: string, title: ?string, available: bool}> $files */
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
            summary: AudiobookRows::summary($row),
            chapters: $this->timelines->chapters(array_filter($files, static fn (array $file): bool => $file['position'] !== null) |> array_values(...)),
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
            'WITH reviewed AS (' . self::REVIEWED . ') SELECT ' . AudiobookRows::COLUMNS . ', TRUE AS available, reviewed.file_public_id, reviewed.relative_path, reviewed.reason '
            . AudiobookRows::BOOKS . ' JOIN reviewed ON reviewed.book_id = book.id ORDER BY book.title, reviewed.relative_path, reviewed.reason LIMIT :limit OFFSET :offset',
            ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(
            array_map(static function (array $row): AudiobookReview {
                /** @var BookRow&array{file_public_id: ?string, relative_path: string, reason: string} $row */
                return new AudiobookReview(AudiobookRows::summary($row), $row['file_public_id'], $row['relative_path'], AudiobookReviewReason::from($row['reason']));
            }, $rows),
            (int) $this->connection->fetchOne('SELECT count(*) FROM (' . self::REVIEWED . ') reviewed'),
        );
    }
}
