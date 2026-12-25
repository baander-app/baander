<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\PartyInvitation;
use App\Shared\Domain\Model\Uuid;

interface PartyInvitationRepositoryInterface
{
    /** Stores a new invitation, or the user's answer to a stored one. */
    public function save(PartyInvitation $invitation): void;

    /** The invitation as it is stored now, whatever was loaded earlier. */
    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyInvitation;

    public function countBySession(Uuid $sessionId): int;

    public function delete(PartyInvitation $invitation): void;
}
