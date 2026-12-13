<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Deletes a party room with its remembered people and its ended parties, by its owner or by an administrator. */
final readonly class DeletePartyRoomCommand
{
    /**
     * @param ?Uuid $actorUserId     the room's owner, or the super admin who deletes it as an administrator; null for an
     *                               administrator at the console
     * @param bool  $byAdministrator whether an administrator deletes the room; the actor then need not own it
     */
    public function __construct(
        public PublicId $roomId,
        public ?Uuid $actorUserId,
        public bool $byAdministrator = false,
    ) {
    }
}
