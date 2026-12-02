<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Whether a playback client has gone. A browser tab registers its playback destination under an
 * endpoint identity, and the same identity names the media streams the tab requests; each page of
 * the tab holds a registration that it renews while it lives.
 */
interface PlaybackClientPresenceInterface
{
    /**
     * Whether `$endpointId` names one of the owner's playback destinations and none of that
     * destination's registrations has been available for at least `$absentSeconds`. An identity
     * that names no destination of the owner has no presence to judge, and is not gone.
     */
    public function isGone(Uuid $ownerId, string $endpointId, int $absentSeconds): bool;
}
