<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\PartyParticipant;
use App\Shared\Domain\Model\Uuid;

interface PartyParticipantRepositoryInterface
{
    public function save(PartyParticipant $participant): void;

    /**
     * The user's participation in the session, live or ended, as it is stored now, also when it
     * was loaded earlier through the same unit of work.
     */
    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyParticipant;

    /**
     * The session's members as they are stored now, also when one was loaded earlier through the
     * same unit of work: its live participants, and those whose participation ended only because
     * the party ended. In the order in which they joined.
     *
     * @return list<PartyParticipant>
     */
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
}
