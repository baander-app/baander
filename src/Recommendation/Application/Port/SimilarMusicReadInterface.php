<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Songs and artists like a given one, by the summed score of the recommendations that are shared or
 * belong to the member. Nothing is found before recommendations were generated.
 */
interface SimilarMusicReadInterface
{
    /**
     * @param list<Uuid> $songs
     *
     * @return list<Uuid> the songs recommended for any of the given ones and not among them, the best match first
     */
    public function songsLike(array $songs, Uuid $member, LibraryReadScope $scope, int $limit): array;

    /** @return list<Uuid> the artists of the songs recommended for the artist's own, the best match first */
    public function artistsLike(Uuid $artist, Uuid $member, LibraryReadScope $scope, int $limit): array;
}
