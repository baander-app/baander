<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** A person a party room remembers, as its owner sees them. */
final readonly class PartyRoomMemberView
{
    /** @param DateTimeImmutable $rememberedAt when their first invitation to one of the room's parties put them on the list */
    public function __construct(
        public PublicId $userId,
        public string $displayName,
        public DateTimeImmutable $rememberedAt,
    ) {
    }
}
