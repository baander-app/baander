<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

// A row is inserted and deleted, never updated, so the unit of work computes no changes for it
// and a loaded request never leads a later flush to its removed party. Only pending requests
// exist, so the unique index allows one pending request per user and party.
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'party_join_requests')]
#[ORM\UniqueConstraint(name: 'uniq_party_join_requests_user_id_session_id', columns: ['user_id', 'session_id'])]
#[ORM\Index(name: 'idx_party_join_requests_session_id', columns: ['session_id'])]
class PartyJoinRequestEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $sessionId;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Uuid $id,
        Uuid $userId,
        Uuid $sessionId,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = $id;
        $this->userId = $userId;
        $this->sessionId = $sessionId;
        $this->createdAt = $createdAt;
    }

    public function getId(): Uuid { return $this->id; }
    public function getUserId(): Uuid { return $this->userId; }
    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
