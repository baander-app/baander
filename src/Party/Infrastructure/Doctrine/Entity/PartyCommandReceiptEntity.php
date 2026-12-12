<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/** Inserted once per accepted command and never updated; its party's deletion removes it. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'party_command_receipts')]
class PartyCommandReceiptEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'session_id', type: 'uuid')]
    private Uuid $sessionId;

    #[ORM\Id]
    #[ORM\Column(name: 'request_id', type: 'uuid')]
    private Uuid $requestId;

    #[ORM\Column(type: 'bigint')]
    private int $revision;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(Uuid $sessionId, Uuid $requestId, int $revision, \DateTimeImmutable $createdAt)
    {
        $this->sessionId = $sessionId;
        $this->requestId = $requestId;
        $this->revision = $revision;
        $this->createdAt = $createdAt;
    }

    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getRequestId(): Uuid { return $this->requestId; }
    public function getRevision(): int { return $this->revision; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
