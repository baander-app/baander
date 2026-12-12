<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Domain\Exception\PartyItemNotFoundException;
use App\Party\Domain\Exception\PartyItemNotWaitingException;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use Closure;

/** The answers to the host's move or removal of a queue item that is unknown or no longer waits. */
final class PartyQueueCuration
{
    /**
     * @template T
     *
     * @param Closure(): T $change
     *
     * @return T
     *
     * @throws NotFoundException when the queue holds no such item
     * @throws ConflictException when the item is current or finished
     */
    public static function run(Closure $change): mixed
    {
        try {
            return $change();
        } catch (PartyItemNotFoundException) {
            throw new NotFoundException('Queue item not found.');
        } catch (PartyItemNotWaitingException $notWaiting) {
            throw new ConflictException($notWaiting->getMessage());
        }
    }
}
