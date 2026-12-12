<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** An invitation to a running party that its user has not joined, as the user sees it. */
final readonly class PartyPendingInvitationView
{
    public function __construct(
        public PublicId $sessionId,
        public PartyKind $kind,
        public ?string $hostName,
        public DateTimeImmutable $invitedAt,
    ) {
    }
}
