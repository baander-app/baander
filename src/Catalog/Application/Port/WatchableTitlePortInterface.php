<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Dto\WatchableTargets;
use App\Catalog\Application\Dto\WatchableVideo;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface WatchableTitlePortInterface
{
    /**
     * Requires the caller's transaction, until whose end the title stays and the episodes keep their files. Jobs that
     * change the title otherwise go on meanwhile; what the same member writes about the same title waits.
     * The public ID of an episode that was merged into another one means the other one.
     * An extra uses its placement public ID and returns no watched targets.
     */
    public function forProgress(Uuid $memberId, PublicId $videoId, string $kind, PublicId $titleId): ?WatchableVideo;

    /** Requires the same transaction and takes the same locks as forProgress(). */
    public function forMark(Uuid $memberId, string $kind, PublicId $titleId): ?WatchableTargets;

    /**
     * The episodes or movies the video file plays in the member's libraries, with every linked
     * version of them, as forMark() gives them for each such title; null when there are none.
     * Requires the caller's transaction, and takes the locks of forMark() for each title, in the order of the
     * movies and series. A caller that asks for several members asks in the order of their IDs.
     */
    public function forVideo(Uuid $memberId, Uuid $videoId): ?WatchableTargets;

    /**
     * Locks the movies and series that the video file plays in, in every library and in ID order, FOR KEY SHARE
     * as forVideo() does, so that their deletion waits. For a caller that asks forVideo() for one member after the
     * other, before it changes a row of the first. Requires its transaction.
     */
    public function lockTitlesOf(Uuid $videoId): void;
}
