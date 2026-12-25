<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/** What the invited user made of an invitation. Either way it lets them join. */
enum InvitationStanding: string
{
    /** They have not declined it, whether or not they joined. */
    case Open = 'open';
    /** They declined it and have not joined since. */
    case Declined = 'declined';
}
