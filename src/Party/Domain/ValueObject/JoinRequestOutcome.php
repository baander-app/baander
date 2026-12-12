<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/** How a pending request to join a party was settled. */
enum JoinRequestOutcome: string
{
    /** The host let the user in, by admitting the request or by inviting the user by name. */
    case Admitted = 'admitted';
    case Declined = 'declined';
    /** The user withdrew it. */
    case Cancelled = 'cancelled';
}
