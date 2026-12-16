<?php

declare(strict_types=1);

namespace App\Discovery\Domain\Repository;

use App\Discovery\Domain\Model\PairingSession;
use App\Discovery\Domain\ValueObject\PairingCode;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

interface PairingSessionRepositoryInterface
{
    public function save(PairingSession $session): void;

    public function persist(PairingSession $session): void;

    public function flush(): void;

    public function findByUuid(Uuid $uuid): ?PairingSession;

    public function findByPairingCode(PairingCode $code): ?PairingSession;

    /**
     * Locks the session with the code FOR NO KEY UPDATE and returns it as of the lock, also when
     * this unit of work loaded it earlier. Null when no session has the code, also when it was
     * deleted while the lock waited. Requires an open transaction; the lock holds until it ends.
     */
    public function lockByPairingCode(PairingCode $code): ?PairingSession;

    public function findPendingByServer(Uuid $serverId): ?PairingSession;

    public function delete(PairingSession $session): void;

    /** Deletes every session whose expiry is before $now, completed or not. */
    public function deleteExpired(DateTimeImmutable $now): void;
}
