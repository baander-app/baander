<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

/** Why an account departs: the beginning and the end of its deletion, or a disable, which is also how a guest's expiry ends their access. */
enum AccountDepartureReason
{
    /** Nobody can use the account from now on. Its rows go later, the last of them with AccountDeleted. */
    case DeletionBegan;
    case AccountDeleted;
    case AccessEnded;
}
