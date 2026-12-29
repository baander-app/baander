<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Keeps recommendations pointing at the album and songs that survive when Catalog merges one album into
 * another. Both run inside the caller's transaction, as statements; recommendations the unit of work
 * holds of the merged items leave it.
 */
interface AlbumRecommendationMergePortInterface
{
    /**
     * Locks, FOR UPDATE and in ID order, the recommendations that merge() changes, as an account deletion
     * locks a member's. Call it once, after Activity's lock and before the merge's first write.
     *
     * @param list<array{Uuid, Uuid}> $folds each duplicate song with the kept song it folds into
     */
    public function lock(Uuid $source, array $folds): void;

    /**
     * Points every recommendation from or to the album $source at $target, and from or to a duplicate song
     * at the song it folds into. One that would then recommend an item to itself, or that duplicates one
     * the surviving item already has, is deleted. Call it once the duplicates are held FOR UPDATE, so that
     * no member's recommendation of one is stored any more.
     *
     * @param list<array{Uuid, Uuid}> $folds each duplicate song with the kept song it folds into
     */
    public function merge(Uuid $source, Uuid $target, array $folds): void;
}
