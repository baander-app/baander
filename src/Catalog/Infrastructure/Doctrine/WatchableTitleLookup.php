<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Catalog\Application\Dto\WatchableTarget;
use App\Catalog\Application\Dto\WatchableTargets;
use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\NoActiveTransaction;

/**
 * @phpstan-type HeldTitle array{parent_id: string, library_id: string, target_id: string, kind: string, parent_kind?: string}
 * @phpstan-type Link array{target_id: string, placement_id: string, season_id: string|null, video_id: string, video_public_id: string, duration: int|string|null, season_number?: int|string|null}
 */
final readonly class WatchableTitleLookup implements WatchableTitlePortInterface
{
    /** Keeps the lock apart from the other advisory locks. */
    private const int VIEWING_LOCK_SEED = 20270101190000;

    public function __construct(
        private Connection $connection,
        private LibraryReadScopeProviderInterface $scopes,
        private VideoAvailabilityPortInterface $availability,
    ) {}

    public function forProgress(Uuid $memberId, PublicId $videoId, string $kind, PublicId $titleId): ?WatchableVideo
    {
        if (!in_array($kind, ['episode', 'movie', 'extra'], true)) {
            return null;
        }
        $parent = $this->lockedParent($memberId, $kind, $titleId);
        if ($parent === null) {
            return null;
        }
        $links = $this->links($parent, $videoId);
        $available = $this->availableVideos($links, $parent['library_id']);
        $selected = array_filter($links, static fn (array $link): bool => $link['video_public_id'] === $videoId->toString() && isset($available[$link['video_id']]))
            |> array_values(...);
        $origin = array_find($selected, static fn (array $link): bool => $link['target_id'] === $parent['target_id']);
        if ($origin === null) {
            return null;
        }
        $targets = $kind === 'extra' ? [] : $this->targets($selected, $kind);
        $duration = $selected[0]['duration'];
        $lastEpisode = null;
        if ($kind === 'episode') {
            foreach ($selected as $link) {
                if ($link['season_number'] === null || (int) $link['season_number'] !== 0) {
                    $lastEpisode = Uuid::fromString($link['target_id']);
                }
            }
        }

        return new WatchableVideo(
            Uuid::fromString($selected[0]['video_id']),
            $duration === null ? null : (float) $duration,
            $targets,
            Uuid::fromString($origin['placement_id']),
            $kind === 'episode' ? Uuid::fromString($parent['target_id']) : null,
            $kind === 'movie' ? Uuid::fromString($parent['target_id']) : null,
            $kind === 'episode' ? Uuid::fromString($parent['parent_id']) : null,
            $lastEpisode,
        );
    }

    public function forMark(Uuid $memberId, string $kind, PublicId $titleId): ?WatchableTargets
    {
        if (!in_array($kind, ['episode', 'season', 'series', 'movie'], true)) {
            return null;
        }
        $parent = $this->lockedParent($memberId, $kind, $titleId);
        if ($parent === null) {
            return null;
        }
        $links = $this->links($parent, selectedOnly: true);
        $available = $this->availableVideos($links, $parent['library_id']);
        $ownedLinks = array_filter($links, static fn (array $link): bool => isset($available[$link['video_id']]))
            |> array_values(...);
        if ($ownedLinks === []) {
            return null;
        }
        $targetKind = $kind === 'movie' ? 'movie' : 'episode';
        $targets = $this->targets($ownedLinks, $targetKind);
        $ownedIds = array_map(static fn (WatchableTarget $target): string => $target->id->toString(), $targets);
        $owned = array_fill_keys($ownedIds, true);
        $videos = [];
        foreach ($links as $link) {
            if (isset($owned[$link['target_id']])) {
                $videos[$link['video_id']] = Uuid::fromString($link['video_id']);
            }
        }

        return new WatchableTargets($targets, array_values($videos));
    }

    public function lockTitlesOf(Uuid $videoId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw NoActiveTransaction::new();
        }
        foreach (['movies' => 'movie_id', 'tv_series' => 'series_id'] as $table => $column) {
            $this->connection->executeQuery(
                "SELECT id FROM {$table} WHERE id IN (SELECT {$column} FROM video_placements WHERE video_id = :video) ORDER BY id FOR KEY SHARE",
                ['video' => $videoId->toString()],
            )->free();
        }
    }

    public function forVideo(Uuid $memberId, Uuid $videoId): ?WatchableTargets
    {
        // Ordered by movie or series, so two callers lock shared parents in the same order.
        /** @var list<array{kind: 'episode'|'movie', parent_id: string, title_id: string}> $titles */
        $titles = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT 'movie' AS kind, placement.movie_id AS parent_id, movie.public_id AS title_id
            FROM video_placements placement
            JOIN movies movie ON movie.id = placement.movie_id
            WHERE placement.video_id = :video AND placement.extra_kind IS NULL
            UNION
            SELECT 'episode', placement.series_id, episode.public_id
            FROM video_placements placement
            JOIN video_placement_episode link ON link.placement_id = placement.id
            JOIN tv_episodes episode ON episode.id = link.episode_id AND episode.series_id = placement.series_id
            WHERE placement.video_id = :video AND placement.extra_kind IS NULL
            ORDER BY parent_id, title_id
            SQL, ['video' => $videoId->toString()]);

        $targets = [];
        $videos = [];
        foreach ($titles as $title) {
            $owned = $this->forMark($memberId, $title['kind'], PublicId::fromString($title['title_id']));
            if ($owned === null) {
                continue;
            }
            foreach ($owned->targets as $target) {
                $targets[$target->kind . ':' . $target->id->toString()] = $target;
            }
            foreach ($owned->videoIds as $video) {
                $videos[$video->toString()] = $video;
            }
        }

        return $targets === [] ? null : new WatchableTargets(array_values($targets), array_values($videos));
    }

    /**
     * Locks the title FOR KEY SHARE, for which its deletion waits, and a match does not. A match that moves files between
     * the episodes or merges some waits for the shared lock, so that episodes and files stay as they are read after it.
     * What one member writes about one title takes turns, because those writes lock the member's rows in different orders.
     *
     * @return HeldTitle|null
     */
    private function lockedParent(Uuid $memberId, string $kind, PublicId $titleId): ?array
    {
        if (!$this->connection->isTransactionActive()) {
            throw NoActiveTransaction::new();
        }
        $before = $this->title($kind, $titleId);
        if ($before === null || !$this->scopes->forUser($memberId)->allows(Uuid::fromString($before['library_id']))) {
            return null;
        }
        $table = ($before['parent_kind'] ?? $kind) === 'movie' ? 'movies' : 'tv_series';
        if ($this->connection->fetchOne('SELECT id FROM ' . $table . ' WHERE id = :id FOR KEY SHARE', ['id' => $before['parent_id']]) === false) {
            return null;
        }
        EpisodeMoveLock::share($this->connection, Uuid::fromString($before['parent_id']));
        // DQL has no advisory lock, and before the first write there is no row of the member to lock.
        $this->connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:viewing, ' . self::VIEWING_LOCK_SEED . '))',
            ['viewing' => $memberId->toString() . ':' . $before['parent_id']],
        )->free();
        $after = $this->title($kind, $titleId, $before['parent_id']);

        return $after !== null && $this->scopes->forUser($memberId)->allows(Uuid::fromString($after['library_id'])) ? $after : null;
    }

    /**
     * @param string|null $parentId of the movie or series that it must belong to
     *
     * @return HeldTitle|null
     */
    private function title(string $kind, PublicId $titleId, ?string $parentId = null): ?array
    {
        $sql = match ($kind) {
            'movie' => 'SELECT id AS parent_id, library_id, id AS target_id FROM movies WHERE public_id = :title',
            'series' => 'SELECT id AS parent_id, library_id, id AS target_id FROM tv_series WHERE public_id = :title',
            'season' => 'SELECT series.id AS parent_id, series.library_id, season.id AS target_id FROM tv_seasons season JOIN tv_series series ON series.id = season.series_id WHERE season.public_id = :title',
            'episode' => <<<'SQL'
                SELECT series.id AS parent_id, series.library_id, episode.id AS target_id
                FROM tv_episodes episode JOIN tv_series series ON series.id = episode.series_id
                WHERE episode.retired = FALSE AND episode.id = COALESCE(
                    (SELECT id FROM tv_episodes WHERE public_id = :title),
                    (SELECT episode_id FROM merged_tv_episodes WHERE public_id = :title)
                )
                SQL,
            'extra' => <<<'SQL'
                SELECT placement.id AS target_id, placement.library_id,
                  COALESCE(placement.movie_id, placement.series_id) AS parent_id,
                  CASE WHEN placement.movie_id IS NOT NULL THEN 'movie' ELSE 'series' END AS parent_kind
                FROM video_placements placement
                LEFT JOIN movies movie ON movie.id = placement.movie_id
                LEFT JOIN tv_series series ON series.id = placement.series_id
                WHERE placement.public_id = :title AND placement.extra_kind IS NOT NULL
                  AND placement.library_id = COALESCE(movie.library_id, series.library_id)
                SQL,
            default => null,
        };
        $row = $sql === null ? false : $this->connection->fetchAssociative($sql, ['title' => $titleId->toString()]);

        return $row === false || ($parentId !== null && $row['parent_id'] !== $parentId) ? null : $row + ['kind' => $kind];
    }

    /**
     * @param HeldTitle $parent
     * @return list<Link>
     */
    private function links(array $parent, ?PublicId $videoId = null, bool $selectedOnly = false): array
    {
        $parameters = ['parent' => $parent['parent_id'], 'library' => $parent['library_id']];
        $filter = '';
        if ($videoId !== null) {
            $filter = ' AND video.public_id = :video';
            $parameters['video'] = $videoId->toString();
        }
        if ($parent['kind'] === 'extra') {
            $parameters['placement'] = $parent['target_id'];
            return $this->connection->fetchAllAssociative(<<<'SQL'
                SELECT placement.id AS target_id, placement.id AS placement_id, NULL AS season_id, video.id AS video_id, video.public_id AS video_public_id, video.duration
                FROM video_placements placement JOIN videos video ON video.id = placement.video_id
                WHERE placement.id = :placement AND placement.library_id = :library AND placement.extra_kind IS NOT NULL
                  AND (placement.movie_id = :parent OR placement.series_id = :parent)
                SQL . $filter, $parameters);
        }
        if ($parent['kind'] === 'movie') {
            return $this->connection->fetchAllAssociative(<<<'SQL'
                SELECT placement.movie_id AS target_id, placement.id AS placement_id, NULL AS season_id, video.id AS video_id, video.public_id AS video_public_id, video.duration
                FROM video_placements placement JOIN videos video ON video.id = placement.video_id
                WHERE placement.movie_id = :parent AND placement.library_id = :library AND placement.extra_kind IS NULL
                SQL . $filter . ' ORDER BY placement.sort_order, placement.id', $parameters);
        }

        if ($selectedOnly && in_array($parent['kind'], ['episode', 'season'], true)) {
            $filter .= $parent['kind'] === 'episode' ? ' AND episode.id = :target' : ' AND episode.season_id = :target';
            $parameters['target'] = $parent['target_id'];
        }

        return $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT episode.id AS target_id, placement.id AS placement_id, episode.season_id, season.season_number, video.id AS video_id, video.public_id AS video_public_id, video.duration
            FROM video_placements placement
            JOIN videos video ON video.id = placement.video_id
            JOIN video_placement_episode link ON link.placement_id = placement.id
            JOIN tv_episodes episode ON episode.id = link.episode_id AND episode.series_id = :parent AND episode.retired = FALSE
            LEFT JOIN tv_seasons season ON season.id = episode.season_id AND season.series_id = episode.series_id
            WHERE placement.series_id = :parent AND placement.library_id = :library AND placement.extra_kind IS NULL
            SQL . $filter . ' ORDER BY CASE WHEN season.season_number = 0 THEN 1 ELSE 0 END, season.season_number, episode.episode_number, episode.absolute_number, episode.air_date, episode.public_id, placement.sort_order, placement.id, link.sort_order', $parameters);
    }

    /**
     * @param list<Link> $links
     * @return array<string, true>
     */
    private function availableVideos(array $links, string $libraryId): array
    {
        $videos = [];
        foreach ($links as $link) {
            $videos[$link['video_id']] = Uuid::fromString($link['video_id']);
        }
        $library = Uuid::fromString($libraryId);
        $scope = LibraryReadScope::restricted([$library]);
        $paths = $this->availability->availablePaths(array_values($videos), $scope);
        $availableIds = array_keys($paths);

        return array_fill_keys($availableIds, true);
    }

    /**
     * @param list<array{target_id: string}> $links
     * @param 'episode'|'movie' $kind
     * @return list<WatchableTarget>
     */
    private function targets(array $links, string $kind): array
    {
        $targets = [];
        foreach ($links as $link) {
            $targets[$link['target_id']] = new WatchableTarget($kind, Uuid::fromString($link['target_id']));
        }

        return array_values($targets);
    }
}
