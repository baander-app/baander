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

    /**
     * Loads the current series and holds it against other changes to it until the caller's transaction ends. What
     * members write about the series goes on.
     */
    public function lockSeriesForPlacement(Uuid $id): ?TvSeries;

    /**
     * Waits for the members who write about the series, and lets the next ones wait until the caller's transaction ends.
     * To be called just before files move between its episodes or episodes merge, and after all other writes.
     */
    public function lockForMove(Uuid $seriesId): void;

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

    /**
     * The videos that an administrator gave their place, by their paths in the library, the latest first.
     *
     * @param list<string> $relativePaths
     *
     * @return array<string, list<Uuid>>
     */
    public function assignedVideosAtPaths(Uuid $libraryId, array $relativePaths): array;

    /**
     * The paths and hashes of the series' files as the last import found them, copies included, the latest first.
     *
     * @return list<array{path: string, hash: string}>
     */
    public function filesOfSeries(Uuid $seriesId): array;

    /**
     * The same of each movie that had files in the folder. A root-level file uses its relative filename as the folder.
     *
     * @return array<string, list<array{path: string, hash: string}>> by the movie's ID, the oldest first
     */
    public function movieFilesInFolder(Uuid $libraryId, string $folderIdentity): array;

    /** @param list<Uuid> $episodeIds
     * @return list<VideoPlacement>
     */
    public function unassignedPlacementsByEpisodes(Uuid $seriesId, array $episodeIds): array;

    public function saveSeries(TvSeries $series): void;

    public function saveSeason(TvSeason $season): void;

    public function saveEpisode(TvEpisode $episode): void;

    /**
     * Removes an episode whose files and members' rows belong to another one now. What a player asks or reports under the
     * former public ID means the other one: its details, its file, and the progress and marks of members.
     */
    public function removeMergedEpisode(TvEpisode $episode, Uuid $into): void;

    public function savePlacement(VideoPlacement $placement): void;

    /** Removes a placement on the next flush; a resume position keeps its Video and loses only the placement it started from. */
    public function removePlacement(VideoPlacement $placement): void;

    public function flush(): void;
}
