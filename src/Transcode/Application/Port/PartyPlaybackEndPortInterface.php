<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Lets a party end its members' transcode playbacks its playback grant no longer covers. */
interface PartyPlaybackEndPortInterface
{
    /**
     * Cancels every live transcode session started for the party whose member or item the party's
     * grant no longer covers: a member who left, was removed or barred, an item the timeline left,
     * and every session once the party has ended. Call it after the change has committed.
     */
    public function endUngranted(Uuid $partyId): void;
}
