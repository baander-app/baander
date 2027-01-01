<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Repository;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\ShowSurvey;

/** @extends StoredAudioRepositoryInterface<PodcastEpisode> */
interface PodcastRepositoryInterface extends StoredAudioRepositoryInterface
{
    public function findShow(Uuid $id): ?PodcastShow;

    public function findShowByPublicId(PublicId $publicId): ?PodcastShow;

    /**
     * Holds the show against its other writers, an import and the end of its subscription until the caller's transaction
     * ends. Writers of other shows go on, and so does what members write about the show.
     */
    public function lockShow(Uuid $libraryId, Uuid $showId): void;

    public function findShowInFolder(Uuid $libraryId, string $folder): ?PodcastShow;

    /** @return list<string> the paths of the episodes that are still in the folder of their show: the last scan found their contents there */
    public function findPathsInPlace(string $showId): array;

    /**
     * @param string $path of a folder on the disk
     *
     * @return list<string> the IDs of the shows whose episodes the last scan found below it
     */
    public function findShowsBelow(Uuid $libraryId, string $path): array;

    /**
     * Where the last scan found the contents of the episodes, wherever they were stored before.
     *
     * @param list<string> $showIds
     * @param string       $root    the library's folder
     *
     * @return list<array{string, string, int}> the ID of a show, a directory below the root, and how many of its episodes are in it
     */
    public function findDirectories(array $showIds, string $root): array;

    /** What the episodes of a show say of it, of those that are there and play. */
    public function survey(Uuid $showId): ShowSurvey;

    /**
     * @param list<string> $ids
     *
     * @return list<string> those that have no episode left, not even one that is gone
     */
    public function findEmptyShows(array $ids): array;

    public function findEpisode(Uuid $id): ?PodcastEpisode;

    public function findEpisodeByPublicId(PublicId $publicId): ?PodcastEpisode;

    /**
     * @param list<string> $names the paths below the library's folder, without the extension
     *
     * @return list<PodcastEpisode>
     */
    public function findEpisodesNamed(Uuid $showId, array $names): array;

    /** @return list<Chapter> */
    public function findChapters(Uuid $episodeId): array;

    public function addShow(PodcastShow $show): void;

    /** Two shows may have one folder until the transaction ends. */
    public function saveShow(PodcastShow $show): void;

    /** @param list<string> $ids of shows without episodes */
    public function removeShows(array $ids): void;

    public function addEpisode(PodcastEpisode $episode): void;

    /** Two episodes may hold one path until the transaction ends. */
    public function saveEpisode(PodcastEpisode $episode): void;

    /** @param list<Chapter> $chapters */
    public function replaceChapters(PodcastEpisode $episode, array $chapters): void;

    /**
     * Gives episodes the chapters that others have before the first one changes.
     *
     * @param array<string, string> $sources the ID of the episode with the chapters, by that of the one that gets them
     */
    public function copyChapters(array $sources): void;
}
