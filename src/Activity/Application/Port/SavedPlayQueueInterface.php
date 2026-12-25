<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\DTO\SavedPlayQueue;
use App\Shared\Domain\Model\Uuid;

/**
 * Keeps one play queue per member. It holds the songs as they were saved: whoever shows them leaves
 * out those that are gone or that the member can no longer see.
 */
interface SavedPlayQueueInterface
{
    public function find(Uuid $member): ?SavedPlayQueue;

    /** Replaces the queue the member saved before. */
    public function save(Uuid $member, SavedPlayQueue $queue): void;

    public function clear(Uuid $member): void;
}
