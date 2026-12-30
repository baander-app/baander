<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\SpokenAudio\Application\Query\AudiobookSummary;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\Service\NameKey;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use DateTimeImmutable;

/**
 * The SQL and the rows that the queries for administrators and for members share.
 *
 * @phpstan-type BookRow array{
 *     id: string, public_id: string, library_public_id: string, title: string, subtitle: ?string, authors: string, narrators: string,
 *     series: ?string, series_place: ?string, published_year: ?int, length_ms: int, cover_public_id: ?string, available: bool,
 *     publisher?: ?string, description?: ?string, asin?: ?string, isbn?: ?string, ...
 * }
 * @phpstan-type ListeningRow array{
 *     place_file: ?string, offset_ms: ?int, time_ms: ?int, observed_at: ?string, finished_at: ?string, speed: ?int, ...
 * }
 */
final readonly class AudiobookRows
{
    /** Whether a file of the row `book` is there. Administrators see such a book, also when nothing of it plays. */
    public const string PRESENT = <<<'SQL'
        EXISTS (
            SELECT 1
            FROM audiobook_files file
            JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
            WHERE file.book_id = book.id
        )
        SQL;

    /** Whether a file of the row `book` is there and plays. */
    public const string PLAYABLE = <<<'SQL'
        EXISTS (
            SELECT 1
            FROM audiobook_files file
            JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
            WHERE file.book_id = book.id AND file.position IS NOT NULL
        )
        SQL;

    /** What a list shows. */
    public const string COLUMNS = <<<'SQL'
        book.id, book.public_id, library.public_id AS library_public_id, book.title, book.subtitle, book.authors, book.narrators,
        book.series, book.series_place, book.published_year,
        book.length_ms, cover.public_id AS cover_public_id
        SQL;

    /** What the answer about one book adds. A description can be long. */
    public const string DETAIL_COLUMNS = 'book.publisher, book.description, book.asin, book.isbn, book.locked_fields';

    public const string BOOKS = <<<'SQL'
        FROM audiobooks book
        JOIN libraries library ON library.id = book.library_id
        LEFT JOIN images cover ON cover.id = book.cover_image_id
        SQL;

    public const string LISTENING_COLUMNS = 'place_file.public_id AS place_file, listening.offset_ms, listening.time_ms, listening.observed_at, listening.finished_at, listening.speed';

    /**
     * The condition that a folded key holds every word of a query. A query without words is no condition:
     * the planner expects one to pass few rows, and would sort them instead of reading the index on the title.
     *
     * @return array{string, array{words?: string}} the parameter is a list of patterns
     */
    public static function named(string $key, string $query): array
    {
        if (trim($query) === '') {
            return ['TRUE', []];
        }
        $patterns = array_map(static fn (string $word): string => '%' . addcslashes($word, '\\%_') . '%', explode(' ', NameKey::words($query)));

        return ["{$key} LIKE ALL (ARRAY(SELECT jsonb_array_elements_text(CAST(:words AS jsonb))))", ['words' => json_encode($patterns, JSON_THROW_ON_ERROR)]];
    }

    /** @param BookRow $row */
    public static function summary(array $row, ?int $length = null): AudiobookSummary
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
                publisher: $row['publisher'] ?? null,
                description: $row['description'] ?? null,
                asin: $row['asin'] ?? null,
                isbn: $row['isbn'] ?? null,
            ),
            length: $length ?? $row['length_ms'],
            coverPublicId: $row['cover_public_id'],
            available: $row['available'],
        );
    }

    /** @param ListeningRow $row */
    public static function listening(array $row, BookTimeline $timeline): ListeningState
    {
        return new ListeningState(
            place: $row['time_ms'] === null ? null : $timeline->locate($row['place_file'], $row['offset_ms'] ?? 0, $row['time_ms']),
            finishedAt: $row['finished_at'] === null ? null : new DateTimeImmutable($row['finished_at']),
            speed: $row['speed'] === null ? null : new ListeningSpeed($row['speed']),
            updatedAt: $row['observed_at'] === null ? null : new DateTimeImmutable($row['observed_at']),
        );
    }
}
