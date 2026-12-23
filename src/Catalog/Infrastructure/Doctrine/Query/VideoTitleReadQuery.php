<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Query;

use App\Catalog\Application\Dto\VideoTitle;
use App\Catalog\Application\Dto\VideoTitleKind;
use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Ranks each video's titles as PlayableMediaReadQuery::videoTitle() does, so a file is named after
 * the title the player shows: movies through movie_video in the movie's library and through
 * non-extra placements, then the episodes of non-extra placements that are not retired, each rank
 * by its placement's or link's sort order. Extras come last, from the placements
 * WatchableTitleLookup takes progress for.
 *
 * @phpstan-type TitleRow array{video_id: string, kind: string, public_id: string, title: ?string, year: ?int, date: ?string, series: ?string, season_number: ?int, episode_number: ?int, poster_url: ?string, extra_kind: ?string, path: string, disc_title_key: ?string}
 */
#[AsAlias(VideoTitleReadInterface::class)]
final readonly class VideoTitleReadQuery implements VideoTitleReadInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function titleOf(Uuid $videoId, LibraryReadScope $scope): ?VideoTitle
    {
        return $this->titlesOf([$videoId], $scope)[$videoId->toString()] ?? null;
    }

    public function titlesOf(array $videoIds, LibraryReadScope $scope): array
    {
        if ($videoIds === []) {
            return [];
        }
        $libraries = $scope->isUnrestricted() ? '' : ' WHERE titles.library_id IN (:libraries)';
        /** @var list<TitleRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                WITH titles AS (
                    SELECT mv.video_id, m.library_id, 0 AS rank, 0 AS sort_order, 'movie' AS kind, m.public_id, m.title,
                        coalesce(m.year, EXTRACT(YEAR FROM m.release_date)::int) AS year, coalesce(m.year::text, m.release_date::text) AS date,
                        NULL::text AS series, NULL::int AS season_number, NULL::int AS episode_number, m.poster_url,
                        NULL::text AS extra_kind, NULL::text AS relative_path
                    FROM movie_video mv
                    JOIN movies m ON m.id = mv.movie_id
                    WHERE mv.video_id IN (:videos)
                    UNION ALL
                    SELECT p.video_id, p.library_id, 0, p.sort_order, 'movie', m.public_id, m.title,
                        coalesce(m.year, EXTRACT(YEAR FROM m.release_date)::int), coalesce(m.year::text, m.release_date::text),
                        NULL, NULL, NULL, m.poster_url, NULL, p.relative_path
                    FROM video_placements p
                    JOIN movies m ON m.id = p.movie_id
                    WHERE p.video_id IN (:videos) AND p.extra_kind IS NULL
                    UNION ALL
                    SELECT p.video_id, p.library_id, 1, link.sort_order, 'episode', e.public_id, e.name,
                        EXTRACT(YEAR FROM e.air_date)::int, e.air_date::text,
                        s.name, season.season_number, e.episode_number, s.poster_url, NULL, p.relative_path
                    FROM video_placements p
                    JOIN video_placement_episode link ON link.placement_id = p.id
                    JOIN tv_episodes e ON e.id = link.episode_id
                    JOIN tv_series s ON s.id = e.series_id
                    LEFT JOIN tv_seasons season ON season.id = e.season_id
                    WHERE p.video_id IN (:videos) AND p.extra_kind IS NULL AND e.retired = FALSE
                    UNION ALL
                    SELECT p.video_id, p.library_id, 2, p.sort_order, 'extra', p.public_id, m.title,
                        coalesce(m.year, EXTRACT(YEAR FROM m.release_date)::int), coalesce(m.year::text, m.release_date::text),
                        s.name, NULL, NULL, coalesce(m.poster_url, s.poster_url), p.extra_kind, p.relative_path
                    FROM video_placements p
                    LEFT JOIN movies m ON m.id = p.movie_id
                    LEFT JOIN tv_series s ON s.id = p.series_id
                    WHERE p.video_id IN (:videos) AND p.extra_kind IS NOT NULL AND p.library_id = coalesce(m.library_id, s.library_id)
                )
                SELECT DISTINCT ON (titles.video_id) titles.video_id, titles.kind, titles.public_id, titles.title, titles.year, titles.date,
                    titles.series, titles.season_number, titles.episode_number, titles.poster_url, titles.extra_kind,
                    coalesce(titles.relative_path, v.path) AS path, disc.title_key AS disc_title_key
                FROM titles
                JOIN videos v ON v.id = titles.video_id
                LEFT JOIN video_disc_titles disc ON disc.video_id = titles.video_id{$libraries}
                ORDER BY titles.video_id, titles.rank, titles.sort_order, titles.public_id, titles.relative_path
                SQL,
            ['videos' => self::strings($videoIds), ...self::libraries($scope)],
            ['videos' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING],
        );

        return array_map(self::title(...), array_column($rows, null, 'video_id'));
    }

    public function publicIdsOf(array $videoIds): array
    {
        if ($videoIds === []) {
            return [];
        }
        /** @var array<string, string> $ids */
        $ids = $this->connection->fetchAllKeyValue('SELECT id, public_id FROM videos WHERE id IN (:videos)', ['videos' => self::strings($videoIds)], ['videos' => ArrayParameterType::STRING]);

        return array_map(PublicId::fromString(...), $ids);
    }

    /** @param TitleRow $row */
    private static function title(array $row): VideoTitle
    {
        $extra = $row['extra_kind'] === null ? null : self::extraName($row['extra_kind'], $row['disc_title_key']);

        return new VideoTitle(
            VideoTitleKind::from($row['kind']),
            PublicId::fromString($row['public_id']),
            implode(' - ', array_filter([$row['title'], $extra], is_string(...))),
            basename($row['path']),
            $row['year'],
            $row['series'],
            $row['season_number'],
            $row['episode_number'],
            $row['date'],
            $row['poster_url'],
        );
    }

    private static function extraName(string $kind, ?string $discTitleKey): string
    {
        return $discTitleKey === null
            ? str_replace('_', ' ', $kind) |> ucfirst(...)
            : 'Title ' . DiscTitle::fromKey($discTitleKey)->number;
    }

    /**
     * @param list<Uuid> $ids
     * @return list<string>
     */
    private static function strings(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toString(), $ids);
    }

    /** @return array<string, list<string>> the scope's libraries as the `libraries` parameter; none for an unrestricted scope */
    private static function libraries(LibraryReadScope $scope): array
    {
        return $scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()];
    }
}
