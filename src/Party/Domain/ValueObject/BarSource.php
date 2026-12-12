<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/** Who barred a user from a party, and how. A host's invitation by name lifts a host's bar; an administrator's stays. */
enum BarSource: string
{
    case DeclinedByHost = 'declined_by_host';
    case RemovedByHost = 'removed_by_host';
    case RemovedByAdministrator = 'removed_by_administrator';
}
