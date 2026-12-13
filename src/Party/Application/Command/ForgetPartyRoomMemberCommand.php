<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * The owner of a party room takes a person off the room's list, so they ask to join its later
 * parties unless a host invites them again. The person travels as the public ID the owner named:
 * the handler resolves it only after it knows the caller owns the room.
 */
final readonly class ForgetPartyRoomMemberCommand
{
    public function __construct(
        public PublicId $roomId,
        public Uuid $ownerUserId,
        public PublicId $userPublicId,
    ) {
    }
}
