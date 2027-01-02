<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Deletes rows of an account that is being deleted, some at a time, before the account itself goes. Auth calls every
 * implementation, found by this interface's tag, in transactions that hold the lock of the deletions.
 *
 * Only rows that no other member sees belong here, and that leave nothing behind that refers to them. What others see,
 * such as a shared playlist or a party, goes with the account in one transaction, and so does what is stored meanwhile.
 */
#[AutoconfigureTag]
interface AccountDeletionPartInterface
{
    /**
     * Locks at most $most rows of one table, in the order in which the other writers of that table lock them.
     *
     * @return (\Closure(): void)|null deletes them; null when none are left
     */
    public function lockSome(Uuid $userId, int $most): ?\Closure;
}
