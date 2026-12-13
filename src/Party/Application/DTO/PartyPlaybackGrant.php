<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A party's leave for one live member to play one of its items, whoever's libraries hold it. */
final readonly class PartyPlaybackGrant
{
    /**
     * @param Uuid $itemId  the queue item the playback plays: the party's current item or one waiting in its queue
     * @param Uuid $mediaId the item's video or song
     */
    public function __construct(
        public Uuid $partyId,
        public PublicId $partyPublicId,
        public Uuid $itemId,
        public Uuid $mediaId,
    ) {
    }
}
