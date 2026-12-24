<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\DTO\MemberPlays;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * A member's own plays of songs. An album's plays are those of the songs that are on it now,
 * whichever album a play named when it was recorded.
 */
interface MemberPlaysReadInterface
{
    /**
     * @param list<Uuid> $songs
     *
     * @return array<string, MemberPlays> by song ID; a song the member never played is absent
     */
    public function ofSongs(Uuid $member, array $songs): array;

    /**
     * @param list<Uuid> $albums
     *
     * @return array<string, MemberPlays> by album ID; an album the member never played is absent
     */
    public function ofAlbums(Uuid $member, array $albums): array;

    /** @return list<Uuid> the albums the member has played and the scope can read, in the given order */
    public function playedAlbums(Uuid $member, MemberPlaysOrder $order, LibraryReadScope $scope, int $offset, int $limit): array;

    /** @return list<Uuid> the artist's songs that the member has played and the scope can read, the most played first */
    public function playedSongsOf(Uuid $artist, Uuid $member, LibraryReadScope $scope, int $limit): array;
}
