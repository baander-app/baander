<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** chk_party_rooms_name keeps the name to 1 to 100 characters, as PartyRoom does. */
#[ORM\Entity]
#[ORM\Table(name: 'party_rooms')]
#[ORM\UniqueConstraint(name: 'uniq_party_rooms_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_party_rooms_owner_user_id', columns: ['owner_user_id'])]
class PartyRoomEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'public_id')]
    private PublicId $publicId;

    #[ORM\Column(name: 'owner_user_id', type: 'uuid')]
    private Uuid $ownerUserId;

    #[ORM\Column(type: 'text')]
    private string $name;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Uuid $id, PublicId $publicId, Uuid $ownerUserId, string $name, \DateTimeImmutable $createdAt)
    {
        $this->id = $id;
        $this->publicId = $publicId;
        $this->ownerUserId = $ownerUserId;
        $this->name = $name;
        $this->createdAt = $createdAt;
        $this->updatedAt = $createdAt;
    }

    public function getId(): Uuid { return $this->id; }
    public function getPublicId(): PublicId { return $this->publicId; }
    public function getOwnerUserId(): Uuid { return $this->ownerUserId; }
    public function getName(): string { return $this->name; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    public function setName(string $name): void { $this->name = $name; }
    public function setUpdatedAt(\DateTimeImmutable $updatedAt): void { $this->updatedAt = $updatedAt; }
}
