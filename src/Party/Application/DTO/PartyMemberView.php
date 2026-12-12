<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\ValueObject\MemberRole;
use App\Shared\Domain\Model\PublicId;

final readonly class PartyMemberView
{
    public function __construct(
        public PartyParticipant $model,
        public MemberRole $role,
        public PublicId $userId,
        public PublicId $sessionId,
    ) {
    }
}
