<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\BarSource;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for the PartyBar aggregate root.
 *
 * A bar is imposed and lifted, never changed, so every field is read-only.
 * Only the aggregate root and its repository implementation use this class.
 */
final class PartyBarState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly Uuid $userId,
        public readonly Uuid $sessionId,
        public readonly BarSource $source,
        public readonly DateTimeImmutable $createdAt,
    ) {
    }
}
