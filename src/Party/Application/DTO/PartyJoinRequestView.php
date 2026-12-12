<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** A pending request to join a party, as its host sees it. */
final readonly class PartyJoinRequestView
{
    public function __construct(
        public PublicId $userId,
        public string $displayName,
        public DateTimeImmutable $requestedAt,
        public DateTimeImmutable $lapsesAt,
    ) {
    }
}
