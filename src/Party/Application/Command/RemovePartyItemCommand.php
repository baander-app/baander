<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** The host takes a waiting item out of the queue. */
final readonly class RemovePartyItemCommand
{
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
        public Uuid $requestId,
        public PublicId $itemId,
    ) {
    }
}
