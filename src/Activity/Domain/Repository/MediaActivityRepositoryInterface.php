<?php

declare(strict_types=1);

namespace App\Activity\Domain\Repository;

use App\Activity\Domain\Model\MediaActivity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface MediaActivityRepositoryInterface
{
    public function save(MediaActivity $activity): void;

    public function findByUuid(Uuid $uuid): ?MediaActivity;

    public function findByPublicId(PublicId $publicId): ?MediaActivity;

    /**
     * Find a user's played activities, ordered by last played then UUID descending.
     *
     * @return MediaActivity[]
     */
    public function findByUser(Uuid $userId, int $limit = 50, int $offset = 0): array;

    /** The number of activities findByUser() pages through for the user. */
    public function countByUser(Uuid $userId): int;

    /**
     * Find a user's activity for a specific song.
     */
    public function findForSong(Uuid $userId, Uuid $songId): ?MediaActivity;

    /**
     * Find a user's activity for a specific movie.
     */
    public function findForMovie(Uuid $userId, Uuid $movieId): ?MediaActivity;

    /**
     * Find loved items for a user.
     *
     * @return MediaActivity[]
     */
    public function findLoved(Uuid $userId): array;

    /**
     * Get recently played items for a user.
     *
     * @return MediaActivity[]
     */
    public function getRecentlyPlayed(Uuid $userId, int $limit = 20): array;

    /**
     * Get all listening histories for collaborative filtering.
     *
     * Returns each user's played songs as userId => (songId => playCount).
     *
     * @return array<string, array<string, int>>
     */
    public function getAllListeningHistories(): array;
}
