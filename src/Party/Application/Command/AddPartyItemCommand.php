<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Party\Application\DTO\PartyMediaReference;
use App\Shared\Domain\Model\Uuid;

/**
 * A member adds a video, episode, song or album to the end of the party's queue. The request
 * ID makes it idempotent: sent again, it answers with the revision it produced and adds nothing.
 */
final readonly class AddPartyItemCommand
{
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
        public Uuid $requestId,
        public PartyMediaReference $item,
    ) {
    }
}
