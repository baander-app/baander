<?php

declare(strict_types=1);

namespace App\Party\Infrastructure;

use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\SyncedPartySessionRepositoryInterface;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final readonly class PartySessionService implements PartySessionPortInterface
{
    public function __construct(
        private SyncedPartySessionRepositoryInterface $sessionRepository,
    ) {
    }

    public function createSession(Uuid $hostUserId, PartyKind $kind, int $maxMembers = 10): SyncedPartySession
    {
        $session = SyncedPartySession::create($hostUserId, $kind, $maxMembers);
        $this->sessionRepository->save($session);

        return $session;
    }

    public function findByUuid(Uuid $uuid): ?SyncedPartySession
    {
        return $this->sessionRepository->findByUuid($uuid);
    }

    public function lockByUuid(Uuid $uuid): ?SyncedPartySession
    {
        return $this->sessionRepository->lockByUuid($uuid);
    }

    public function findByPublicId(PublicId $publicId): ?SyncedPartySession
    {
        return $this->sessionRepository->findByPublicId($publicId);
    }

    public function findByPublicIdentifier(string $publicId): ?SyncedPartySession
    {
        try {
            $id = PublicId::fromString($publicId);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $this->sessionRepository->findByPublicId($id);
    }

    public function lockCreations(): void
    {
        $this->sessionRepository->lockCreations();
    }

    public function countRunning(): int
    {
        return $this->sessionRepository->countRunning();
    }

    public function findActiveSessionsForMember(Uuid $userId): array
    {
        return $this->sessionRepository->findActiveSessionsForMember($userId);
    }

    public function startPlayback(Uuid $uuid, ?float $position = null): void
    {
        $session = $this->sessionRepository->findByUuid($uuid);
        if ($session !== null) {
            $session->startPlayback($position);
            $this->sessionRepository->save($session);
        }
    }

    public function pausePlayback(Uuid $uuid): void
    {
        $session = $this->sessionRepository->findByUuid($uuid);
        if ($session !== null) {
            $session->pausePlayback();
            $this->sessionRepository->save($session);
        }
    }

    public function seekTo(Uuid $uuid, float $position): void
    {
        $session = $this->sessionRepository->findByUuid($uuid);
        if ($session !== null) {
            $session->seekTo($position);
            $this->sessionRepository->save($session);
        }
    }

    public function save(SyncedPartySession $session): void
    {
        $this->sessionRepository->save($session);
    }

    public function delete(SyncedPartySession $session): void
    {
        $this->sessionRepository->delete($session);
    }
}
