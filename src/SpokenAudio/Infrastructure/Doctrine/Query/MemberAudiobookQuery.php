<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Port\MemberAudiobooksInterface;
use App\SpokenAudio\Application\Query\BookGroup;
use App\SpokenAudio\Application\Query\BookListing;
use App\SpokenAudio\Application\Query\BookOrder;
use App\SpokenAudio\Application\Query\ListenedBook;
use App\SpokenAudio\Application\Query\ListenedBookDetail;
use App\SpokenAudio\Domain\Service\NameKey;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has neither lateral functions nor mode(), and cannot compare JSON.
 *
 * @phpstan-import-type BookRow from AudiobookRows
 * @phpstan-import-type ListeningRow from AudiobookRows
 */
#[AsAlias(MemberAudiobooksInterface::class)]
final readonly class MemberAudiobookQuery implements MemberAudiobooksInterface
{
    /** `2.5` comes between `2` and `3`, and `10` after them. */
    private const string PLACE = "CAST(substring(book.series_place FROM '^\\d{1,6}(?:\\.\\d{1,3})?') AS numeric) NULLS LAST";

    private const string LISTENING = <<<'SQL'
        LEFT JOIN listening_positions listening ON listening.audiobook_id = book.id AND listening.user_id = :member
        LEFT JOIN audiobook_files place_file ON place_file.id = listening.audiobook_file_id
        SQL;

    private const string AUTHORS = <<<'SQL'
        CROSS JOIN LATERAL ROWS FROM (jsonb_array_elements_text(book.authors), jsonb_array_elements_text(book.author_keys)) AS author (name, key)
        SQL;

    public function __construct(
        private Connection $connection,
        private BookTimelineQuery $timelines,
    ) {}

    #[\Override]
    public function books(BookListing $listing, LibraryReadScope $scope, Uuid $member): SearchResult
    {
        $order = match ($listing->order) {
            BookOrder::Title => 'book.title, book.id',
            BookOrder::TitleDescending => 'book.title DESC, book.id DESC',
            BookOrder::Author => 'book.author_keys ->> 0 NULLS LAST, book.series_key NULLS LAST, ' . self::PLACE . ', book.title, book.id',
            BookOrder::Added => 'book.created_at DESC, book.id DESC',
            BookOrder::Place => self::PLACE . ', book.title, book.id',
        };
        [$named, $parameters] = AudiobookRows::named('book.search_key', $listing->options->getQuery());
        $conditions = [$named];
        if ($listing->author !== null) {
            $conditions[] = 'book.author_keys @> CAST(:author AS jsonb)';
            $parameters['author'] = json_encode([NameKey::of($listing->author)], JSON_THROW_ON_ERROR);
        }
        if ($listing->series !== null) {
            $conditions[] = 'book.series_key = :series';
            $parameters['series'] = NameKey::of($listing->series);
        }

        return $this->page(
            'FROM audiobooks book WHERE ' . implode(' AND ', [...$conditions, self::inScope($scope), self::inLibrary($listing->library)]) . ' AND ' . AudiobookRows::PLAYABLE,
            $order,
            $parameters + ['library' => $listing->library?->toString()],
            $listing->options,
            $scope,
            $member,
        );
    }

    #[\Override]
    public function continueListening(SearchOptions $options, LibraryReadScope $scope, Uuid $member): SearchResult
    {
        return $this->page(
            'FROM listening_positions listening JOIN audiobooks book ON book.id = listening.audiobook_id'
            . ' WHERE listening.user_id = :member AND listening.time_ms IS NOT NULL AND ' . self::inScope($scope) . ' AND ' . AudiobookRows::PLAYABLE,
            'listening.observed_at DESC, book.id',
            [],
            $options,
            $scope,
            $member,
        );
    }

    #[\Override]
    public function book(PublicId $id, LibraryReadScope $scope, Uuid $member): ?ListenedBookDetail
    {
        /** @var (BookRow&ListeningRow)|null $row */
        $row = $this->rows(
            'SELECT ' . AudiobookRows::COLUMNS . ', ' . AudiobookRows::DETAIL_COLUMNS . ', TRUE AS available, ' . AudiobookRows::LISTENING_COLUMNS . ' ' . AudiobookRows::BOOKS . ' ' . self::LISTENING
            . ' WHERE book.public_id = :id AND ' . self::inScope($scope),
            ['id' => $id->toString(), 'member' => $member->toString(), 'libraries' => $scope->getLibraryIds()],
        )[0] ?? null;
        $files = $row === null ? [] : $this->timelines->files([$row['id']]);
        if ($row === null || $files === []) {
            return null;
        }
        $timeline = new BookTimeline(array_column($files, 'length_ms', 'public_id'));

        return new ListenedBookDetail(
            new ListenedBook(AudiobookRows::summary($row, $timeline->length()), AudiobookRows::listening($row, $timeline)),
            $timeline,
            $this->timelines->chapters($files),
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
        return $this->groups('book.series_key', 'book.series', 'book.authors', self::PLACE . ', book.title, book.id', '', $options, $scope, $library);
    }

    /**
     * Picks the books of the page before it builds their rows, and looks for the files only of those with a place.
     * The total comes from the same pass over the books, because their files are what costs the time.
     *
     * @param string               $from       up to the conditions, with the row `book`
     * @param array<string, mixed> $parameters
     */
    private function page(string $from, string $order, array $parameters, SearchOptions $options, LibraryReadScope $scope, Uuid $member): SearchResult
    {
        $parameters += ['member' => $member->toString(), 'libraries' => $scope->getLibraryIds()];
        /** @var list<BookRow&ListeningRow> $rows */
        $rows = $this->rows(
            'SELECT ' . AudiobookRows::COLUMNS . ', TRUE AS available, picked.total, ' . AudiobookRows::LISTENING_COLUMNS . ' ' . AudiobookRows::BOOKS . ' ' . self::LISTENING
            . " JOIN (SELECT book.id, count(*) OVER () AS total {$from} ORDER BY {$order} LIMIT :limit OFFSET :offset) picked ON picked.id = book.id ORDER BY {$order}",
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );
        $started = array_filter($rows, static fn (array $row): bool => $row['time_ms'] !== null);
        $timelines = $this->timelines->of(array_column($started, 'id'));

        return SearchResult::create(
            array_map(static fn (array $row): ListenedBook => new ListenedBook(
                AudiobookRows::summary($row),
                AudiobookRows::listening($row, $timelines[$row['id']] ?? new BookTimeline([])),
            ), $rows),
            $this->total($rows, $options, 'SELECT count(*) AS total ' . $from, $parameters),
        );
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
        [$named, $parameters] = AudiobookRows::named($key, $options->getQuery());
        $from = "FROM audiobooks book {$join} WHERE {$key} IS NOT NULL AND {$named} AND "
            . self::inScope($scope) . ' AND ' . self::inLibrary($library) . ' AND ' . AudiobookRows::PLAYABLE;
        $parameters += ['library' => $library?->toString(), 'libraries' => $scope->getLibraryIds()];
        /** @var list<array{name: string, books: int, authors: string, cover_public_id: ?string}> $rows */
        $rows = $this->rows(
            <<<SQL
                SELECT grouped.name, grouped.books, grouped.authors, grouped.total, cover.public_id AS cover_public_id
                FROM (
                    SELECT {$key} AS key, count(*) OVER () AS total, mode() WITHIN GROUP (ORDER BY {$name}) AS name, count(DISTINCT book.id) AS books,
                        (array_agg({$authors} ORDER BY {$order}))[1] AS authors,
                        (array_agg(book.cover_image_id ORDER BY {$order}) FILTER (WHERE book.cover_image_id IS NOT NULL))[1] AS cover_image_id
                    {$from}
                    GROUP BY {$key}
                    ORDER BY name, key
                    LIMIT :limit OFFSET :offset
                ) grouped
                LEFT JOIN images cover ON cover.id = grouped.cover_image_id
                ORDER BY grouped.name, grouped.key
                SQL,
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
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
     * @param list<array<string, mixed>> $rows       of a page, each with the total
     * @param string                     $counting   the query for a page behind the last one, which has no row to tell it
     * @param array<string, mixed>       $parameters
     */
    private function total(array $rows, SearchOptions $options, string $counting, array $parameters): int
    {
        return $rows[0]['total'] ?? ($options->getOffset() === 0 ? 0 : $this->rows($counting, $parameters)[0]['total']);
    }

    /** A condition with the parameter `libraries`, a list of strings. */
    private static function inScope(LibraryReadScope $scope): string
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

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        return $this->connection->fetchAllAssociative($sql, $parameters, ['libraries' => ArrayParameterType::STRING]);
    }
}
