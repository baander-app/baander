<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for the PartyJoinRequest aggregate root.
 *
 * A request is made and then settled by deleting it, never changed, so every field is read-only.
 * Only the aggregate root and its repository implementation use this class.
 */
final class PartyJoinRequestState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly Uuid $userId,
        public readonly Uuid $sessionId,
        public readonly DateTimeImmutable $createdAt,
    ) {
    }
}
