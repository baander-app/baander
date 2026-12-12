<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * What a party's pending state deadline ends: the wait for players to load a new item, the
 * countdown to the next item, a hold for a buffering member, or the tail after the last member
 * who may host left.
 */
enum DeadlineKind: string
{
    case ItemStart = 'item_start';
    case Countdown = 'countdown';
    case Hold = 'hold';
    case TailEnd = 'tail_end';
}
