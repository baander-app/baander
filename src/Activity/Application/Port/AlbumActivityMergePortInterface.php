<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Keeps play history, loves and ratings with the album and song that survive when Catalog merges
 * one album into another, so the plays of the merged album's songs count for it, and the plays,
 * loves and ratings of a song the merge removes as a copy of a song the target holds go to that
 * song. Both run inside the caller's transaction, as statements, before the merged album or song is
 * deleted; activities the unit of work holds of what they change leave it.
 */
interface AlbumActivityMergePortInterface
{
    /**
     * Locks, FOR UPDATE, every play, love and rating that merge() of $source and foldSong() of each
     * fold change: the plays in ID order, then the duplicates' loves and the source's, then the
     * duplicates' ratings and the source's, each in item and then member order. That is the order
     * in which an account deletion locks a member's rows before it deletes them, so a merge and a
     * deletion never each hold a row the other waits for. Call it once, after the songs' row locks
     * and before the merge's first write.
     *
     * @param list<array{Uuid, Uuid}> $folds each duplicate song with the kept song it folds into
     */
    public function lock(Uuid $source, array $folds): void;

    /**
     * Points every activity, love and rating of $source at $target. Only the album an activity names
     * changes, and no unique key includes it, so no two activities collide. A member who loves both
     * albums keeps the love of $target and its time, also one stored and committed by another
     * session while the merge ran; so does a member who rated both with the rating.
     */
    public function merge(Uuid $source, Uuid $target): void;

    /**
     * Folds the plays of the song $duplicate, a copy of $kept the merge removes, into the plays of
     * $kept. Each user who played $duplicate ends with one activity of $kept: the user's own of
     * $kept, or else the one of $duplicate, with the play counts added and the latest last-played
     * time with its platform and player. A play recorded meanwhile in one of those rows, or a first
     * play of $kept, is waited for and counted. Hold $duplicate FOR UPDATE, so that no first play of
     * it is stored any more. The loves and ratings of $duplicate go to $kept, as {@see merge()}
     * moves an album's.
     */
    public function foldSong(Uuid $duplicate, Uuid $kept): void;
}
