<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * Where a queued item stands in its party. An item whose media was deleted is unavailable in
 * any of these states: unavailability is the missing media reference, not a state of its own.
 */
enum ItemState: string
{
    case Queued = 'queued';
    case Played = 'played';
    case Skipped = 'skipped';
}
