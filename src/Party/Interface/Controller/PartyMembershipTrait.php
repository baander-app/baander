<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * The access rule of every party route a non-member has no use for: a caller reaches a session
 * only as a member of it, and anyone else, also a user who has left, is answered as for a
 * session that does not exist. The host joins at the session's creation, so the rule covers the
 * host too, and a party's members keep reaching it after it ends. The routes a user without a
 * place uses do not ask: the link preview, join, and asking to join or withdrawing the request.
 *
 * @property-read PartyMemberPortInterface $memberPort
 */
trait PartyMembershipTrait
{
    private function belongsTo(Uuid $sessionId, AuthenticatedUserIdentityInterface $user): bool
    {
        return $this->memberPort->isMember(Uuid::fromString($user->getId()), $sessionId);
    }
}
