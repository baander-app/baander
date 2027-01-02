<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Keeps play history, loves and ratings with the artist that survives when Catalog merges one artist into
 * another. A removed artist needs only lock(): its activities keep their song and lose the artist
 * through the foreign key, and its loves and ratings go with it.
 */
interface ArtistActivityMergePortInterface
{
    /**
     * Locks, FOR UPDATE, the plays, loves and ratings of the artists, which a merge or a deletion of
     * any of them changes: the plays in ID order, then the loves and then the ratings, each in
     * artist and then member order. That is the order in which an account deletion locks a member's
     * rows before it deletes them, so a transaction that merges or removes several artists, locking them all in one call
     * before the first, and a deletion never each hold a row the other waits for.
     *
     * @param list<Uuid> $artistIds
     */
    public function lock(array $artistIds): void;

    /**
     * Points every activity, love and rating of $source at $target, inside the caller's transaction, as
     * statements. It locks them as lock() does. The caller holds $source FOR UPDATE, so that no member
     * stores another one meanwhile. Activities are kept per song, so none collide. A member who loves both artists
     * keeps the love of $target and its time, also one stored and committed by another session
     * while the merge ran; so does a member who rated both with the rating.
     */
    public function merge(Uuid $source, Uuid $target): void;
}
