<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\ValueObject\MemberRole;

/** A live participant with the role they hold in their party, as a join leaves them. */
final readonly class PartyMembership
{
    public function __construct(
        public PartyParticipant $participant,
        public MemberRole $role,
    ) {
    }
}
