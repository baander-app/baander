<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Query;

use App\Activity\Application\Port\ViewingHistoryReadInterface;
use App\Activity\Application\Port\ViewingStatePortInterface;
use App\Catalog\Application\Dto\ViewingTimestamp;
use App\Catalog\Application\Port\EpisodeTimelineReadInterface;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Doctrine\DBAL\ParameterType;

/**
 * @phpstan-import-type ResumeHistory from ViewingHistoryReadInterface
 * @phpstan-import-type ViewingRow from MemberViewingReadInterface
 * @phpstan-import-type ViewingPage from MemberViewingReadInterface
 * @phpstan-import-type FileLink from VideoWorkAvailability
 * @phpstan-type TitleRow array{id:string,public_id:string,name:string,poster_url:?string,library_id:string,series_id:?string,season_id:?string,series_name:?string,season_number:?int,episode_number:?int,absolute_number:?int,air_date:?string,placement_public_id?:string,video_id?:string,video_public_id?:string}
 */
final readonly class MemberViewingReadQuery implements MemberViewingReadInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private Connection $connection,
        private ViewingHistoryReadInterface $history,
        private ViewingStatePortInterface $viewing,
        private VideoWorkAvailability $availability,
        private EpisodeTimelineReadInterface $timelines,
        private SystemSettingsPortInterface $settings,
        private ClockInterface $clock,
        private VideoAvailabilityPortInterface $resumeAvailability,
    ) {}

    /** @phpstan-impure */
    public function continueWatching(Uuid $memberId, LibraryReadScope $scope, ?string $kind = null, int $offset = 0, int $limit = 20): array
    {
        $rows = (function () use ($memberId, $scope, $kind): iterable {
            foreach ($this->resumeRows($memberId, $scope, $kind) as $resume) {
                yield $resume['row'];
            }
        })();
        return self::boundedPage($rows, $offset, $limit);
    }

    /** @phpstan-impure */
    public function upNext(Uuid $memberId, LibraryReadScope $scope, int $offset = 0, int $limit = 20): array
    {
        $days = max(1, (int) $this->settings->get(ViewingHistoryReadInterface::UP_NEXT_EXPIRY_DAYS));
        $cutoff = $this->clock->now()->modify(sprintf('-%d days', $days));
        $batchSize = min(self::BATCH_SIZE, max(1, $offset + $limit + 1));
        $rows = (function () use ($memberId, $scope, $cutoff, $days, $batchSize): iterable {
            $inProgress = null;
            for ($batchOffset = 0; ; $batchOffset += $batchSize) {
                $batch = $this->history->series($memberId, $batchOffset, $batchSize, $cutoff);
                $anchors = $this->anchors(array_column($batch, 'completedEpisodeId'), $scope);
                if ($batch !== []) {
                    $inProgress ??= $this->seriesWithResumes($memberId, $scope);
                }
                foreach ($batch as $progress) {
                    $anchor = $anchors[$progress['completedEpisodeId']] ?? null;
                    if ($anchor === null || $anchor['series_id'] !== $progress['seriesId'] || isset($inProgress[$progress['seriesId']])) {
                        continue;
                    }
                    $next = $this->nextEpisode($memberId, $scope, $anchor, inclusive: true);
                    if ($next === null) {
                        continue;
                    }
                    $row = $next['row'];
                    $row['lastPlayedAt'] = ViewingTimestamp::format($progress['lastPlayedAt']);
                    $expires = new \DateTimeImmutable($progress['lastPlayedAt'])->modify(sprintf('+%d days', $days));
                    $row['expiresAt'] = ViewingTimestamp::format($expires);
                    yield $row;
                }
                if (count($batch) < $batchSize) {
                    return;
                }
            }
        })();
        return self::boundedPage($rows, $offset, $limit);
    }

    /**
     * @param list<string|null> $ids
     * @return array<string,TitleRow>
     */
    private function anchors(array $ids, LibraryReadScope $scope): array
    {
        $ids = array_filter($ids) |> array_values(...);
        if ($ids === []) {
            return [];
        }
        $result = [];
        $rows = $this->connection->fetchAllAssociative(self::episodeSelect() . ' WHERE e.id IN (:ids) AND e.retired = FALSE', ['ids' => $ids], ['ids' => ArrayParameterType::STRING]);
        foreach ($rows as $row) {
            if ($scope->allows(Uuid::fromString($row['library_id']))) {
                $result[$row['id']] = $row;
            }
        }
        return $result;
    }

    /** @return array<string,true> */
    private function seriesWithResumes(Uuid $memberId, LibraryReadScope $scope): array
    {
        $result = [];
        $size = ViewingHistoryReadInterface::MAX_RESUME_BATCH_SIZE;
        for ($offset = 0; ; $offset += $size) {
            $batch = $this->history->resumes($memberId, $offset, $size, 'episode');
            if ($batch === []) {
                return $result;
            }
            $bindings = $this->connection->fetchAllAssociative(
                <<<'SQL'
                    SELECT p.id AS placement_id, p.video_id, p.library_id, e.id AS episode_id, e.series_id
                    FROM video_placements p
                    JOIN video_placement_episode link ON link.placement_id = p.id
                    JOIN tv_episodes e ON e.id = link.episode_id AND e.series_id = p.series_id
                    JOIN tv_series s ON s.id = e.series_id AND s.library_id = p.library_id
                    WHERE p.id IN (:placements) AND e.id IN (:episodes)
                      AND p.extra_kind IS NULL AND e.retired = FALSE
                    SQL,
                ['placements' => array_column($batch, 'placementId'), 'episodes' => array_column($batch, 'episodeId')],
                ['placements' => ArrayParameterType::STRING, 'episodes' => ArrayParameterType::STRING],
            );
            $byOrigin = [];
            foreach ($bindings as $binding) {
                if (!isset($result[$binding['series_id']]) && $scope->allows(Uuid::fromString($binding['library_id']))) {
                    $byOrigin[$binding['placement_id'] . ':' . $binding['episode_id']] = $binding;
                }
            }
            $videos = [];
            $candidates = [];
            foreach ($batch as $resume) {
                $binding = $byOrigin[$resume['placementId'] . ':' . $resume['episodeId']] ?? null;
                if ($binding !== null && $binding['video_id'] === $resume['videoId']) {
                    $candidates[] = $binding;
                    $videos[$binding['library_id']][$binding['video_id']] = Uuid::fromString($binding['video_id']);
                }
            }
            foreach ($videos as $libraryId => $ids) {
                $available = $this->resumeAvailability->forVideos(array_values($ids), LibraryReadScope::restricted([Uuid::fromString($libraryId)]));
                foreach ($candidates as $candidate) {
                    if ($candidate['library_id'] === $libraryId && ($available[$candidate['video_id']] ?? false)) {
                        $result[$candidate['series_id']] = true;
                    }
                }
            }
            if (count($batch) < $size) {
                return $result;
            }
        }
    }

    /** @phpstan-impure */
    public function successor(Uuid $memberId, PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope): ?array
    {
        $source = $this->episodeByPublicId($episodeId, $scope);
        if ($source === null) {
            return null;
        }
        $files = $this->availability->files('episode', [$source['id'] => $source['library_id']]);
        $sourceFile = array_find($files[$source['id']] ?? [], static fn (array $file): bool => $file['public_id'] === $videoId->toString());
        if ($sourceFile === null) {
            return null;
        }
        $timeline = $this->timelines->forPlayback($episodeId, $videoId, $scope);
        if ($timeline === null) {
            return null;
        }
        $next = $this->nextEpisode($memberId, $scope, $source, preferredVideo: $videoId->toString());
        $start = null;
        if ($next !== null && $next['row']['videoId'] === $videoId->toString()) {
            foreach ($timeline['ranges'] as $range) {
                if ($range['episodePublicId'] === $next['row']['titleId']) {
                    $start = $range['startMs'] / 1000;
                    break;
                }
            }
        }

        $last = $this->connection->fetchAssociative(
            self::episodeSelect() . ' JOIN video_placement_episode link ON link.episode_id = e.id JOIN video_placements p ON p.id = link.placement_id JOIN videos v ON v.id = p.video_id WHERE e.series_id = :series AND e.retired = FALSE AND p.series_id = e.series_id AND p.library_id = s.library_id AND p.extra_kind IS NULL AND v.public_id = :video AND (season.season_number IS NULL OR season.season_number <> 0) ORDER BY season.season_number DESC NULLS FIRST, e.episode_number DESC NULLS FIRST, e.absolute_number DESC NULLS FIRST, e.air_date DESC NULLS FIRST, e.public_id DESC LIMIT 1',
            ['series' => $source['series_id'], 'video' => $videoId->toString()],
        );
        $endSource = $last === false ? $source : $last;
        $endNext = $this->nextEpisode($memberId, $scope, $endSource);

        return [
            'sourceDurationSeconds' => $sourceFile['duration'] === null ? null : (float) $sourceFile['duration'],
            'fileEndSourceEpisodeId' => $endSource['public_id'],
            'fileEndSuccessor' => $endNext['row'] ?? null,
            'sourceEpisodeId' => $episodeId->toString(),
            'sourceVideoId' => $videoId->toString(),
            'fileHash' => $timeline['fileHash'],
            'creditsStartSeconds' => $timeline['creditsStartMs'] === null ? null : $timeline['creditsStartMs'] / 1000,
            'successor' => $next['row'] ?? null,
            'successorStartSeconds' => $start,
        ];
    }

    /** @phpstan-impure */
    public function followingEpisodes(PublicId $episodeId, PublicId $videoId, LibraryReadScope $scope, int $limit): array
    {
        $source = $limit < 1 ? null : $this->episodeByPublicId($episodeId, $scope);
        if ($source === null) {
            return [];
        }
        $seriesPoster = $this->connection->fetchOne('SELECT poster_url FROM tv_series WHERE id = :series', ['series' => $source['series_id']]);
        $following = [];
        $playing = $videoId->toString();
        foreach ($this->episodesAfter($scope, $source) as $batch) {
            foreach ($batch as ['episode' => $episode, 'versions' => $versions]) {
                if (array_any($versions, static fn (array $file): bool => $file['public_id'] === $playing)) {
                    continue;
                }
                $playing = $versions[0]['public_id'];
                $following[] = [
                    'episodeId' => PublicId::fromString($episode['public_id']),
                    'videoId' => PublicId::fromString($playing),
                    'videoUuid' => Uuid::fromString($versions[0]['video_id']),
                    'title' => $episode['name'],
                    'seriesTitle' => $episode['series_name'],
                    'artwork' => $episode['poster_url'] ?? (is_string($seriesPoster) ? $seriesPoster : null),
                ];
                if (count($following) === $limit) {
                    return $following;
                }
            }
        }
        return $following;
    }

    /** @return iterable<array{row:ViewingRow,seriesId:?string}> */
    private function resumeRows(Uuid $memberId, LibraryReadScope $scope, ?string $kind, int $batchSize = self::BATCH_SIZE): iterable
    {
        $seen = [];
        for ($offset = 0; ; $offset += $batchSize) {
            $batch = $this->history->resumes($memberId, $offset, $batchSize, $kind);
            foreach ($this->resumeBatch($batch, $scope, $kind) as $resume) {
                $key = $resume['row']['titleKind'] . ':' . $resume['row']['titleId'];
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    yield $resume;
                }
            }
            if (count($batch) < $batchSize) {
                return;
            }
        }
    }

    /**
     * @param list<ResumeHistory> $batch
     * @return iterable<array{row:ViewingRow,seriesId:?string}>
     */
    private function resumeBatch(array $batch, LibraryReadScope $scope, ?string $kind): iterable
    {
        $metadata = [];
        $videosByLibrary = [];
        foreach (['episode', 'movie'] as $titleKind) {
            if ($kind !== null && $kind !== $titleKind) {
                continue;
            }
            $selected = array_values(array_filter($batch, static fn (array $resume): bool => $resume[$titleKind . 'Id'] !== null));
            $titles = $this->resumeTitles($selected, $titleKind, $scope);
            $metadata[$titleKind] = $titles;
            foreach ($titles as $title) {
                if (!isset($title['video_id'])) {
                    continue;
                }
                $videosByLibrary[$title['library_id']][$title['video_id']] = Uuid::fromString($title['video_id']);
            }
        }
        $available = [];
        foreach ($videosByLibrary as $libraryId => $videos) {
            $available[$libraryId] = $this->resumeAvailability->forVideos(array_values($videos), LibraryReadScope::restricted([Uuid::fromString($libraryId)]));
        }
        foreach ($batch as $resume) {
            $titleKind = $resume['episodeId'] !== null ? 'episode' : 'movie';
            $id = $resume[$titleKind . 'Id'];
            $title = $id === null ? null : ($metadata[$titleKind][$id . ':' . $resume['placementId']] ?? null);
            if ($title === null || !isset($title['video_id'], $title['video_public_id']) || $title['video_id'] !== $resume['videoId'] || !($available[$title['library_id']][$resume['videoId']] ?? false)) {
                continue;
            }
            $row = self::row($title, $titleKind, $title['video_public_id'], $resume['positionSeconds']);
            $row['lastPlayedAt'] = ViewingTimestamp::format($resume['lastPlayedAt']);
            yield ['row' => $row, 'seriesId' => $title['series_id']];
        }
    }

    /**
     * @param list<ResumeHistory> $batch
     * @return array<string,TitleRow>
     */
    private function resumeTitles(array $batch, string $kind, LibraryReadScope $scope): array
    {
        if ($batch === []) {
            return [];
        }
        $placements = array_column($batch, 'placementId');
        $titleIds = array_column($batch, $kind . 'Id');
        if ($kind === 'episode') {
            $sql = self::episodeSelect('p.id AS placement_id, p.public_id AS placement_public_id, p.video_id, v.public_id AS video_public_id, ')
                . ' JOIN video_placement_episode link ON link.episode_id = e.id JOIN video_placements p ON p.id = link.placement_id AND p.series_id = e.series_id AND p.library_id = s.library_id';
        } else {
            $sql = 'SELECT m.id, m.public_id, m.title AS name, m.poster_url, m.library_id, NULL AS series_id, NULL AS season_id, NULL AS series_name, NULL AS season_number, NULL AS episode_number, NULL AS absolute_number, NULL AS air_date, p.id AS placement_id, p.public_id AS placement_public_id, p.video_id, v.public_id AS video_public_id FROM movies m JOIN video_placements p ON p.movie_id = m.id AND p.library_id = m.library_id';
        }
        $sql .= ' JOIN videos v ON v.id = p.video_id WHERE p.id IN (:placements) AND p.extra_kind IS NULL' . ($kind === 'episode' ? ' AND e.retired = FALSE AND e.id IN (:titles)' : ' AND m.id IN (:titles)');
        $rows = $this->connection->fetchAllAssociative($sql, ['placements' => $placements, 'titles' => $titleIds], ['placements' => ArrayParameterType::STRING, 'titles' => ArrayParameterType::STRING]);
        $result = [];
        foreach ($rows as $row) {
            if ($scope->allows(Uuid::fromString($row['library_id']))) {
                $result[$row['id'] . ':' . $row['placement_id']] = $row;
            }
        }

        return $result;
    }

    /**
     * @param TitleRow $anchor
     * @return array{row:ViewingRow,seriesId:string}|null
     */
    private function nextEpisode(Uuid $memberId, LibraryReadScope $scope, array $anchor, bool $inclusive = false, ?string $preferredVideo = null): ?array
    {
        foreach ($this->episodesAfter($scope, $anchor, $inclusive) as $batch) {
            $state = $this->viewing->forMember($memberId, array_map(static fn (array $entry): Uuid => Uuid::fromString($entry['episode']['id']), $batch));
            $watched = array_fill_keys(array_map(static fn (Uuid $id): string => $id->toString(), $state->watchedEpisodeIds), true);
            foreach ($batch as ['episode' => $episode, 'versions' => $versions]) {
                if (isset($watched[$episode['id']])) {
                    continue;
                }
                $videoState = $this->viewing->forMember($memberId, videoIds: array_map(static fn (array $file): Uuid => Uuid::fromString($file['video_id']), $versions));
                usort($versions, static function (array $left, array $right) use ($videoState, $preferredVideo): int {
                    if ($preferredVideo !== null && ($left['public_id'] === $preferredVideo || $right['public_id'] === $preferredVideo)) {
                        return ($right['public_id'] === $preferredVideo) <=> ($left['public_id'] === $preferredVideo);
                    }
                    return ($videoState->resumes[$right['video_id']]->lastPlayedAt ?? null) <=> ($videoState->resumes[$left['video_id']]->lastPlayedAt ?? null);
                });

                $position = $videoState->resumes[$versions[0]['video_id']]->positionSeconds ?? 0;
                return ['row' => self::row($episode, 'episode', $versions[0]['public_id'], $position), 'seriesId' => $episode['series_id']];
            }
        }
        return null;
    }

    /**
     * The series' episodes after the anchor, or from it when inclusive, that the scope can see with
     * an available file, in batches in series order: the anchor's season, the later seasons by
     * number, then the episodes without a season. Specials and retired episodes are never among
     * them, and none follow a special.
     *
     * @param TitleRow $anchor
     * @return iterable<non-empty-list<array{episode:TitleRow,versions:non-empty-list<FileLink>}>>
     */
    private function episodesAfter(LibraryReadScope $scope, array $anchor, bool $inclusive = false): iterable
    {
        if ($anchor['season_number'] !== null && (int) $anchor['season_number'] === 0) {
            return;
        }
        foreach ($this->episodeSeasons($anchor) as $seasonId) {
            $cursor = $seasonId === $anchor['season_id'] ? $anchor : null;
            $includeCursor = $inclusive;
            while (true) {
                $parameters = ['series' => $anchor['series_id'], 'limit' => self::BATCH_SIZE];
                $conditions = ['e.series_id = :series', 'e.retired = FALSE'];
                if ($seasonId === null) {
                    $conditions[] = 'e.season_id IS NULL';
                } else {
                    $conditions[] = 'e.season_id = :season';
                    $parameters['season'] = $seasonId;
                }
                if ($cursor !== null) {
                    [$after, $orderParameters] = self::afterEpisode($cursor);
                    $parameters += $orderParameters;
                    if ($includeCursor) {
                        $after = '(e.id = :anchor OR ' . $after . ')';
                        $parameters['anchor'] = $anchor['id'];
                    }
                    $conditions[] = '(' . $after . ')';
                    if ($cursor['episode_number'] !== null) {
                        $conditions[] = '(e.episode_number >= :episodeFloor OR e.episode_number IS NULL)';
                        $parameters['episodeFloor'] = $cursor['episode_number'];
                    }
                }
                $episodes = $this->connection->fetchAllAssociative(
                    self::episodeSelect() . ' WHERE ' . implode(' AND ', $conditions) . ' ORDER BY e.episode_number, e.absolute_number, e.air_date, e.public_id LIMIT :limit',
                    $parameters,
                    ['limit' => ParameterType::INTEGER],
                );
                $files = $this->availability->files('episode', array_column($episodes, 'library_id', 'id'));
                $batch = [];
                foreach ($episodes as $episode) {
                    $versions = $files[$episode['id']] ?? [];
                    if ($versions !== [] && $scope->allows(Uuid::fromString($episode['library_id']))) {
                        $batch[] = ['episode' => $episode, 'versions' => $versions];
                    }
                }
                if ($batch !== []) {
                    yield $batch;
                }
                if (count($episodes) < self::BATCH_SIZE) {
                    break;
                }
                $cursor = $episodes[array_key_last($episodes)];
                $includeCursor = false;
            }
        }
    }

    /**
     * @param TitleRow $anchor
     * @return list<string|null>
     */
    private function episodeSeasons(array $anchor): array
    {
        if ($anchor['season_id'] === null) {
            return [null];
        }
        $seasons = $this->connection->fetchFirstColumn(
            'SELECT id FROM tv_seasons WHERE series_id = :series AND season_number >= :number AND season_number <> 0 ORDER BY season_number',
            ['series' => $anchor['series_id'], 'number' => $anchor['season_number']],
        );
        $seasons[] = null;
        return $seasons;
    }

    /**
     * PostgreSQL ascending order puts NULL after non-NULL values.
     * @param TitleRow $anchor
     * @return array{string,array<string,mixed>}
     */
    private static function afterEpisode(array $anchor): array
    {
        $columns = [
            ['season.season_number', 'season_number', 'integer'],
            ['e.episode_number', 'episode_number', 'integer'],
            ['e.absolute_number', 'absolute_number', 'integer'],
            ['e.air_date', 'air_date', 'date'],
            ['e.public_id', 'public_id', 'text'],
        ];
        $equal = [];
        $branches = [];
        $parameters = [];
        foreach ($columns as $index => [$column, $key, $type]) {
            $parameter = 'order' . $index;
            $value = 'CAST(:' . $parameter . ' AS ' . $type . ')';
            $parameters[$parameter] = $anchor[$key];
            if ($anchor[$key] !== null) {
                $greater = '(' . $column . ' > ' . $value . ' OR ' . $column . ' IS NULL)';
                $branches[] = '(' . implode(' AND ', [...$equal, $greater]) . ')';
            }
            $equal[] = $column . ' IS NOT DISTINCT FROM ' . $value;
        }
        return [implode(' OR ', $branches), $parameters];
    }

    /** @return TitleRow|null */
    private function episodeByPublicId(PublicId $id, LibraryReadScope $scope): ?array
    {
        return $this->episode('e.public_id', $id->toString(), $scope);
    }

    /** @return TitleRow|null */
    private function episode(string $column, string $id, LibraryReadScope $scope): ?array
    {
        $row = $this->connection->fetchAssociative(self::episodeSelect() . ' WHERE ' . $column . ' = :id AND e.retired = FALSE', ['id' => $id]);
        return $row !== false && $scope->allows(Uuid::fromString($row['library_id'])) ? $row : null;
    }

    private static function episodeSelect(string $extraProjection = ''): string
    {
        return 'SELECT ' . $extraProjection . 'e.id, e.public_id, e.name, e.still_url AS poster_url, s.library_id, s.id AS series_id, e.season_id, s.name AS series_name, season.season_number, e.episode_number, e.absolute_number, e.air_date FROM tv_episodes e JOIN tv_series s ON s.id = e.series_id LEFT JOIN tv_seasons season ON season.id = e.season_id';
    }

    /**
     * @param TitleRow $title
     * @param 'movie'|'episode' $kind
     * @return ViewingRow
     */
    private static function row(array $title, string $kind, string $videoId, float $position): array
    {
        return [
            'titleKind' => $kind,
            'titleId' => $title['public_id'],
            'videoId' => $videoId,
            'title' => $title['name'],
            'posterUrl' => $title['poster_url'],
            'seriesTitle' => $title['series_name'],
            'seasonNumber' => $title['season_number'] === null ? null : (int) $title['season_number'],
            'episodeNumber' => $title['episode_number'] === null ? null : (int) $title['episode_number'],
            'positionSeconds' => $position,
            'lastPlayedAt' => null,
            'expiresAt' => null,
        ];
    }

    /** @param list<ViewingRow> $rows */
    private static function sortRows(array &$rows): void
    {
        usort($rows, static fn (array $left, array $right): int => strcmp($right['lastPlayedAt'] ?? '', $left['lastPlayedAt'] ?? '') ?: strcmp($left['titleId'], $right['titleId']));
    }

    /**
     * @param iterable<ViewingRow> $rows
     * @return ViewingPage
     */
    private static function boundedPage(iterable $rows, int $offset, int $limit): array
    {
        $offset = max(0, $offset);
        $limit = max(1, $limit);
        $limit = min(100, $limit);
        $items = [];
        $visited = 0;
        foreach (self::orderedRows($rows) as $row) {
            if ($visited++ < $offset) {
                continue;
            }
            if (count($items) === $limit) {
                return self::pageResult($items, $offset + $limit);
            }
            $items[] = $row;
        }
        return self::pageResult($items, null);
    }

    /**
     * @param iterable<ViewingRow> $rows
     * @return iterable<ViewingRow>
     */
    private static function orderedRows(iterable $rows): iterable
    {
        $group = [];
        $time = null;
        foreach ($rows as $row) {
            if ($time !== null && $row['lastPlayedAt'] !== $time) {
                self::sortRows($group);
                yield from $group;
                $group = [];
            }
            $time = $row['lastPlayedAt'];
            $group[] = $row;
        }
        self::sortRows($group);
        yield from $group;
    }

    /**
     * @param list<ViewingRow> $items
     * @return ViewingPage
     */
    private static function pageResult(array $items, ?int $nextOffset): array
    {
        $expiries = array_column($items, 'expiresAt') |> array_filter(...) |> array_values(...);
        sort($expiries);
        return ['items' => $items, 'nextOffset' => $nextOffset, 'expiresAt' => $expiries[0] ?? null];
    }
}
