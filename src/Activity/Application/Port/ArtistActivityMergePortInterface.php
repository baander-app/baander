<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Keeps play history and loves with the artist that survives when Catalog merges one artist into
 * another. A removed artist needs no call: its activities keep their song and lose the artist
 * through the foreign key, and its loves go with it.
 */
interface ArtistActivityMergePortInterface
{
    /**
     * Points every activity and love of $source at $target, inside the caller's transaction, as
     * statements. Activities are kept per song, so none collide. A member who loves both artists
     * keeps the love of $target and its time, also one stored and committed by another session
     * while the merge ran.
     */
    public function merge(Uuid $source, Uuid $target): void;
}
