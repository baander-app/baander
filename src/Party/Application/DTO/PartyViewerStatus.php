<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

/** Where a signed-in user stands with a party whose link they opened. */
enum PartyViewerStatus: string
{
    /** They take live part in it. */
    case Member = 'member';
    /** The host invited them, so they join from the link. */
    case Invited = 'invited';
    /** They may ask the host to let them in. */
    case CanAsk = 'can_ask';
    /** Their request to join waits for the host. */
    case Requested = 'requested';
    /** A decline or a removal keeps them out. */
    case Barred = 'barred';
    /** The party has ended. */
    case Ended = 'ended';
}
