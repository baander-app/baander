<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\SyncedPartySession;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface SyncedPartySessionRepositoryInterface
{
    public function save(SyncedPartySession $session): void;

    public function persist(SyncedPartySession $session): void;

    public function flush(): void;

    public function findByUuid(Uuid $uuid): ?SyncedPartySession;

    /**
     * The session as it is stored now, read without a lock, or null when it does not exist. A
     * session loaded earlier through the same unit of work is overwritten with the row.
     */
    public function findFreshByUuid(Uuid $uuid): ?SyncedPartySession;

    /**
     * Locks the session's row until the caller's transaction ends and returns the session as it
     * is stored then, or null when it does not exist. A session loaded earlier through the same
     * unit of work is overwritten with the locked row. Refused outside a transaction, where the
     * lock would end with the statement.
     */
    public function lockByUuid(Uuid $uuid): ?SyncedPartySession;

    public function findByPublicId(PublicId $publicId): ?SyncedPartySession;

    /**
     * Holds back every other party creation until the caller's transaction ends, so the next
     * creation counts the running parties after this one committed. Refused outside a
     * transaction, where the lock would end with the statement.
     */
    public function lockCreations(): void;

    /**
     * The party running in the party room, if any. The room's lock keeps a second one from
     * starting, so there is one at most.
     */
    public function findRunningInRoom(Uuid $roomId): ?SyncedPartySession;

    /** The parties that have not ended. */
    public function countRunning(): int;

    /**
     * Every party that has not ended, with its revision and whether its deadline_at has passed
     * on the database clock, the clock its timeline runs on.
     *
     * @return list<array{id: Uuid, revision: int, due: bool}>
     */
    public function findRunning(): array;

    /**
     * Active sessions in which the user is a live participant, as host or member, oldest first.
     *
     * @return SyncedPartySession[]
     */
    public function findActiveSessionsForMember(Uuid $userId): array;

    public function delete(SyncedPartySession $session): void;

    /**
     * Locks FOR UPDATE, in one statement and in ID order, every party with a row that refers to
     * the user: the parties the user hosts, takes or took part in, is invited to, barred from or
     * asked to join, the parties holding an item the user added or an event about the user, and
     * the parties of the user's party rooms. The locks last until the caller's transaction ends.
     * Refused outside a transaction, where they would end with the statement.
     */
    public function lockPartiesOf(Uuid $userId): void;

    /** Leaves every party the user hosts without a host. */
    public function clearHost(Uuid $userId): void;

    /**
     * Deletes, in one statement, up to the limit of the parties without a party room that ended
     * the given number of days or more before the database clock, oldest end first, with every
     * row that belongs to them. A party a concurrent transaction holds is passed over and goes
     * on a later call.
     *
     * @return int the parties deleted
     */
    public function purgeEnded(int $days, int $limit): int;
}
