<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Whether an account is a guest account, for the contexts that treat guests differently. */
interface GuestAccountsInterface
{
    /** False for an unknown account. */
    public function isGuest(Uuid $userId): bool;
}
