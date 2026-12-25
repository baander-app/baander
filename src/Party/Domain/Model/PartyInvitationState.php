<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal mutable state for the PartyInvitation aggregate root.
 *
 * Only the user's answer changes; the rest is fixed when the invitation is issued.
 * Only the aggregate root and its repository implementation use this class.
 */
final class PartyInvitationState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly Uuid $userId,
        public readonly Uuid $sessionId,
        public readonly DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $declinedAt = null,
    ) {
    }
}
