<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Takes members' plays, loves and ratings of music that Catalog is about to delete out of the way of an account deletion. */
interface MusicDeletionLockPortInterface
{
    /**
     * Locks, FOR UPDATE, the plays, loves and ratings that name one of the albums or songs: the plays in
     * ID order, then the songs' loves and the albums', then the songs' ratings and the albums', each in item
     * and then member order. That is the order in which an account deletion locks a member's rows, while the
     * cascades of an item's row take them in the order of their triggers' names. Call it in the transaction
     * that deletes the items, once it holds their rows FOR UPDATE.
     *
     * @param list<Uuid> $albums
     * @param list<Uuid> $songs
     */
    public function lock(array $albums, array $songs): void;
}
