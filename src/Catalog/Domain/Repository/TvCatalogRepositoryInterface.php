<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface TvCatalogRepositoryInterface
{
    /** @param list<string> $keys */
    public function lockImportIdentities(array $keys): void;

    public function findSeriesByUuid(Uuid $id): ?TvSeries;

    public function lockSeriesForPlacement(Uuid $id): ?TvSeries;

    public function findSeriesByPublicId(PublicId $id): ?TvSeries;

    public function findSeriesByFolder(Uuid $libraryId, string $folderPath): ?TvSeries;

    public function findSeriesByVideo(Uuid $libraryId, Uuid $videoId): ?TvSeries;

    public function findSeason(Uuid $seriesId, int $seasonNumber): ?TvSeason;

    /** @return list<TvSeason> */
    public function seasonsBySeries(Uuid $seriesId): array;

    public function findEpisodeByUuid(Uuid $id): ?TvEpisode;

    public function findEpisodeByNumber(Uuid $seriesId, int $seasonNumber, int $episodeNumber): ?TvEpisode;

    public function findEpisodeByAbsoluteNumber(Uuid $seriesId, int $absoluteNumber): ?TvEpisode;

    /** @return list<TvEpisode> */
    public function episodesByAirDate(Uuid $seriesId, string $airDate): array;

    /** @return list<TvEpisode> */
    public function episodesBySeries(Uuid $seriesId): array;

    public function findPlacement(Uuid $libraryId, Uuid $videoId): ?VideoPlacement;

    /**
     * @param list<Uuid> $videoIds
     * @return array<string, VideoPlacement> the Videos' placements in the library, keyed by video UUID
     */
    public function findPlacementsByVideos(Uuid $libraryId, array $videoIds): array;

    /**
     * The movie's versions and those of its extras whose stored parse sets the given flag to true,
     * without loading its other extras.
     *
     * @return list<VideoPlacement>
     */
    public function versionsAndFlaggedExtrasByMovie(Uuid $movieId, string $flag): array;

    /** @return list<VideoPlacement> */
    public function placementsBySeries(Uuid $seriesId): array;

    /** @return list<VideoPlacement> */
    public function placementsByMovie(Uuid $movieId): array;

    public function latestAssignedPlacementBySeriesAtPath(Uuid $seriesId, string $relativePath): ?VideoPlacement;

    public function latestAssignedPlacementByMovieAtPath(Uuid $movieId, string $relativePath): ?VideoPlacement;

    /** @param list<Uuid> $episodeIds
     * @return list<VideoPlacement>
     */
    public function unassignedPlacementsByEpisodes(Uuid $seriesId, array $episodeIds): array;

    public function saveSeries(TvSeries $series): void;

    public function saveSeason(TvSeason $season): void;

    public function saveEpisode(TvEpisode $episode): void;

    public function removeMergedEpisode(TvEpisode $episode): void;

    public function savePlacement(VideoPlacement $placement): void;

    /** Removes a placement on the next flush; a resume position keeps its Video and loses only the placement it started from. */
    public function removePlacement(VideoPlacement $placement): void;

    public function flush(): void;
}
