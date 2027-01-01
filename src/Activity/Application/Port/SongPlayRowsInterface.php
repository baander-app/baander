<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Domain\Model\MediaActivity;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;

/** The one play row a member has per song, written so that plays recorded at the same time all count. */
interface SongPlayRowsInterface
{
    /**
     * Locks the members' rows of the song FOR UPDATE until the caller's transaction ends, in ID
     * order as the merges and an account deletion lock plays, and reads them as they are once the
     * lock is granted. For several members the song and its album are held first.
     *
     * @param list<Uuid> $members
     *
     * @return array<string, MediaActivity> by member ID, of the members who have a row
     */
    public function lock(Uuid $song, array $members): array;

    /**
     * Stores a member's first play of a song inside the caller's transaction. An album that no
     * longer exists is replaced by the song's own, and an artist or movie that no longer exists is
     * left out.
     *
     * @return MediaActivity|null the play as stored; null when another session stored the member's
     *                            row of the song first, which the caller can then lock
     *
     * @throws NotFoundException   when the song no longer exists
     * @throws MemberGoneException when the member no longer exists
     */
    public function insertUnlessStored(MediaActivity $play): ?MediaActivity;
}
