<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Query;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Application\Query\AdministeredBook;
use App\Books\Application\Query\BookFileDetail;
use App\Books\Application\Query\BookGroup;
use App\Books\Application\Query\BookListing;
use App\Books\Application\Query\BookOrder;
use App\Books\Application\Query\BookReview;
use App\Books\Application\Query\BookReviewReason;
use App\Books\Application\Query\BookSummary;
use App\Books\Application\Query\ReadingProgress;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookField;
use App\Books\Domain\ValueObject\BookLayout;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\NameKey;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has neither lateral joins, which find the best file of each book, nor mode(), and cannot
 * compare JSON.
 *
 * @phpstan-type BookRow array{
 *     id: string, public_id: string, library_public_id: string, title: string, authors: string, series: ?string, series_number: ?string,
 *     published_year: ?int, publisher: ?string, language: ?string, description?: ?string, available: bool, condition: string, character_count: int,
 *     cover_public_id: ?string, characters_read: ?int, read_at: ?string, observed_at: ?string, ...
 * }
 */
#[AsAlias(BookCatalogReadInterface::class)]
final readonly class BookCatalogQuery implements BookCatalogReadInterface
{
    /** Whether a file of the row `book` is there. */
    public const string PRESENT = <<<'SQL'
        EXISTS (
            SELECT 1
            FROM book_files file
            JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
            WHERE file.book_id = book.id
        )
        SQL;

    /** More books than a member can love by hand. */
    private const int ALL_LOVES = 100_000;

    /** `2.5` comes between `2` and `3`, and `10` after them. */
    private const string NUMBER = "CAST(substring(book.series_number FROM '^\\d{1,6}(?:\\.\\d{1,3})?') AS numeric) NULLS LAST";

    private const string COLUMNS = <<<'SQL'
        book.id, book.public_id, library.public_id AS library_public_id, book.title, book.authors, book.series, book.series_number,
        book.published_year, book.publisher, book.language, best.available, best.condition, best.character_count, cover.public_id AS cover_public_id,
        reading.characters_before + COALESCE(reading.characters_in_sight, 0) AS characters_read, reading.read_at, reading.observed_at
        SQL;

    private const string BOOKS = <<<'SQL'
        FROM books book
        JOIN libraries library ON library.id = book.library_id
        CROSS JOIN LATERAL (
            SELECT file.condition, file.character_count, file.cover_image_id, known.id IS NOT NULL AS available
        SQL
        . "\n" . BookFileResolver::FILES_BEST_FIRST . "\n" . <<<'SQL'
            LIMIT 1
        ) best
        LEFT JOIN images cover ON cover.id = best.cover_image_id
        LEFT JOIN book_positions reading ON reading.book_id = book.id AND reading.user_id = :member
        SQL;

    private const string AUTHORS = <<<'SQL'
        CROSS JOIN LATERAL ROWS FROM (jsonb_array_elements_text(book.authors), jsonb_array_elements_text(book.author_keys)) AS author (name, key)
        SQL;

    /**
     * What an administrator placed or named is decided, so two books of one edition are not asked about again.
     */
    private const string REVIEWED = <<<'SQL'
        WITH present AS (
            SELECT file.id, file.public_id, file.book_id, file.library_id, file.relative_path, file.condition, file.identifier, file.placed, file.created_at
            FROM book_files file
            JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
        ), reviewed AS (
            SELECT present.book_id, present.public_id AS file_public_id, present.relative_path, present.condition AS reason, CAST(NULL AS uuid) AS other_id
            FROM present
            WHERE present.condition <> 'readable'
            UNION ALL
            (
                SELECT DISTINCT ON (book.id) book.id, present.public_id, present.relative_path, 'no_author', CAST(NULL AS uuid)
                FROM books book
                JOIN present ON present.book_id = book.id AND present.condition = 'readable'
                WHERE book.authors = '[]' AND NOT book.locked_fields @> '["authors"]'
                ORDER BY book.id, present.created_at, present.id
            )
            UNION ALL
            (
                SELECT DISTINCT ON (book.id, other.id) book.id, present.public_id, present.relative_path, 'same_edition', other.id
                FROM present
                JOIN books book ON book.id = present.book_id
                JOIN present older ON older.library_id = present.library_id AND older.identifier = present.identifier AND older.book_id <> present.book_id
                JOIN books other ON other.id = older.book_id AND other.title_key = book.title_key
                WHERE present.condition = 'readable' AND older.condition = 'readable' AND NOT present.placed AND NOT older.placed
                    AND NOT book.locked_fields @> '["title"]' AND NOT other.locked_fields @> '["title"]'
                    AND (other.created_at, other.id) < (book.created_at, book.id)
                ORDER BY book.id, other.id, present.created_at, present.id
            )
        )
        SQL;

    public function __construct(
        private Connection $connection,
        private LovePortInterface $loves,
    ) {
    }

    #[\Override]
    public function books(BookListing $listing, LibraryReadScope $scope, ?Uuid $member): SearchResult
    {
        $order = match ($listing->order) {
            BookOrder::Title => 'book.title, book.id',
            BookOrder::TitleDescending => 'book.title DESC, book.id DESC',
            BookOrder::Author => 'book.author_keys ->> 0 NULLS LAST, book.series_key NULLS LAST, ' . self::NUMBER . ', book.title, book.id',
            BookOrder::Added => 'book.created_at DESC, book.id DESC',
            BookOrder::Number => self::NUMBER . ', book.title, book.id',
        };
        [$named, $parameters] = self::named('book.search_key', $listing->options->getQuery());
        $conditions = [$named, self::inScope($scope), self::inLibrary($listing->library), self::PRESENT];
        if ($listing->author !== null) {
            $conditions[] = 'book.author_keys @> CAST(:author AS jsonb)';
            $parameters['author'] = json_encode([NameKey::of($listing->author)], JSON_THROW_ON_ERROR);
        }
        if ($listing->series !== null) {
            $conditions[] = 'book.series_key = :series';
            $parameters['series'] = NameKey::of($listing->series);
        }
        if ($listing->lovedOnly) {
            $conditions[] = 'book.id = ANY(CAST(:loved AS uuid[]))';
            $parameters['loved'] = '{' . implode(',', $member === null ? [] : $this->loves->page($member, LoveKind::Book, 0, self::ALL_LOVES)) . '}';
        }

        return $this->page(
            'FROM books book WHERE ' . implode(' AND ', $conditions),
            $order,
            $parameters + ['library' => $listing->library?->toString()],
            $listing->options,
            $scope,
            $member,
        );
    }

    #[\Override]
    public function continueReading(Uuid $member, SearchOptions $options, LibraryReadScope $scope): SearchResult
    {
        return $this->page(
            'FROM book_positions reading JOIN books book ON book.id = reading.book_id'
            . ' WHERE reading.user_id = :member AND reading.section IS NOT NULL AND ' . self::inScope($scope) . ' AND ' . self::PRESENT,
            'reading.observed_at DESC, book.id',
            [],
            $options,
            $scope,
            $member,
        );
    }

    #[\Override]
    public function authors(SearchOptions $options, LibraryReadScope $scope, ?PublicId $library = null): SearchResult
    {
        return $this->groups('author.key', 'author.name', "CAST('[]' AS jsonb)", 'book.title, book.id', self::AUTHORS, $options, $scope, $library);
    }

    #[\Override]
    public function series(SearchOptions $options, LibraryReadScope $scope, ?PublicId $library = null): SearchResult
    {
        return $this->groups('book.series_key', 'book.series', 'book.authors', self::NUMBER . ', book.title, book.id', '', $options, $scope, $library);
    }

    #[\Override]
    public function summaries(array $books, LibraryReadScope $scope, ?Uuid $member): array
    {
        /** @var list<BookRow> $rows */
        $rows = $books === [] ? [] : $this->rows(
            'SELECT ' . self::COLUMNS . ', book.description ' . self::BOOKS . ' WHERE book.public_id IN (:books) AND best.available AND ' . self::inScope($scope),
            ['books' => $books, 'libraries' => $scope->getLibraryIds(), 'member' => $member?->toString()],
        );

        return array_column($this->summariesOf($rows, $member), null, 'publicId');
    }

    #[\Override]
    public function administered(PublicId $book): ?AdministeredBook
    {
        /** @var list<BookRow&array{locked_fields: string}> $rows */
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ', book.description, book.locked_fields ' . self::BOOKS . ' WHERE book.public_id = :book',
            ['book' => $book->toString(), 'member' => null],
        );
        if ($rows === []) {
            return null;
        }
        $files = $this->rows(
            'SELECT files.* FROM books book CROSS JOIN LATERAL ('
            . 'SELECT file.public_id, file.relative_path, file.size, file.condition, file.character_count, known.id IS NOT NULL AS available '
            . BookFileResolver::FILES_BEST_FIRST . ') files WHERE book.id = :book',
            ['book' => $rows[0]['id']],
        );

        return new AdministeredBook(
            $this->summariesOf($rows, null)[0],
            array_map(static fn (array $file): BookFileDetail => new BookFileDetail(
                publicId: $file['public_id'],
                path: $file['relative_path'],
                size: $file['size'],
                condition: BookCondition::from($file['condition']),
                characterCount: $file['character_count'],
                isAvailable: $file['available'],
            ), $files),
            array_map(BookField::from(...), json_decode($rows[0]['locked_fields'], true, flags: JSON_THROW_ON_ERROR)),
        );
    }

    #[\Override]
    public function reviews(SearchOptions $options): SearchResult
    {
        $reviews = $this->rows(
            self::REVIEWED . ' SELECT book.public_id, other.public_id AS other_public_id, reviewed.file_public_id, reviewed.relative_path, reviewed.reason'
            . ' FROM reviewed JOIN books book ON book.id = reviewed.book_id LEFT JOIN books other ON other.id = reviewed.other_id'
            . ' ORDER BY book.title, reviewed.relative_path, reviewed.reason, other.id LIMIT :limit OFFSET :offset',
            ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );
        $books = $this->summaries(
            [...array_column($reviews, 'public_id'), ...array_column($reviews, 'other_public_id')] |> array_filter(...) |> array_unique(...) |> array_values(...),
            LibraryReadScope::unrestricted(),
            null,
        );
        // A book can lose its file between the reads.
        $listed = array_filter($reviews, static fn (array $row): bool => isset($books[$row['public_id']])) |> array_values(...);

        return SearchResult::create(
            array_map(static fn (array $row): BookReview => new BookReview(
                book: $books[$row['public_id']],
                filePublicId: $row['file_public_id'],
                path: $row['relative_path'],
                reason: BookReviewReason::from($row['reason']),
                other: $row['other_public_id'] === null ? null : $books[$row['other_public_id']] ?? null,
            ), $listed),
            $this->rows(self::REVIEWED . ' SELECT count(*) AS total FROM reviewed', [])[0]['total'],
        );
    }

    /**
     * Picks the books of the page before it builds their rows. The total comes from the same pass over the books,
     * because looking for their files is what costs the time.
     *
     * @param string               $from       up to the conditions, with the row `book`
     * @param array<string, mixed> $parameters
     */
    private function page(string $from, string $order, array $parameters, SearchOptions $options, LibraryReadScope $scope, ?Uuid $member): SearchResult
    {
        $parameters += ['member' => $member?->toString(), 'libraries' => $scope->getLibraryIds()];
        /** @var list<BookRow&array{total: int}> $rows */
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ', picked.total ' . self::BOOKS
            . " JOIN (SELECT book.id, count(*) OVER () AS total {$from} ORDER BY {$order} LIMIT :limit OFFSET :offset) picked ON picked.id = book.id ORDER BY {$order}",
            $parameters + self::limits($options),
        );

        return SearchResult::create($this->summariesOf($rows, $member), $this->total($rows, $options, 'SELECT count(*) AS total ' . $from, $parameters));
    }

    /**
     * @param string $key     what makes books one group
     * @param string $name    one spelling of its name
     * @param string $authors a JSON list
     * @param string $order   of the books in a group; the first one gives the cover and the authors
     */
    private function groups(
        string $key,
        string $name,
        string $authors,
        string $order,
        string $join,
        SearchOptions $options,
        LibraryReadScope $scope,
        ?PublicId $library,
    ): SearchResult {
        [$named, $parameters] = self::named($key, $options->getQuery());
        $from = "FROM books book {$join} WHERE {$key} IS NOT NULL AND {$named} AND " . self::inScope($scope) . ' AND ' . self::inLibrary($library) . ' AND ' . self::PRESENT;
        $parameters += ['library' => $library?->toString(), 'libraries' => $scope->getLibraryIds()];
        $files = BookFileResolver::FILES_BEST_FIRST;
        /** @var list<array{name: string, books: int, authors: string, total: int, cover_public_id: ?string}> $rows */
        $rows = $this->rows(
            <<<SQL
                SELECT grouped.name, grouped.books, grouped.authors, grouped.total, cover.public_id AS cover_public_id
                FROM (
                    SELECT {$key} AS key, count(*) OVER () AS total, mode() WITHIN GROUP (ORDER BY {$name}) AS name, count(DISTINCT book.id) AS books,
                        (array_agg({$authors} ORDER BY {$order}))[1] AS authors, (array_agg(book.id ORDER BY {$order}))[1] AS book_id
                    {$from}
                    GROUP BY {$key}
                    ORDER BY name, key
                    LIMIT :limit OFFSET :offset
                ) grouped
                JOIN books book ON book.id = grouped.book_id
                CROSS JOIN LATERAL (
                    SELECT file.cover_image_id
                    {$files}
                    LIMIT 1
                ) best
                LEFT JOIN images cover ON cover.id = best.cover_image_id
                ORDER BY grouped.name, grouped.key
                SQL,
            $parameters + self::limits($options),
        );

        return SearchResult::create(
            array_map(static fn (array $row): BookGroup => new BookGroup(
                $row['name'],
                $row['books'],
                $row['cover_public_id'],
                json_decode($row['authors'], true, flags: JSON_THROW_ON_ERROR),
            ), $rows),
            $this->total($rows, $options, "SELECT count(DISTINCT {$key}) AS total {$from}", $parameters),
        );
    }

    /**
     * @param list<BookRow> $rows
     *
     * @return list<BookSummary>
     */
    private function summariesOf(array $rows, ?Uuid $member): array
    {
        $ids = array_map(static fn (array $row): Uuid => Uuid::fromString($row['id']), $rows);
        $loved = $member === null || $ids === [] ? [] : $this->loves->lovedAt($member, LoveKind::Book, $ids);

        return array_map(static fn (array $row): BookSummary => new BookSummary(
            publicId: $row['public_id'],
            libraryPublicId: $row['library_public_id'],
            facts: new BookFacts(
                title: $row['title'],
                authors: json_decode($row['authors'], true, flags: JSON_THROW_ON_ERROR),
                series: $row['series'],
                number: $row['series_number'],
                year: $row['published_year'],
                publisher: $row['publisher'],
                language: $row['language'],
                description: $row['description'] ?? null,
            ),
            coverPublicId: $row['cover_public_id'],
            condition: $row['available'] ? BookCondition::from($row['condition']) : null,
            isLoved: isset($loved[$row['id']]),
            reading: new ReadingProgress(
                share: $row['characters_read'] === null ? null : BookLayout::shareOf($row['characters_read'], $row['character_count']),
                readAt: $row['read_at'] === null ? null : new DateTimeImmutable($row['read_at']),
                updatedAt: $row['observed_at'] === null ? null : new DateTimeImmutable($row['observed_at']),
            ),
        ), $rows);
    }

    /**
     * The condition that a folded key holds every word of a query. A query without words is no condition: the
     * planner expects one to pass few rows, and would sort them instead of reading the index on the title.
     *
     * @return array{string, array{words?: string}} the parameter is a list of patterns
     */
    private static function named(string $key, string $query): array
    {
        if (trim($query) === '') {
            return ['TRUE', []];
        }
        $patterns = array_map(static fn (string $word): string => '%' . addcslashes($word, '\\%_') . '%', explode(' ', NameKey::words($query)));

        return ["{$key} LIKE ALL (ARRAY(SELECT jsonb_array_elements_text(CAST(:words AS jsonb))))", ['words' => json_encode($patterns, JSON_THROW_ON_ERROR)]];
    }

    /** A condition on the row `book` with the parameter `libraries`, a list of strings. */
    public static function inScope(LibraryReadScope $scope): string
    {
        return match (true) {
            $scope->isUnrestricted() => 'TRUE',
            $scope->getLibraryIds() === [] => 'FALSE',
            default => 'book.library_id IN (:libraries)',
        };
    }

    /** A condition with the parameter `library`. */
    private static function inLibrary(?PublicId $library): string
    {
        return $library === null ? 'TRUE' : 'book.library_id = (SELECT id FROM libraries WHERE public_id = :library)';
    }

    /** @return array{limit: int, offset: int} */
    private static function limits(SearchOptions $options): array
    {
        return ['limit' => $options->getLimit(), 'offset' => $options->getOffset()];
    }

    /**
     * @param list<array<string, mixed>> $rows       of a page, each with the total
     * @param string                     $counting   the query for a page behind the last one, which has no row to tell it
     * @param array<string, mixed>       $parameters
     */
    private function total(array $rows, SearchOptions $options, string $counting, array $parameters): int
    {
        return $rows[0]['total'] ?? ($options->getOffset() === 0 ? 0 : $this->rows($counting, $parameters)[0]['total']);
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        return $this->connection->fetchAllAssociative($sql, $parameters, ['libraries' => ArrayParameterType::STRING, 'books' => ArrayParameterType::STRING]);
    }
}
