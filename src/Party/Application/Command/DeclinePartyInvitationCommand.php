<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\Uuid;

final readonly class DeclinePartyInvitationCommand
{
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
    ) {
    }
}
