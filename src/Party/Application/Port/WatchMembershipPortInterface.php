<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface WatchMembershipPortInterface
{
    /**
     * Live participation, as host or member, in an active party whose current item is this exact
     * video or song. A party records its history itself, so the member's own reports about that
     * item are not recorded.
     */
    public function isWatching(Uuid $memberId, Uuid $mediaId): bool;
}
