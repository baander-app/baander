<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * How a member's player keeps up with the party timeline, as its last report said: within the
 * drift bound, nudging its way back, or stalled while its media buffers.
 */
enum SyncHealth: string
{
    case InSync = 'in_sync';
    case CatchingUp = 'catching_up';
    case Buffering = 'buffering';
}
