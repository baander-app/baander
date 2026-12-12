<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

// The party is a scalar column, not an association: a participation changes, so it cannot be
// read-only, and a loaded participation must not lead a later flush to its removed party.
#[ORM\Entity]
#[ORM\Table(name: 'party_participants')]
#[ORM\UniqueConstraint(name: 'uniq_party_participants_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_party_participants_user_id_session_id', columns: ['user_id', 'session_id'])]
// A user takes part live in at most one party; the predicate is written as PostgreSQL reports it.
#[ORM\UniqueConstraint(name: 'uniq_party_participants_live', columns: ['user_id'], options: ['where' => '(left_at IS NULL)'])]
#[ORM\Index(name: 'idx_party_participants_session_id', columns: ['session_id'])]
class PartyParticipantEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'public_id')]
    private PublicId $publicId;

    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $sessionId;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $joinedAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $leftAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $leftReason = null;

    #[ORM\Column(type: 'text')]
    private string $memberState;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $followDevice = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $leaseExpiresAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $audioProfileId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $subtitleTrackId = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $syncHealth = null;

    #[ORM\Column(type: 'boolean')]
    private bool $itemLoaded = false;

    #[ORM\Column(type: 'boolean')]
    private bool $holdUsed = false;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $reportedPosition = null;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $reportedDrift = null;

    public function __construct(
        Uuid $id,
        PublicId $publicId,
        Uuid $userId,
        Uuid $sessionId,
        \DateTimeImmutable $joinedAt,
        string $memberState,
    ) {
        $this->id = $id;
        $this->publicId = $publicId;
        $this->userId = $userId;
        $this->sessionId = $sessionId;
        $this->joinedAt = $joinedAt;
        $this->memberState = $memberState;
        $this->updatedAt = $joinedAt;
    }

    public function getId(): Uuid { return $this->id; }
    public function getPublicId(): PublicId { return $this->publicId; }
    public function getUserId(): Uuid { return $this->userId; }
    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getJoinedAt(): \DateTimeImmutable { return $this->joinedAt; }
    public function getLeftAt(): ?\DateTimeImmutable { return $this->leftAt; }
    public function getLeftReason(): ?string { return $this->leftReason; }
    public function getMemberState(): string { return $this->memberState; }
    public function getFollowDevice(): ?string { return $this->followDevice; }
    public function getLeaseExpiresAt(): ?\DateTimeImmutable { return $this->leaseExpiresAt; }
    public function getAudioProfileId(): ?string { return $this->audioProfileId; }
    public function getSubtitleTrackId(): ?string { return $this->subtitleTrackId; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getSyncHealth(): ?string { return $this->syncHealth; }
    public function isItemLoaded(): bool { return $this->itemLoaded; }
    public function isHoldUsed(): bool { return $this->holdUsed; }
    public function getReportedPosition(): ?float { return $this->reportedPosition; }
    public function getReportedDrift(): ?float { return $this->reportedDrift; }

    public function setJoinedAt(\DateTimeImmutable $at): void { $this->joinedAt = $at; }
    public function setLeftAt(?\DateTimeImmutable $at): void { $this->leftAt = $at; }
    public function setLeftReason(?string $reason): void { $this->leftReason = $reason; }
    public function setMemberState(string $state): void { $this->memberState = $state; }
    public function setFollowDevice(?string $device): void { $this->followDevice = $device; }
    public function setLeaseExpiresAt(?\DateTimeImmutable $at): void { $this->leaseExpiresAt = $at; }
    public function setAudioProfileId(?string $id): void { $this->audioProfileId = $id; }
    public function setSubtitleTrackId(?string $id): void { $this->subtitleTrackId = $id; }
    public function setUpdatedAt(\DateTimeImmutable $at): void { $this->updatedAt = $at; }
    public function setSyncHealth(?string $health): void { $this->syncHealth = $health; }
    public function setItemLoaded(bool $loaded): void { $this->itemLoaded = $loaded; }
    public function setHoldUsed(bool $used): void { $this->holdUsed = $used; }
    public function setReportedPosition(?float $position): void { $this->reportedPosition = $position; }
    public function setReportedDrift(?float $drift): void { $this->reportedDrift = $drift; }
}
