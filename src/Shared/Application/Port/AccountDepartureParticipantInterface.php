<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A context that holds users in something other users share, such as a party, and takes a user
 * out of it when their account is deleted or disabled. Auth calls every implementation, found by
 * this interface's tag, so Auth never names the context.
 *
 * Auth calls each one inside the transaction that disables the account, and inside the first and the last one of its
 * deletion, once it holds
 * the user's row lock and before the commit, so a participant that fails rolls the whole change
 * back. A participant takes its own locks after that row lock. It only writes rows: it pushes
 * nothing to live connections and dispatches no event whose listeners do, because the transaction
 * can still roll back. Members learn of the departure from the committed rows, and what must end
 * after the commit belongs to an AccountDepartureFollowUpInterface.
 */
#[AutoconfigureTag]
interface AccountDepartureParticipantInterface
{
    /** Requires the open transaction that holds the user's row lock. */
    public function depart(Uuid $userId, AccountDepartureReason $reason): void;
}
