<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\MemberState;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** A member of a party as a super admin oversees it. */
final readonly class PartyOverviewMember
{
    public function __construct(
        public PublicId $userId,
        public string $name,
        public MemberRole $role,
        public MemberState $state,
        public DateTimeImmutable $joinedAt,
    ) {
    }
}
