<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** The host moves a waiting item to another place among the items waiting in the queue. */
final readonly class MovePartyItemCommand
{
    /**
     * @param int $index the item's new place among the waiting items, from 0; past the last puts it last
     *
     * @throws InvalidInputException for a negative index
     */
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
        public Uuid $requestId,
        public PublicId $itemId,
        public int $index,
    ) {
        if ($index < 0) {
            throw new InvalidInputException('A place in the queue counts from 0.');
        }
    }
}
