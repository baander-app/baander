<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A party's members: its live participants, and, once the party has ended, those whose
 * participation ended with it. A user's participation stays after they leave, as the record that
 * they took part, and joining again resumes it.
 */
interface PartyMemberPortInterface
{
    /**
     * Makes the user a live participant at the instant: a new participation, or their earlier
     * one resumed. The lease counts from the instant; without one, from the PHP clock's now.
     *
     * @throws PartyRefusedException when a participation of the user in another party went live first
     */
    public function join(Uuid $userId, Uuid $sessionId, ?DateTimeImmutable $at = null): PartyParticipant;

    /** The user's participation in the session, live or ended, as it is stored now. */
    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyParticipant;

    /** Whether the user is a member of the session, as stored now. */
    public function isMember(Uuid $userId, Uuid $sessionId): bool;

    /** @return list<PartyParticipant> the session's members, as stored now */
    public function findMembersBySession(Uuid $sessionId): array;

    public function countLiveBySession(Uuid $sessionId): int;

    /**
     * Every participation in the sessions, live or ended, as it is stored now.
     *
     * @param list<Uuid> $sessionIds
     *
     * @return list<PartyParticipant>
     */
    public function findBySessions(array $sessionIds): array;

    /**
     * Takes the user out of the session's members for the reason.
     *
     * @return bool whether the user was a member; false when they were not
     */
    public function leave(Uuid $userId, Uuid $sessionId, LeaveReason $reason): bool;

    /** Ends every live participation in the session for the reason. */
    public function leaveAll(Uuid $sessionId, LeaveReason $reason): void;

    public function save(PartyParticipant $participant): void;
}
