<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface WatchMembershipPortInterface
{
    /** Live participation, as host or member, in an active party whose current item is this exact video. */
    public function isWatching(Uuid $memberId, Uuid $videoId): bool;
}
