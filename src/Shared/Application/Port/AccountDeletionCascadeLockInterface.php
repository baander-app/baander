<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Locks the rows of another context that the DELETE of a user's row cascades to, in the order that
 * context's own writers lock them. A cascade locks a parent row before it deletes the parent's
 * children, so a writer that holds a child row and then locks the parent, by updating it or by
 * inserting a row that refers to it, would wait on the deletion while the deletion waits on it.
 * Locked here first, child before parent, such a writer finishes before the deletion holds the
 * parent.
 *
 * The account deletion's party departure calls every implementation, found by this interface's
 * tag, once it holds the user's parties and before it writes: a start locks its party before any
 * of these rows, and the party writes of the deletion reach some of them through their party
 * columns. Their order matters only where a writer holds rows of two of these contexts: a catalog merge
 * locks plays, loves and ratings before recommendations, and the priority of an implementation's tagged
 * item puts the deletion in the same order.
 */
#[AutoconfigureTag]
interface AccountDeletionCascadeLockInterface
{
    /** Requires the open transaction that deletes the user, holding the user's row lock. */
    public function lockFor(Uuid $userId): void;
}
