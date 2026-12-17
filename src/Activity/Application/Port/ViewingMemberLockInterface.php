<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface ViewingMemberLockInterface
{
    /**
     * Locks the member's `users` row FOR KEY SHARE until the caller's transaction ends. Called
     * before the transaction writes any of the member's viewing rows, so it takes the row in the
     * order an account deletion does: the deletion's DELETE of the row then waits for the caller,
     * and the caller never holds a viewing row while its foreign-key check waits for the deletion.
     * Answers false when the account is gone, also once a deletion it waited for has committed.
     */
    public function hold(Uuid $memberId): bool;
}
