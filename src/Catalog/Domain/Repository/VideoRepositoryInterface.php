<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\ReadModel\VideoPlacementPath;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface VideoRepositoryInterface
{
    public function save(Video $video): void;

    /**
     * Saves the Videos with one flush.
     *
     * @param list<Video> $videos
     */
    public function saveAll(array $videos): void;

    public function findByUuid(Uuid $uuid): ?Video;

    public function findFreshByUuid(Uuid $uuid): ?Video;

    public function findByPublicId(PublicId $publicId): ?Video;

    public function isVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): bool;

    /** @return list<Uuid> */
    public function getLibraryIdsByPublicId(PublicId $publicId, LibraryReadScope $scope): array;

    /**
     * @param list<Uuid> $videoIds
     * @return list<VideoPlacementPath> the path of each placement, then those of its recorded copies
     */
    public function placementPaths(array $videoIds, LibraryReadScope $scope): array;

    /** @return list<Uuid> the files of the movie, its feature and extras, that nothing else links */
    public function onlyInMovie(Uuid $movieId): array;

    /**
     * Locks the movie FOR UPDATE, and then its files in ID order, of which those that nothing else links go with it. An
     * import that gives one of the files a place elsewhere finishes first, and deleteUnlinked() then keeps it.
     *
     * @return list<Uuid> all its files; none when the movie is gone
     */
    public function lockMovieForDelete(Uuid $movieId): array;

    public function findByHash(string $hash): ?Video;

    /**
     * Reads the stored state, not an earlier load of the same Videos.
     *
     * @param list<string> $hashes
     * @return array<string, Video> keyed by hash
     */
    public function findByHashes(array $hashes): array;

    /**
     * @return Video[]
     */
    public function findByMovie(Uuid $movieId): array;

    public function count(): int;

    /**
     * Deletes videos with neither a movie link nor any placement and returns the deleted count.
     *
     * @param list<Uuid> $videoIds
     */
    public function deleteUnlinked(array $videoIds): int;
}
