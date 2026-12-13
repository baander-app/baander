<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\DTO\PartyArtworkFile;
use App\Party\Application\DTO\PartyItemDisplay;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * An item of a party as its members see it: the title, artist or series and artwork it showed when
 * it was added, for the current item, the waiting ones and those already played. Callers check
 * membership first; nothing here reads a member's libraries.
 */
interface PartyItemDisplayPortInterface
{
    public function item(Uuid $sessionId, PublicId $itemId): ?PartyItemDisplay;

    /** The item's artwork image when the party serves it; null otherwise, also once the image is gone. */
    public function artwork(Uuid $sessionId, PublicId $itemId): ?PartyArtworkFile;
}
