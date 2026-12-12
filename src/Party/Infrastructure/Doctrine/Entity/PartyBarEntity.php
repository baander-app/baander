<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

// A row is inserted and deleted, never updated, so the unit of work computes no changes for it
// and a loaded bar never leads a later flush to its removed party.
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'party_bars')]
#[ORM\UniqueConstraint(name: 'uniq_party_bars_user_id_session_id', columns: ['user_id', 'session_id'])]
#[ORM\Index(name: 'idx_party_bars_session_id', columns: ['session_id'])]
class PartyBarEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $sessionId;

    #[ORM\Column(type: 'text')]
    private string $source;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Uuid $id,
        Uuid $userId,
        Uuid $sessionId,
        string $source,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = $id;
        $this->userId = $userId;
        $this->sessionId = $sessionId;
        $this->source = $source;
        $this->createdAt = $createdAt;
    }

    public function getId(): Uuid { return $this->id; }
    public function getUserId(): Uuid { return $this->userId; }
    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getSource(): string { return $this->source; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
