<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * The access rule of every party route except join: a caller reaches a session only as a
 * member of it, and anyone else, also a user who has left, is answered as for a session that
 * does not exist. The host joins at the session's creation, so the rule covers the host too,
 * and a party's members keep reaching it after it ends. Join decides in its handler, which
 * also admits an invited user.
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
