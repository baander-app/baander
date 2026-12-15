<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface PartySessionPortInterface
{
    /** @param ?Uuid $roomId the party room the party starts in */
    public function createSession(
        Uuid $hostUserId,
        PartyKind $kind,
        int $maxMembers = 10,
        ?Uuid $roomId = null,
    ): SyncedPartySession;

    public function findByUuid(Uuid $uuid): ?SyncedPartySession;

    /** The session as it is stored now, read without a lock, or null when it does not exist. */
    public function findFreshByUuid(Uuid $uuid): ?SyncedPartySession;

    /**
     * Locks the party's row inside the caller's transaction and returns the session as it is
     * stored then, or null when it does not exist.
     *
     * A change of a party's members or host starts here: two of them then take turns, and the
     * second decides on what the first committed, not on a session loaded before the lock.
     */
    public function lockByUuid(Uuid $uuid): ?SyncedPartySession;

    public function findByPublicId(PublicId $publicId): ?SyncedPartySession;

    public function findByPublicIdentifier(string $publicId): ?SyncedPartySession;

    /**
     * Holds back every other party creation until the caller's transaction ends, so a creation
     * that counts the running parties after this lock sees every earlier creation committed.
     */
    public function lockCreations(): void;

    /** The party running in the party room, if any. */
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

    public function save(SyncedPartySession $session): void;

    public function delete(SyncedPartySession $session): void;
}
