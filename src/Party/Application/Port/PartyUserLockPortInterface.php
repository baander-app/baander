<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Row locks a party change takes on users' rows inside its open transaction. A user's row comes
 * before a party's row in the lock order when the change locks both for the same user, as Auth's
 * disable and delete do: they hold the user's row FOR NO KEY UPDATE while the user leaves their
 * party.
 */
interface PartyUserLockPortInterface
{
    /**
     * Locks the row of a user who joins or starts a party FOR SHARE, which waits for a disable or
     * delete in progress and holds back the next one until the caller's transaction ends. So such
     * a change either finds the new participation or comes after it.
     *
     * @return bool whether the account exists, is enabled and is no guest at or past its expiry once the lock is held
     */
    public function holdForJoin(Uuid $userId): bool;

    /**
     * Locks the user's row FOR KEY SHARE before the caller stores a row that refers to the user,
     * so a deletion in progress is waited for and answered as an unknown user, rather than failing
     * the insert on its foreign key.
     *
     * @return bool whether the user exists once the lock is held
     */
    public function holdForReference(Uuid $userId): bool;
}
