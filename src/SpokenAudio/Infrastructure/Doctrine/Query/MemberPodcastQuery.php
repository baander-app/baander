<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Port\MemberPodcastsInterface;
use App\SpokenAudio\Application\Query\FollowedFeed;
use App\SpokenAudio\Application\Query\HeardShow;
use App\SpokenAudio\Application\Query\ListenedEpisode;
use App\SpokenAudio\Application\Query\ListenedEpisodeDetail;
use App\SpokenAudio\Application\Query\ShowChoice;
use App\SpokenAudio\Application\Query\ShowListing;
use App\SpokenAudio\Application\Query\ShowOrder;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because DQL has no lateral subqueries and compares no rows.
 *
 * @phpstan-import-type EpisodeRow from PodcastRows
 * @phpstan-import-type ShowRow from PodcastRows
 * @phpstan-import-type ListeningRow from AudiobookRows
 */
#[AsAlias(MemberPodcastsInterface::class)]
final readonly class MemberPodcastQuery implements MemberPodcastsInterface
{
    /** The rows `episode` that members see, up to further conditions. */
    private const string LISTED = 'FROM podcast_episodes episode JOIN podcast_shows show ON show.id = episode.show_id ' . PodcastRows::KNOWN . ' WHERE ' . PodcastRows::LISTED . ' AND ';

    /** The row `show` has an episode that members see. */
    private const string HAS_EPISODES = 'EXISTS (SELECT 1 FROM podcast_episodes episode ' . PodcastRows::KNOWN . ' WHERE episode.show_id = show.id AND ' . PodcastRows::LISTED . ')';

    public function __construct(
        private Connection $connection,
        private EpisodeTimelineQuery $timelines,
    ) {}

    #[\Override]
    public function shows(ShowListing $listing, LibraryReadScope $scope): SearchResult
    {
        [$named, $parameters] = AudiobookRows::named('show.search_key', $listing->options->getQuery());
        $parameters += ['library' => $listing->library?->toString(), 'libraries' => $scope->getLibraryIds(), 'playable' => true];
        $from = "FROM podcast_shows show WHERE {$named} AND " . self::inScope($scope, 'show') . ' AND ' . self::inLibrary($listing->library, 'show') . ' AND ' . self::HAS_EPISODES;
        $newest = '(SELECT episode.published_at FROM podcast_episodes episode ' . PodcastRows::KNOWN . ' WHERE episode.show_id = show.id AND ' . PodcastRows::LISTED
            . ' ORDER BY episode.published_at DESC LIMIT 1)';
        $order = match ($listing->order) {
            ShowOrder::Title => 'show.title, show.id',
            ShowOrder::TitleDescending => 'show.title DESC, show.id DESC',
            ShowOrder::Latest => "{$newest} DESC, show.id",
        };
        /** @var list<ShowRow> $rows */
        $rows = $this->rows(
            'SELECT ' . PodcastRows::SHOW_COLUMNS . ', picked.total ' . PodcastRows::SHOWS
            . " JOIN (SELECT show.id, row_number() OVER (ORDER BY {$order}) AS place, count(*) OVER () AS total {$from} ORDER BY place LIMIT :limit OFFSET :offset) picked"
            . ' ON picked.id = show.id ORDER BY picked.place',
            $parameters + ['limit' => $listing->options->getLimit(), 'offset' => $listing->options->getOffset()],
        );

        return SearchResult::create(array_map(PodcastRows::show(...), $rows), $this->total($rows, $listing->options, "SELECT count(*) AS total {$from}", $parameters));
    }

    #[\Override]
    public function show(PublicId $id, LibraryReadScope $scope, Uuid $member): ?HeardShow
    {
        /** @var (ShowRow&array{oldest_first: bool, speed: ?int, notify: bool, is_followed: bool, is_own: ?bool, unanswered_since: ?string})|null $row */
        $row = $this->rows(
            'SELECT ' . PodcastRows::SHOW_COLUMNS . ', show.description, COALESCE(choice.oldest_first, FALSE) AS oldest_first, choice.speed, COALESCE(choice.notify, FALSE) AS notify,'
            . " feed.show_id IS NOT NULL AS is_followed, feed.added_by = :member AS is_own, CASE WHEN feed.failing_since < now() - INTERVAL '1 day' THEN feed.failing_since END AS unanswered_since "
            . PodcastRows::SHOWS . ' LEFT JOIN podcast_feeds feed ON feed.show_id = show.id LEFT JOIN podcast_show_choices choice ON choice.show_id = show.id AND choice.user_id = :member'
            . ' WHERE show.public_id = :id AND held.episodes > 0 AND ' . self::inScope($scope, 'show'),
            ['id' => $id->toString(), 'member' => $member->toString(), 'libraries' => $scope->getLibraryIds(), 'playable' => true],
        )[0] ?? null;

        return $row === null ? null : new HeardShow(
            PodcastRows::show($row),
            new ShowChoice($row['oldest_first'], $row['speed'] === null ? null : new ListeningSpeed($row['speed']), $row['notify']),
            $row['is_followed'] ? new FollowedFeed($row['is_own'] === true, $row['unanswered_since'] === null ? null : new DateTimeImmutable($row['unanswered_since'])) : null,
        );
    }

    #[\Override]
    public function episodesOf(PublicId $show, SearchOptions $options, LibraryReadScope $scope, Uuid $member): ?SearchResult
    {
        /** @var array{id: string, oldest_first: bool, undated: bool}|null $row */
        $row = $this->rows(
            'SELECT show.id, COALESCE(choice.oldest_first, FALSE) AS oldest_first, ' . PodcastRows::UNDATED . ' AS undated FROM podcast_shows show'
            . ' LEFT JOIN podcast_show_choices choice ON choice.show_id = show.id AND choice.user_id = :member'
            . ' WHERE show.public_id = :show AND ' . self::HAS_EPISODES . ' AND ' . self::inScope($scope, 'show'),
            ['show' => $show->toString(), 'member' => $member->toString(), 'libraries' => $scope->getLibraryIds()],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        [$named, $parameters] = AudiobookRows::named('episode.search_key', $options->getQuery());

        return $this->page(
            self::LISTED . "episode.show_id = :show AND {$named}",
            PodcastRows::order($row['oldest_first'], $row['undated']),
            $parameters + ['show' => $row['id']],
            $options,
            $member,
        );
    }

    #[\Override]
    public function episodes(SearchOptions $options, LibraryReadScope $scope, Uuid $member, ?PublicId $library = null): SearchResult
    {
        [$named, $parameters] = AudiobookRows::named("(episode.search_key || ' ' || show.search_key)", $options->getQuery());

        return $this->page(
            self::LISTED . "{$named} AND " . self::inScope($scope, 'episode') . ' AND ' . self::inLibrary($library, 'episode'),
            'episode.published_at DESC, episode.id DESC',
            $parameters + ['library' => $library?->toString(), 'libraries' => $scope->getLibraryIds()],
            $options,
            $member,
        );
    }

    #[\Override]
    public function episode(PublicId $id, LibraryReadScope $scope, Uuid $member): ?ListenedEpisodeDetail
    {
        /** @var (EpisodeRow&ListeningRow)|null $row */
        $row = $this->rows(
            'SELECT ' . PodcastRows::EPISODE_COLUMNS . ', episode.description, ' . PodcastRows::LISTENING_COLUMNS . ' ' . PodcastRows::EPISODES . ' ' . PodcastRows::KNOWN . ' ' . PodcastRows::LISTENING
            . ' WHERE episode.public_id = :id AND ' . PodcastRows::LISTED . ' AND ' . self::inScope($scope, 'episode'),
            ['id' => $id->toString(), 'member' => $member->toString(), 'libraries' => $scope->getLibraryIds()],
        )[0] ?? null;

        return $row === null ? null : new ListenedEpisodeDetail(self::listened($row), $this->timelines->chapters($row['id'], $row['length_ms']));
    }

    #[\Override]
    public function continueListening(SearchOptions $options, LibraryReadScope $scope, Uuid $member): SearchResult
    {
        // The rows of two episodes are compared, so the day keeps its place in them where it does not count.
        $day = "CASE WHEN dates.undated THEN CAST('-infinity' AS date) ELSE episode.published_on END";
        $order = implode(', ', [$day, ...PodcastRows::ORDER]);
        $lastOrder = str_replace('episode.', 'finished.', $order);
        $known = PodcastRows::KNOWN;
        $listed = PodcastRows::LISTED;
        $undated = PodcastRows::UNDATED;
        $inScope = self::inScope($scope, 'episode');
        $offered = <<<SQL
            WITH started AS (
                SELECT episode.id, episode.show_id, listening.observed_at AS heard_at
                FROM listening_positions listening
                JOIN podcast_episodes episode ON episode.id = listening.podcast_episode_id
                {$known}
                WHERE listening.user_id = :member AND listening.time_ms IS NOT NULL AND {$listed} AND {$inScope}
            ), offered AS (
                SELECT started.id, started.heard_at, FALSE AS is_next
                FROM started
                UNION ALL
                SELECT next.id, last.finished_at, TRUE
                FROM podcast_show_choices choice
                JOIN podcast_shows show ON show.id = choice.show_id
                CROSS JOIN LATERAL (SELECT {$undated} AS undated) dates
                CROSS JOIN LATERAL (
                    SELECT listening.finished_at, ROW({$lastOrder}) AS place
                    FROM podcast_episodes finished
                    JOIN listening_positions listening ON listening.podcast_episode_id = finished.id AND listening.user_id = :member
                    WHERE finished.show_id = show.id AND listening.finished_at IS NOT NULL
                    ORDER BY listening.finished_at DESC, finished.id DESC
                    LIMIT 1
                ) last
                CROSS JOIN LATERAL (
                    SELECT episode.id
                    FROM podcast_episodes episode
                    {$known}
                    WHERE episode.show_id = show.id AND {$listed} AND {$inScope}
                        AND ROW({$order}) > last.place
                        AND NOT EXISTS (
                            SELECT 1 FROM listening_positions heard
                            WHERE heard.podcast_episode_id = episode.id AND heard.user_id = :member AND heard.finished_at IS NOT NULL
                        )
                    ORDER BY {$order}
                    LIMIT 1
                ) next
                WHERE choice.user_id = :member AND choice.oldest_first AND NOT EXISTS (SELECT 1 FROM started WHERE started.show_id = show.id)
            )
            SQL;
        $parameters = ['member' => $member->toString(), 'libraries' => $scope->getLibraryIds()];
        $rows = $this->rows(
            "{$offered} SELECT " . PodcastRows::EPISODE_COLUMNS . ', ' . PodcastRows::LISTENING_COLUMNS . ', offered.is_next, count(*) OVER () AS total ' . PodcastRows::EPISODES . ' ' . PodcastRows::LISTENING
            . ' JOIN offered ON offered.id = episode.id ORDER BY offered.heard_at DESC, episode.id LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(array_map(self::listened(...), $rows), $this->total($rows, $options, "{$offered} SELECT count(*) AS total FROM offered", $parameters));
    }

    /**
     * Picks the episodes of the page before it builds their rows. The total comes from the same pass over
     * the episodes, because the look at their files is what costs the time.
     *
     * @param string               $from       up to the conditions, with the rows `episode` and `show`
     * @param array<string, mixed> $parameters
     */
    private function page(string $from, string $order, array $parameters, SearchOptions $options, Uuid $member): SearchResult
    {
        $rows = $this->rows(
            'SELECT ' . PodcastRows::EPISODE_COLUMNS . ', ' . PodcastRows::LISTENING_COLUMNS . ', picked.total ' . PodcastRows::EPISODES . ' ' . PodcastRows::LISTENING
            . " JOIN (SELECT episode.id, count(*) OVER () AS total {$from} ORDER BY {$order} LIMIT :limit OFFSET :offset) picked ON picked.id = episode.id ORDER BY {$order}",
            $parameters + ['member' => $member->toString(), 'limit' => $options->getLimit(), 'offset' => $options->getOffset()],
        );

        return SearchResult::create(array_map(self::listened(...), $rows), $this->total($rows, $options, "SELECT count(*) AS total {$from}", $parameters));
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

    /** @param array<string, mixed> $row */
    private static function listened(array $row): ListenedEpisode
    {
        /** @var EpisodeRow&ListeningRow&array{is_next?: bool} $row */
        return new ListenedEpisode(
            PodcastRows::episode($row),
            AudiobookRows::listening($row, new BookTimeline([$row['public_id'] => $row['length_ms']])),
            $row['is_next'] ?? false,
        );
    }

    /** A condition with the parameter `libraries`, a list of strings. */
    private static function inScope(LibraryReadScope $scope, string $row): string
    {
        return match (true) {
            $scope->isUnrestricted() => 'TRUE',
            $scope->getLibraryIds() === [] => 'FALSE',
            default => "{$row}.library_id IN (:libraries)",
        };
    }

    /** A condition with the parameter `library`. */
    private static function inLibrary(?PublicId $library, string $row): string
    {
        return $library === null ? 'TRUE' : "{$row}.library_id = (SELECT id FROM libraries WHERE public_id = :library)";
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        return $this->connection->fetchAllAssociative($sql, $parameters, ['libraries' => ArrayParameterType::STRING, 'playable' => Types::BOOLEAN]);
    }
}
