<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger\Stamp;

use App\Party\Application\DTO\PartyMembership;

final readonly class PartyMemberResultStamp implements ResultStampInterface
{
    public function __construct(
        private PartyMembership $membership,
    ) {
    }

    public static function fromResult(mixed $result): ?static
    {
        return $result instanceof PartyMembership ? new self($result) : null;
    }

    public function getMembership(): PartyMembership
    {
        return $this->membership;
    }
}
