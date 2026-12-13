<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'party_sessions')]
#[ORM\UniqueConstraint(name: 'uniq_party_sessions_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_party_sessions_host_user_id', columns: ['host_user_id'])]
#[ORM\Index(name: 'idx_party_sessions_current_item_id', columns: ['current_item_id'])]
#[ORM\Index(name: 'idx_party_sessions_room_id', columns: ['room_id'])]
class SyncedPartySessionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'public_id')]
    private PublicId $publicId;

    #[ORM\Column(type: 'text')]
    private string $kind;

    /** Set to NULL by fk_party_sessions_host_user_id when the host's account is deleted. */
    #[ORM\Column(name: 'host_user_id', type: 'uuid', nullable: true)]
    private ?Uuid $hostUserId;

    #[ORM\Column(type: 'integer')]
    private int $maxMembers;

    /**
     * Written once, at the party's start. Set to NULL by fk_party_sessions_room_id when the room
     * is deleted, which no save writes back: the unit of work writes only the fields that change.
     */
    #[ORM\Column(name: 'room_id', type: 'uuid', nullable: true)]
    private ?Uuid $roomId;

    #[ORM\Column(type: 'boolean')]
    private bool $controlShared = false;

    #[ORM\Column(type: 'boolean')]
    private bool $waitForEveryone = false;

    /** Set to NULL by fk_party_sessions_current_item_id when the item is deleted. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $currentItemId = null;

    #[ORM\Column(type: 'text')]
    private string $playState = 'stopped';

    #[ORM\Column(type: 'float')]
    private float $anchorPosition = 0.0;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $anchorAt = null;

    #[ORM\Column(type: 'bigint')]
    private int $revision = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $stateDeadlineKind = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $stateDeadlineAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deadlineAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    /** True only once ended_at is set (chk_party_sessions_ended_by_administrator). */
    #[ORM\Column(type: 'boolean')]
    private bool $endedByAdministrator = false;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        Uuid $id,
        PublicId $publicId,
        string $kind,
        ?Uuid $hostUserId,
        int $maxMembers,
        \DateTimeImmutable $createdAt,
        ?Uuid $roomId = null,
    ) {
        $this->id = $id;
        $this->publicId = $publicId;
        $this->kind = $kind;
        $this->hostUserId = $hostUserId;
        $this->maxMembers = $maxMembers;
        $this->roomId = $roomId;
        $this->createdAt = $createdAt;
        $this->updatedAt = $createdAt;
    }

    public function getId(): Uuid { return $this->id; }
    public function getPublicId(): PublicId { return $this->publicId; }
    public function getKind(): string { return $this->kind; }
    public function getHostUserId(): ?Uuid { return $this->hostUserId; }
    public function getMaxMembers(): int { return $this->maxMembers; }
    public function getRoomId(): ?Uuid { return $this->roomId; }
    public function isControlShared(): bool { return $this->controlShared; }
    public function waitsForEveryone(): bool { return $this->waitForEveryone; }
    public function getCurrentItemId(): ?Uuid { return $this->currentItemId; }
    public function getPlayState(): string { return $this->playState; }
    public function getAnchorPosition(): float { return $this->anchorPosition; }
    public function getAnchorAt(): ?\DateTimeImmutable { return $this->anchorAt; }
    public function getRevision(): int { return $this->revision; }
    public function getStateDeadlineKind(): ?string { return $this->stateDeadlineKind; }
    public function getStateDeadlineAt(): ?\DateTimeImmutable { return $this->stateDeadlineAt; }
    public function getDeadlineAt(): ?\DateTimeImmutable { return $this->deadlineAt; }
    public function getEndedAt(): ?\DateTimeImmutable { return $this->endedAt; }
    public function isEndedByAdministrator(): bool { return $this->endedByAdministrator; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    public function setHostUserId(?Uuid $hostUserId): void { $this->hostUserId = $hostUserId; }
    public function setControlShared(bool $shared): void { $this->controlShared = $shared; }
    public function setWaitForEveryone(bool $wait): void { $this->waitForEveryone = $wait; }
    public function setCurrentItemId(?Uuid $itemId): void { $this->currentItemId = $itemId; }
    public function setPlayState(string $state): void { $this->playState = $state; }
    public function setAnchorPosition(float $position): void { $this->anchorPosition = $position; }
    public function setAnchorAt(?\DateTimeImmutable $at): void { $this->anchorAt = $at; }
    public function setRevision(int $revision): void { $this->revision = $revision; }
    public function setStateDeadlineKind(?string $kind): void { $this->stateDeadlineKind = $kind; }
    public function setStateDeadlineAt(?\DateTimeImmutable $at): void { $this->stateDeadlineAt = $at; }
    public function setDeadlineAt(?\DateTimeImmutable $at): void { $this->deadlineAt = $at; }
    public function setEndedAt(?\DateTimeImmutable $at): void { $this->endedAt = $at; }
    public function setEndedByAdministrator(bool $byAdministrator): void { $this->endedByAdministrator = $byAdministrator; }
    public function setUpdatedAt(\DateTimeImmutable $at): void { $this->updatedAt = $at; }
}
