<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * How a member's player keeps up with the party timeline, as its last report said: within the
 * drift bound, nudging its way back, stalled while its media buffers, or without a stream because
 * the server refused to start one. Only buffering holds the party; a player without a stream
 * cannot catch up by waiting.
 */
enum SyncHealth: string
{
    case InSync = 'in_sync';
    case CatchingUp = 'catching_up';
    case Buffering = 'buffering';
    case NoStream = 'no_stream';
}
