<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

// Rows change only through the grant store's guarded statements, never through a managed-entity flush.
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'receiver_playback_grants')]
#[ORM\UniqueConstraint(name: 'uniq_receiver_playback_grants_token_hash', columns: ['token_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_receiver_playback_grants_renewal_token_hash', columns: ['renewal_token_hash'])]
#[ORM\Index(name: 'idx_receiver_playback_grants_session_id_user_id', columns: ['session_id', 'user_id'])]
#[ORM\Index(name: 'idx_receiver_playback_grants_destination_id_user_id', columns: ['destination_id', 'user_id'])]
#[ORM\Index(name: 'idx_receiver_playback_grants_expires_at', columns: ['expires_at'])]
final class ReceiverPlaybackGrantEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $sessionId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $destinationId;

    #[ORM\Column(type: 'text')]
    private string $mediaKind;

    #[ORM\Column(type: 'text')]
    private string $mediaPublicId;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $delivery;

    #[ORM\Column(type: 'text')]
    private string $tokenHash;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $renewalTokenHash;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $renewedAt = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    /** @param array<string, mixed> $delivery */
    public function __construct(
        Uuid $id,
        Uuid $userId,
        Uuid $sessionId,
        Uuid $destinationId,
        string $mediaKind,
        string $mediaPublicId,
        array $delivery,
        string $tokenHash,
        ?string $renewalTokenHash,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $expiresAt,
    ) {
        $this->id = $id;
        $this->userId = $userId;
        $this->sessionId = $sessionId;
        $this->destinationId = $destinationId;
        $this->mediaKind = $mediaKind;
        $this->mediaPublicId = $mediaPublicId;
        $this->delivery = $delivery;
        $this->tokenHash = $tokenHash;
        $this->renewalTokenHash = $renewalTokenHash;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }
}
