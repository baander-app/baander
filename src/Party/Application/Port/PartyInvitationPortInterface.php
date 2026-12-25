<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Domain\ValueObject\InvitationStanding;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Which users a party session's host has invited to it, and which of them declined.
 *
 * Each write reads the invitation first, so the caller serialises the writes of one session by
 * holding that session's row lock; two unserialised invitations of one user would collide on the
 * unique index.
 */
interface PartyInvitationPortInterface
{
    /**
     * Invites the user unless they hold an open invitation; a repeated call keeps it and its
     * creation time. An invitation they declined is replaced by a new one.
     *
     * @return bool whether a new invitation was stored
     */
    public function invite(Uuid $userId, Uuid $sessionId): bool;

    /** Deletes the user's invitation. True when one was deleted. */
    public function revoke(Uuid $userId, Uuid $sessionId): bool;

    /** Records that the user declined their invitation, once: a repeated call keeps the first instant. */
    public function decline(Uuid $userId, Uuid $sessionId, DateTimeImmutable $at): void;

    /** Takes back that the user declined their invitation. */
    public function reopen(Uuid $userId, Uuid $sessionId): void;

    /** The standing of the user's invitation as it is stored now; null for a user who holds none. */
    public function standing(Uuid $userId, Uuid $sessionId): ?InvitationStanding;

    /** How many invitations the session holds, open and declined. */
    public function countBySession(Uuid $sessionId): int;
}
