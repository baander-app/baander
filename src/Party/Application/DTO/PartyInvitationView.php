<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** An invitation to a party as the party's host sees it. */
final readonly class PartyInvitationView
{
    /**
     * @param ?DateTimeImmutable $declinedAt when the user declined it; null while it is open
     * @param bool               $inParty    whether the user takes live part in the party
     */
    public function __construct(
        public PublicId $userId,
        public string $displayName,
        public DateTimeImmutable $invitedAt,
        public ?DateTimeImmutable $declinedAt,
        public bool $inParty,
    ) {
    }
}
