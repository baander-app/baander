<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Query;

use App\Catalog\Application\Dto\VideoTitle;
use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Ranks the video's titles as PlayableMediaReadQuery::videoTitle() does, so a file is named after
 * the title the player shows: movies through movie_video in the movie's library and through
 * non-extra placements, then the episodes of non-extra placements that are not retired, each rank
 * by its placement's or link's sort order.
 *
 * @phpstan-type TitleRow array{title: string, year: ?int, series: ?string, season_number: ?int, episode_number: ?int}
 */
#[AsAlias(VideoTitleReadInterface::class)]
final readonly class VideoTitleReadQuery implements VideoTitleReadInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function titleOf(Uuid $videoId, LibraryReadScope $scope): ?VideoTitle
    {
        $libraries = $scope->isUnrestricted() ? '' : ' AND library_id IN (:libraries)';
        /** @var TitleRow|false $row */
        $row = $this->connection->fetchAssociative(
            <<<SQL
                SELECT title, year, series, season_number, episode_number
                FROM (
                    SELECT m.title, coalesce(m.year, EXTRACT(YEAR FROM m.release_date)::int) AS year,
                        NULL::text AS series, NULL::int AS season_number, NULL::int AS episode_number,
                        m.library_id, 0 AS rank, 0 AS sort_order
                    FROM movie_video mv
                    JOIN movies m ON m.id = mv.movie_id
                    WHERE mv.video_id = :video
                    UNION ALL
                    SELECT m.title, coalesce(m.year, EXTRACT(YEAR FROM m.release_date)::int), NULL, NULL, NULL, p.library_id, 0, p.sort_order
                    FROM video_placements p
                    JOIN movies m ON m.id = p.movie_id
                    WHERE p.video_id = :video AND p.extra_kind IS NULL
                    UNION ALL
                    SELECT e.name, EXTRACT(YEAR FROM e.air_date)::int, s.name, season.season_number, e.episode_number, p.library_id, 1, link.sort_order
                    FROM video_placements p
                    JOIN video_placement_episode link ON link.placement_id = p.id
                    JOIN tv_episodes e ON e.id = link.episode_id
                    JOIN tv_series s ON s.id = e.series_id
                    LEFT JOIN tv_seasons season ON season.id = e.season_id
                    WHERE p.video_id = :video AND p.extra_kind IS NULL AND e.retired = FALSE
                ) titles
                WHERE TRUE{$libraries}
                ORDER BY rank, sort_order
                LIMIT 1
                SQL,
            ['video' => $videoId->toString(), ...self::libraries($scope)],
            ['libraries' => ArrayParameterType::STRING],
        );

        return $row === false ? null : new VideoTitle($row['title'], $row['year'], $row['series'], $row['season_number'], $row['episode_number']);
    }

    /** @return array<string, list<string>> the scope's libraries as the `libraries` parameter; none for an unrestricted scope */
    private static function libraries(LibraryReadScope $scope): array
    {
        return $scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()];
    }
}
