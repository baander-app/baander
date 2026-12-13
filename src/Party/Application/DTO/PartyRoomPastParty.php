<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** An ended party of a party room whose recap the viewer reads. */
final readonly class PartyRoomPastParty
{
    public function __construct(
        public PublicId $publicId,
        public PartyKind $kind,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $endedAt,
        public bool $endedByAdministrator,
    ) {
    }
}
