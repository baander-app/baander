<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\Uuid;

/** The catalogue length of a party item's media, which ends the item on the party timeline. */
interface PartyMediaDurationPortInterface
{
    /** @return ?float seconds; null when the catalogue holds no length for the media, or the media is gone */
    public function duration(MediaKind $kind, Uuid $mediaId): ?float;
}
