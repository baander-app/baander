<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** A party room as its owner, and a super admin, lists it. */
final readonly class PartyRoomView
{
    /** @param ?PublicId $runningPartyId the party running in the room; null while it waits for the next one */
    public function __construct(
        public PublicId $publicId,
        public string $name,
        public PublicId $ownerUserId,
        public string $ownerName,
        public ?PublicId $runningPartyId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
