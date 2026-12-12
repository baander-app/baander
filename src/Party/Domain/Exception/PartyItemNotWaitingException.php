<?php

declare(strict_types=1);

namespace App\Party\Domain\Exception;

/**
 * The queue item is not waiting for its turn: it is the current item, or it has played or was
 * skipped. Only a waiting item can be moved or removed.
 */
final class PartyItemNotWaitingException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Only an item waiting in the queue can be moved or removed; skip the current item instead.');
    }
}
