<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Reading\Application\Port\IssueDownloadPermissionInterface;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Application\Query\IssueCopyDetail;
use App\Reading\Application\Query\IssueDetail;
use App\Reading\Application\Query\IssueNeighbour;
use App\Reading\Application\Query\IssueOrder;
use App\Reading\Application\Query\IssueReview;
use App\Reading\Application\Query\IssueReviewReason;
use App\Reading\Application\Query\IssueSummary;
use App\Reading\Application\Query\PublicationOrder;
use App\Reading\Application\Query\PublicationSummary;
use App\Reading\Application\Query\ReadingState;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueFileType;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has neither a lateral join, which finds the best copy of each issue, nor
 * DISTINCT ON.
 *
 * @phpstan-type PublicationRow array{id: string, public_id: string, title: string, right_to_left: bool, language: ?string, library_public_id: string}
 * @phpstan-type IssueRow array{
 *     id: string, public_id: string, publication_id: string, publication_public_id: string, title: string,
 *     right_to_left: bool, language: ?string, library_public_id: string, kind: string, issue_date: ?string, date_precision: ?string, week: ?int,
 *     number: ?int, year: ?int, name: ?string,
 *     available: bool, condition: string, page_count: int, page_sizes: string, has_text: bool, cover_public_id: ?string,
 *     page: ?int, read_at: ?string, observed_at: ?string, ...
 * }
 */
#[AsAlias(ReadingCatalogReadInterface::class)]
final readonly class ReadingCatalogQuery implements ReadingCatalogReadInterface
{
    public const string NEWEST_FIRST = 'issue.sort_date DESC NULLS LAST, issue.sort_number DESC NULLS FIRST, issue.id DESC';

    /** NEWEST_FIRST from its end. */
    private const string OLDEST_FIRST = 'issue.sort_date ASC NULLS FIRST, issue.sort_number ASC NULLS LAST, issue.id ASC';

    /** More titles than a member can love by hand. */
    private const int ALL_LOVES = 100_000;

    /** Whether a file of the row `issue` is there. */
    public const string PRESENT = <<<'SQL'
        EXISTS (
            SELECT 1
            FROM issue_copies copy
            JOIN library_file_index file ON file.library_id = copy.library_id AND file.path = copy.path AND file.available
            WHERE copy.issue_id = issue.id
        )
        SQL;

    private const string ISSUE_COLUMNS = <<<'SQL'
        issue.id, issue.public_id, issue.publication_id, issue.kind, issue.issue_date, issue.date_precision, issue.week, issue.number, issue.year, issue.name,
        publication.public_id AS publication_public_id, publication.title, publication.right_to_left, publication.language, library.public_id AS library_public_id,
        best.available, best.condition, best.page_count, best.has_text OR best.has_recognized_text AS has_text, cover.public_id AS cover_public_id,
        CASE WHEN reading.page > best.page_count AND best.page_count > 0 THEN best.page_count ELSE reading.page END AS page,
        reading.read_at, reading.observed_at
        SQL;

    private const string ISSUES = <<<'SQL'
        FROM publication_issues issue
        JOIN publications publication ON publication.id = issue.publication_id
        JOIN libraries library ON library.id = issue.library_id
        CROSS JOIN LATERAL (
            SELECT copy.path, copy.condition, copy.page_count, copy.page_sizes, copy.has_text, copy.has_recognized_text, copy.cover_image_id, file.id IS NOT NULL AS available
        SQL
        . "\n" . IssueCopyResolver::COPIES_BEST_FIRST . "\n" . <<<'SQL'
            LIMIT 1
        ) best
        LEFT JOIN images cover ON cover.id = best.cover_image_id
        LEFT JOIN reading_positions reading ON reading.issue_id = issue.id AND reading.user_id = :member
        SQL;

    /** A readable file needs a look while its cover or text is missing, or nothing says which issue it holds. */
    private const string REVIEWED = <<<'SQL'
        JOIN issue_copies reviewed ON reviewed.issue_id = issue.id
        JOIN library_file_index present ON present.library_id = reviewed.library_id AND present.path = reviewed.path AND present.available
        WHERE reviewed.condition <> 'readable'
            OR NOT reviewed.fully_read
            OR (NOT reviewed.name_read AND NOT issue.designation_locked AND num_nonnulls(issue.issue_date, issue.week, issue.number, issue.year, issue.name) = 0)
        SQL;

    public function __construct(
        private Connection $connection,
        private IssueDownloadPermissionInterface $downloads,
        private LovePortInterface $loves,
    ) {
    }

    #[\Override]
    public function publications(
        SearchOptions $options,
        LibraryReadScope $scope,
        ?Uuid $member,
        ?PublicId $library = null,
        PublicationOrder $order = PublicationOrder::Title,
    ): SearchResult {
        $lovedFirst = $order === PublicationOrder::Loved && $member !== null;
        [$allowed, $present, $named] = [self::inScope($scope, 'publication'), self::PRESENT, NameConditions::ofTitle($options->getQuery())];
        $from = <<<SQL
            FROM publications publication
            JOIN libraries library ON library.id = publication.library_id
            WHERE {$allowed}
                AND {$named->sql}
                AND (CAST(:library AS text) IS NULL OR library.public_id = :library)
                AND EXISTS (SELECT 1 FROM publication_issues issue WHERE issue.publication_id = publication.id AND {$present})
            SQL;
        $parameters = [
            ...$named->parameters,
            'library' => $library?->toString(),
            'libraries' => $scope->getLibraryIds(),
        ];
        /** @var list<PublicationRow> $rows */
        $rows = $this->rows(
            "SELECT publication.id, publication.public_id, publication.title, publication.right_to_left, publication.language, library.public_id AS library_public_id {$from}"
            . ' ORDER BY ' . ($lovedFirst ? 'publication.id = ANY(CAST(:loved AS uuid[])) DESC, ' : '') . 'publication.title, publication.public_id LIMIT :limit OFFSET :offset',
            $parameters + self::page($options) + ($lovedFirst ? ['loved' => '{' . implode(',', $this->loves->page($member, LoveKind::Publication, 0, self::ALL_LOVES)) . '}'] : []),
        );

        return SearchResult::create($this->publicationSummaries($rows, $member), $this->count($from, $parameters));
    }

    #[\Override]
    public function publication(PublicId $id, LibraryReadScope $scope, ?Uuid $member, bool $administered = false): ?PublicationSummary
    {
        $allowed = self::inScope($scope, 'publication');
        /** @var list<PublicationRow> $rows */
        $rows = $this->rows(
            <<<SQL
                SELECT publication.id, publication.public_id, publication.title, publication.right_to_left, publication.language, library.public_id AS library_public_id
                FROM publications publication
                JOIN libraries library ON library.id = publication.library_id
                WHERE publication.public_id = :id AND {$allowed}
                SQL,
            ['id' => $id->toString(), 'libraries' => $scope->getLibraryIds()],
        );
        $publication = $this->publicationSummaries($rows, $member)[0] ?? null;

        return $administered || ($publication->issueCount ?? 0) > 0 ? $publication : null;
    }

    #[\Override]
    public function issues(
        PublicId $publication,
        SearchOptions $options,
        LibraryReadScope $scope,
        ?Uuid $member,
        IssueOrder $order = IssueOrder::Newest,
        bool $unreadOnly = false,
    ): ?SearchResult {
        $result = $this->issuePage(
            'publication.public_id = :publication AND ' . self::inScope($scope, 'issue') . ($unreadOnly ? ' AND reading.read_at IS NULL' : ''),
            $order === IssueOrder::Newest ? self::NEWEST_FIRST : self::OLDEST_FIRST,
            ['publication' => $publication->toString(), 'libraries' => $scope->getLibraryIds()],
            $options,
            $member,
        );

        // A title of which everything is read is there and has no unread issue.
        return $result->getTotal() === 0 && !($unreadOnly && $this->publication($publication, $scope, $member) !== null) ? null : $result;
    }

    #[\Override]
    public function issuesNamed(SearchOptions $options, LibraryReadScope $scope, ?Uuid $member): SearchResult
    {
        $named = NameConditions::ofIssue($options->getQuery());

        return $named === null ? SearchResult::create([], 0) : $this->issuePage(
            $named->sql . ' AND ' . self::inScope($scope, 'issue'),
            self::NEWEST_FIRST,
            [...$named->parameters, 'libraries' => $scope->getLibraryIds()],
            $options,
            $member,
        );
    }

    #[\Override]
    public function summaries(array $issues, LibraryReadScope $scope, ?Uuid $member): array
    {
        /** @var list<IssueRow> $rows */
        $rows = $issues === [] ? [] : $this->rows(
            'SELECT ' . self::ISSUE_COLUMNS . ' ' . self::ISSUES . ' WHERE issue.public_id IN (:issues) AND best.available AND ' . self::inScope($scope, 'issue'),
            ['issues' => $issues, 'libraries' => $scope->getLibraryIds(), 'member' => $member?->toString()],
        );

        return array_column(array_map(self::issueSummary(...), $rows), null, 'publicId');
    }

    #[\Override]
    public function issue(PublicId $id, LibraryReadScope $scope, ?Uuid $member, bool $administered = false): ?IssueDetail
    {
        $readable = self::inScope($scope, 'issue') . ($administered ? '' : ' AND best.available');
        /** @var list<IssueRow&array{path: string}> $rows */
        $rows = $this->rows(
            'SELECT ' . self::ISSUE_COLUMNS . ', best.page_sizes, best.path ' . self::ISSUES . " WHERE issue.public_id = :id AND {$readable}",
            ['id' => $id->toString(), 'libraries' => $scope->getLibraryIds(), 'member' => $member?->toString()],
        );
        if ($rows === []) {
            return null;
        }

        $neighbours = $this->neighbours($rows[0]['id'], $rows[0]['publication_id']);

        return new IssueDetail(
            summary: self::issueSummary($rows[0]),
            pageSizes: json_decode($rows[0]['page_sizes'], true, flags: JSON_THROW_ON_ERROR),
            hasText: $rows[0]['has_text'],
            fileType: IssueFileType::of($rows[0]['path']),
            canDownload: $member === null || $this->downloads->allows($member),
            previous: $neighbours['previous'],
            next: $neighbours['next'],
            copies: $administered ? $this->copies($rows[0]['id']) : null,
        );
    }

    #[\Override]
    public function continueReading(Uuid $member, SearchOptions $options, LibraryReadScope $scope): SearchResult
    {
        return $this->issuePage(
            'reading.page IS NOT NULL AND reading.read_at IS NULL AND ' . self::inScope($scope, 'issue'),
            'reading.observed_at DESC, issue.id',
            ['libraries' => $scope->getLibraryIds()],
            $options,
            $member,
        );
    }

    #[\Override]
    public function reviews(SearchOptions $options, ?Uuid $member): SearchResult
    {
        $parameters = ['member' => $member?->toString()];
        $rows = $this->rows(
            'SELECT ' . self::ISSUE_COLUMNS . ', reviewed.public_id AS copy_public_id, reviewed.relative_path, reviewed.condition AS copy_condition, reviewed.fully_read '
            . self::ISSUES . ' ' . self::REVIEWED
            . ' ORDER BY publication.title, reviewed.relative_path, reviewed.id LIMIT :limit OFFSET :offset',
            $parameters + self::page($options),
        );

        return SearchResult::create(
            array_map(static function (array $row): IssueReview {
                /** @var IssueRow&array{copy_public_id: string, relative_path: string, copy_condition: string, fully_read: bool} $row */
                return new IssueReview(
                    issue: self::issueSummary($row),
                    copyPublicId: $row['copy_public_id'],
                    path: $row['relative_path'],
                    reason: IssueReviewReason::tryFrom($row['copy_condition'])
                        ?? ($row['fully_read'] ? IssueReviewReason::NoIssueInName : IssueReviewReason::Incomplete),
                );
            }, $rows),
            $this->count('FROM publication_issues issue ' . self::REVIEWED, []),
        );
    }

    /**
     * Picks the issues of the page, whose files are there, before it builds their rows: a daily newspaper has thousands.
     *
     * @param array<string, mixed> $parameters
     */
    private function issuePage(string $where, string $order, array $parameters, SearchOptions $options, ?Uuid $member): SearchResult
    {
        $parameters['member'] = $member?->toString();
        $from = <<<'SQL'
            FROM publication_issues issue
            JOIN publications publication ON publication.id = issue.publication_id
            LEFT JOIN reading_positions reading ON reading.issue_id = issue.id AND reading.user_id = :member
            WHERE
            SQL
            . " {$where} AND " . self::PRESENT;
        /** @var list<IssueRow> $rows */
        $rows = $this->rows(
            'SELECT ' . self::ISSUE_COLUMNS . ' ' . self::ISSUES
            . " WHERE issue.id IN (SELECT issue.id {$from} ORDER BY {$order} LIMIT :limit OFFSET :offset) ORDER BY {$order}",
            $parameters + self::page($options),
        );

        return SearchResult::create(array_map(self::issueSummary(...), $rows), $this->count($from, $parameters));
    }

    /**
     * @param list<PublicationRow> $publications
     *
     * @return list<PublicationSummary>
     */
    private function publicationSummaries(array $publications, ?Uuid $member): array
    {
        if ($publications === []) {
            return [];
        }
        $parameters = ['publications' => array_column($publications, 'id'), 'member' => $member?->toString()];
        $counts = array_column($this->rows(
            'SELECT issue.publication_id, count(*) AS issues, count(*) FILTER (WHERE reading.read_at IS NULL) AS unread,'
            . ' count(reading.page) FILTER (WHERE reading.read_at IS NULL) AS started'
            . ' FROM publication_issues issue'
            . ' LEFT JOIN reading_positions reading ON reading.issue_id = issue.id AND reading.user_id = :member'
            . ' WHERE issue.publication_id IN (:publications) AND ' . self::PRESENT
            . ' GROUP BY issue.publication_id',
            $parameters,
        ), null, 'publication_id');
        $ids = array_map(static fn (array $publication): Uuid => Uuid::fromString($publication['id']), $publications);
        $loved = $member === null ? [] : $this->loves->lovedAt($member, LoveKind::Publication, $ids);
        /** @var array<string, IssueRow> $latest */
        $latest = array_column($this->rows(
            'SELECT ' . self::ISSUE_COLUMNS . ' ' . self::ISSUES
            . ' WHERE issue.id IN (SELECT newest.id FROM publications listed CROSS JOIN LATERAL ('
            . 'SELECT issue.id FROM publication_issues issue WHERE issue.publication_id = listed.id AND ' . self::PRESENT
            . ' ORDER BY ' . self::NEWEST_FIRST . ' LIMIT 1) newest WHERE listed.id IN (:publications))',
            $parameters,
        ), null, 'publication_id');

        return array_map(static fn (array $publication): PublicationSummary => new PublicationSummary(
            publicId: $publication['public_id'],
            title: $publication['title'],
            isRightToLeft: $publication['right_to_left'],
            language: $publication['language'],
            libraryPublicId: $publication['library_public_id'],
            issueCount: $counts[$publication['id']]['issues'] ?? 0,
            unreadCount: $counts[$publication['id']]['unread'] ?? 0,
            startedCount: $counts[$publication['id']]['started'] ?? 0,
            isLoved: isset($loved[$publication['id']]),
            latestIssue: isset($latest[$publication['id']]) ? self::issueSummary($latest[$publication['id']]) : null,
        ), $publications);
    }

    /**
     * The issues beside this one among those of its title whose file is there. They are in its library,
     * so the member can open them too.
     *
     * @return array{previous: ?IssueNeighbour, next: ?IssueNeighbour} the older and the newer one
     */
    private function neighbours(string $issue, string $publication): array
    {
        $rows = $this->rows(
            'WITH listed AS (SELECT issue.id, lag(issue.id) OVER title AS next, lead(issue.id) OVER title AS previous'
            . ' FROM publication_issues issue WHERE issue.publication_id = :publication AND (issue.id = :issue OR ' . self::PRESENT . ')'
            . ' WINDOW title AS (ORDER BY ' . self::NEWEST_FIRST . '))'
            . " SELECT CASE neighbour.id WHEN listed.next THEN 'next' ELSE 'previous' END AS side, neighbour.public_id,"
            . ' neighbour.kind, neighbour.issue_date, neighbour.date_precision, neighbour.week, neighbour.number, neighbour.year, neighbour.name'
            . ' FROM listed JOIN publication_issues neighbour ON neighbour.id IN (listed.next, listed.previous) WHERE listed.id = :issue',
            ['issue' => $issue, 'publication' => $publication],
        );
        $sides = array_map(static fn (array $row): IssueNeighbour => new IssueNeighbour(
            $row['public_id'],
            IssueKind::from($row['kind']),
            IssueDesignation::fromStored($row['issue_date'], $row['date_precision'], $row['week'], $row['number'], $row['year'], $row['name']),
        ), array_column($rows, null, 'side'));

        return $sides + ['previous' => null, 'next' => null];
    }

    /** @return list<IssueCopyDetail> the best first */
    private function copies(string $issueId): array
    {
        return array_map(
            static fn (array $row): IssueCopyDetail => new IssueCopyDetail(
                publicId: $row['public_id'],
                path: $row['relative_path'],
                size: $row['size'],
                available: $row['available'],
                hasText: $row['has_text'],
                pageCount: $row['page_count'] ?: null,
            ),
            $this->rows(
                'SELECT files.* FROM publication_issues issue CROSS JOIN LATERAL ('
                . 'SELECT copy.public_id, copy.relative_path, copy.size, copy.has_text, copy.page_count, file.id IS NOT NULL AS available '
                . IssueCopyResolver::COPIES_BEST_FIRST . ') files WHERE issue.id = :issue',
                ['issue' => $issueId],
            ),
        );
    }

    /** @param IssueRow $row */
    private static function issueSummary(array $row): IssueSummary
    {
        return new IssueSummary(
            publicId: $row['public_id'],
            publicationPublicId: $row['publication_public_id'],
            publicationTitle: $row['title'],
            isRightToLeft: $row['right_to_left'],
            language: $row['language'],
            libraryPublicId: $row['library_public_id'],
            kind: IssueKind::from($row['kind']),
            designation: IssueDesignation::fromStored($row['issue_date'], $row['date_precision'], $row['week'], $row['number'], $row['year'], $row['name']),
            pageCount: $row['page_count'] ?: null,
            coverPublicId: $row['cover_public_id'],
            condition: $row['available'] ? CopyCondition::from($row['condition']) : null,
            reading: new ReadingState(
                page: $row['page'],
                readAt: $row['read_at'] === null ? null : new DateTimeImmutable($row['read_at']),
                updatedAt: $row['observed_at'] === null ? null : new DateTimeImmutable($row['observed_at']),
            ),
        );
    }

    /**
     * A condition with the parameter `libraries`, a list of strings.
     *
     * @param 'publication'|'issue' $alias
     */
    public static function inScope(LibraryReadScope $scope, string $alias): string
    {
        return match (true) {
            $scope->isUnrestricted() => 'TRUE',
            $scope->getLibraryIds() === [] => 'FALSE',
            default => "{$alias}.library_id IN (:libraries)",
        };
    }

    /** @return array{limit: int, offset: int} */
    private static function page(SearchOptions $options): array
    {
        return ['limit' => $options->getLimit(), 'offset' => $options->getOffset()];
    }

    /** @param array<string, mixed> $parameters */
    private function count(string $from, array $parameters): int
    {
        return $this->rows('SELECT count(*) AS total ' . $from, $parameters)[0]['total'];
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        return $this->connection->fetchAllAssociative($sql, $parameters, [
            'libraries' => ArrayParameterType::STRING,
            'publications' => ArrayParameterType::STRING,
            'issues' => ArrayParameterType::STRING,
        ]);
    }
}
