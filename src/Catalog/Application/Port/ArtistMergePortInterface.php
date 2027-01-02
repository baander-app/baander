<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;

/**
 * Merges one artist into another, or removes an artist, inside the caller's transaction. Neither
 * opens a transaction of its own, and both refuse to run outside one.
 *
 * Before merging or removing, the caller holds, in this order and in that same transaction:
 *
 * 1. The import's advisory identity locks of every artist it merges, merges into or removes: the
 *    artist-name key of each, and the artist-mbid key of each that holds a MusicBrainz ID, taken
 *    with every other artist and genre key of the transaction in one sorted acquire. An import
 *    that would resolve one of these artists then waits and finds what the merge left.
 * 2. The rows of those artists, through {@see lockInIdOrder()}, FOR NO KEY UPDATE, which the first play,
 *    love or rating of an artist passes.
 *
 * An apply takes its album rows before these locks and its song rows after them. The merge and the
 * removal raise the lock on the artist they delete to FOR UPDATE: a row that another session stores for
 * it then waits for the transaction and fails on its foreign key, rather than being moved past or deleted
 * with the artist. A session that stored such a row before holds this up. It must not ask for the artist
 * again, so a writer that both changes an artist and stores a row that refers to it locks the artist first.
 *
 * Both write through statements, not the unit of work: they flush pending changes first, and the
 * entities and domain objects read before them are stale afterwards. Read the surviving artist
 * again before saving it. The images in the returned {@see ArtistRemoval} are for the caller to
 * discard after the transaction commits.
 */
interface ArtistMergePortInterface
{
    /**
     * Locks the artists' rows FOR NO KEY UPDATE in ID order, against another change, merge or removal of
     * them. What members write about the artists goes on.
     *
     * @param list<Uuid> $artistIds
     *
     * @throws \LogicException outside a transaction
     */
    public function lockInIdOrder(array $artistIds): void;

    /**
     * Locks FOR UPDATE, in ID order, the artists without a song or album credit, to merge or remove them.
     * A transaction that rewrites credits calls it once they are written and its other work is done: from
     * here to the commit, whoever plays a song of these artists for the first time waits. An artist that
     * keeps a credit is not locked.
     *
     * @param list<Uuid> $artistIds
     *
     * @return list<Uuid> those without a credit, also after the sessions that it waited for
     *
     * @throws \LogicException outside a transaction
     */
    public function lockUncredited(array $artistIds): array;

    /**
     * Locks FOR UPDATE the play history, loves, ratings and recommendations of the artists, which a merge
     * or removal of them changes: the plays in ID order, then the loves and then the ratings, each in
     * artist and then member order, and then the recommendations in ID order, the order in which an
     * account deletion locks a member's. A caller that merges or removes several artists calls it once
     * for all of them, after lockUncredited() and before the first, so a deletion cannot take one artist's
     * rows of a member between two of them. It is no part of lockInIdOrder(), which writers
     * that only credit an artist call before they lock a song's row: holding the artist's plays
     * there, such a writer could wait for an album merge that holds the song and waits for a play.
     *
     * @param list<Uuid> $artistIds
     *
     * @throws \LogicException outside a transaction
     */
    public function lockMemberRows(array $artistIds): void;

    /**
     * Moves everything of $sourceId to $targetId and deletes $sourceId: credits (a credit the target
     * already holds for the same song or album and role is dropped, and where one artist is primary
     * and the other featured, the target ends primary under the primary credit's name), loves
     * and ratings (a member who loves or rated both keeps the target's), play history and artist recommendations (one that
     * would duplicate a target's or recommend the target to itself is dropped). The target keeps
     * its cover, else takes the source's; a cover it does not take is returned for discarding.
     *
     * @throws \LogicException        outside a transaction, or when both IDs name one artist
     * @throws NotFoundException      when either artist does not exist
     */
    #[\NoDiscard]
    public function merge(Uuid $sourceId, Uuid $targetId): ArtistRemoval;

    /**
     * Deletes the artist with its credits, loves, ratings and recommendations; its play history stays
     * without an artist. It removes credits too: a caller that removes only an artist left without
     * credits decides that from {@see lockUncredited()}. The artist's cover is returned for discarding.
     *
     * @throws \LogicException   outside a transaction
     * @throws NotFoundException when the artist does not exist
     */
    #[\NoDiscard]
    public function remove(Uuid $artistId): ArtistRemoval;
}
