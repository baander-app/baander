<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * How a live participant relates to the party timeline: following it, stepped out to play on
 * their own, or away because their following device has gone quiet.
 */
enum MemberState: string
{
    case Following = 'following';
    case SteppedOut = 'stepped_out';
    case Away = 'away';
}
