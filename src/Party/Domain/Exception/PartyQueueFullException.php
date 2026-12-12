<?php

declare(strict_types=1);

namespace App\Party\Domain\Exception;

/** The party's queue holds as many items as a queue may, so it takes no more. */
final class PartyQueueFullException extends \DomainException
{
    public function __construct(int $limit)
    {
        parent::__construct(sprintf('A party queue holds at most %d items.', $limit));
    }
}
