<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Application\Actor;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * Stores who did what to whom, inside the transaction of the action, so that neither is committed
 * without the other. Super administrators read the records for one year.
 *
 * The record refers to the accounts, so storing it waits for an account deletion that holds them.
 * That deletion in turn waits for every row its cascade reaches. An action that changes such a row
 * therefore calls {@see holdAccounts()} before anything else in its transaction. A party's turn need
 * not: the deletion locks the parties that refer to the user before it deletes the user's row.
 */
interface AdministratorActionsInterface
{
    /**
     * Locks the rows of both accounts FOR NO KEY UPDATE, in ID order. That waits for an account
     * deletion in progress and holds back the next one before it has locked anything else, and it
     * lets the actions that affect one user take turns.
     *
     * @param string $actor the administrator's user ID, or {@see Actor::CLI}
     *
     * @return bool whether the affected user's account exists once the locks are held
     *
     * @throws \LogicException without an open transaction
     */
    public function holdAccounts(string $actor, Uuid $affectedUser): bool;

    /**
     * An account that no longer exists is left out of the record.
     *
     * @param string               $actor   the administrator's user ID, or {@see Actor::CLI}
     * @param PublicId|null        $subject the party, room or person, which the record outlives
     * @param array<string, mixed> $details never a user ID, a name or an address: they would outlive the account
     *
     * @throws \LogicException without an open transaction
     */
    public function record(
        AdministratorAction $action,
        string $actor,
        ?Uuid $affectedUser = null,
        ?PublicId $subject = null,
        array $details = [],
    ): void;
}
