<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Tells a party how many of its transcode slots its members' playbacks hold. */
interface PartyTranscodeSlotUsagePortInterface
{
    /**
     * The member playbacks that hold one of the party's transcode slots now, counted as a start
     * past the party's limit counts them: one per playback, whatever number of quality tiers it
     * encodes, and only while the party's grant still covers its member and item. Zero once the
     * party has ended.
     */
    public function slotsInUse(Uuid $partyId): int;
}
