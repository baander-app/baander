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

    public function findShowInFolder(Uuid $libraryId, string $folder): ?PodcastShow;

    /**
     * The shows of which an episode is still in the folder: the last scan found its contents at its path.
     *
     * @param list<string> $ids
     *
     * @return array<string, true> by ID
     */
    public function findShowsInPlace(array $ids): array;

    /**
     * @param list<string> $showIds
     *
     * @return list<string> the paths of their episodes, also of those that are gone
     */
    public function findPathsOfShows(array $showIds): array;

    /** What the episodes of a show that are there say of it. */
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
}
