<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;

/**
 * What a party room's link shows a signed-in user: the room, its owner, and the preview of the
 * party running in it. While no party runs the room waits, and there is nothing to ask to join.
 */
final readonly class PartyRoomPreview
{
    /** @param ?PartyLinkPreview $party the running party as its own link shows it to the user; null while the room waits */
    public function __construct(
        public PublicId $publicId,
        public string $name,
        public string $ownerName,
        public ?PartyLinkPreview $party,
    ) {
    }
}
