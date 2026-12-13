<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Finds the party room a caller names. Any signed-in user may open a room's link; only its owner
 * manages it, and an administrator deletes any room.
 */
final readonly class PartyRoomAccess
{
    public function __construct(
        private PartyRoomRepositoryInterface $rooms,
    ) {
    }

    /** @throws NotFoundException when no party room has the public ID */
    public function room(PublicId $roomId): PartyRoom
    {
        return $this->rooms->findByPublicId($roomId) ?? throw new NotFoundException('Party room not found.');
    }

    /**
     * @throws NotFoundException     when no party room has the public ID
     * @throws AccessDeniedException when the room is not the user's
     */
    public function owned(PublicId $roomId, Uuid $userId): PartyRoom
    {
        return self::requireOwner($this->room($roomId), $userId);
    }

    /**
     * Locks the room's row inside the caller's transaction, as PartyRoomRepositoryInterface::lock() does.
     *
     * @throws NotFoundException when no party room has the public ID, or it was deleted meanwhile
     */
    public function lock(PublicId $roomId): PartyRoom
    {
        return $this->rooms->lock($this->room($roomId)->getId()) ?? throw new NotFoundException('Party room not found.');
    }

    /** @throws AccessDeniedException when the room is not the user's */
    public static function requireOwner(PartyRoom $room, Uuid $userId): PartyRoom
    {
        return $room->isOwnedBy($userId) ? $room : throw new AccessDeniedException('Only the room\'s owner manages it.');
    }
}
