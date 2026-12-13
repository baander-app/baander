<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/**
 * A person a party room remembers. Inserted and deleted, never updated; its room's or its user's
 * deletion removes it. The primary key leads with the room, so it also serves the room's foreign key.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'party_room_members')]
#[ORM\Index(name: 'idx_party_room_members_user_id', columns: ['user_id'])]
class PartyRoomMemberEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'room_id', type: 'uuid')]
    private Uuid $roomId;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: 'remembered_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $rememberedAt;

    public function __construct(Uuid $roomId, Uuid $userId, \DateTimeImmutable $rememberedAt)
    {
        $this->roomId = $roomId;
        $this->userId = $userId;
        $this->rememberedAt = $rememberedAt;
    }

    public function getRoomId(): Uuid { return $this->roomId; }
    public function getUserId(): Uuid { return $this->userId; }
    public function getRememberedAt(): \DateTimeImmutable { return $this->rememberedAt; }
}
