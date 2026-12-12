<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

/** Why an account departs: its deletion, or a disable, which is also how a guest's expiry ends their access. */
enum AccountDepartureReason
{
    case AccountDeleted;
    case AccessEnded;
}
