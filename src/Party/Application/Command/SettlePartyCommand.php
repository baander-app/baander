<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\Uuid;

/** Settles everything due on the party at the database clock's now, and answers the party as it then stands. */
final readonly class SettlePartyCommand
{
    public function __construct(
        public Uuid $sessionId,
    ) {
    }
}
