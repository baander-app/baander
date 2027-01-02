<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A context that ends, once the disable of an account or the first transaction of its deletion has
 * committed, what its account departure participant may not end inside the transaction, such as work
 * a member's playback keeps running.
 * Auth calls every implementation, found by this interface's tag, so Auth never names the context.
 *
 * Auth calls each one after the commit and before it closes the user's live connections, also when
 * an operator repeats the disable or the deletion, or a deletion that broke off is taken up. A
 * follow-up is best effort: the access stays ended whatever it does, so it logs its own failures,
 * and Auth logs any that still escape. What a follow-up fails to end, the context's own access
 * checks refuse.
 */
#[AutoconfigureTag]
interface AccountDepartureFollowUpInterface
{
    /** Runs after the commit that ended the access of the user's account. */
    public function departed(Uuid $userId): void;
}
