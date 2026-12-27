<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

interface CompanionAssociationStoreInterface
{
    public function createPairingCode(string $userId, string $codeHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void;

    /**
     * Consume an active unconsumed code, returning the owner id or null. The caller's transaction holds
     * the owner's account row from here on, before any row of the pairing.
     */
    public function consumePairingCode(string $codeHash): ?string;

    /** @param array{id: string, user_id: string, device_id: string, name: string, credential_hash: string, created_at: \DateTimeImmutable} $association */
    public function createAssociation(array $association): void;

    /** @return array<string, mixed>|null Active association matching id and credential hash for an enabled user. */
    public function associationByCredential(string $companionId, string $credentialHash): ?array;

    /** @return array<string, mixed>|null Active association context for an enabled user. */
    public function channelContext(string $companionId): ?array;

    /** @return list<array<string, mixed>> */
    public function listForOwner(string $userId): array;

    public function markSeen(string $companionId): void;

    /** Mark the association inactive. The caller's transaction holds the owner's account row from here on, before the association's. */
    public function revoke(string $userId, string $companionId): void;

    /** Whether the destination public id belongs to a destination registered by this companion device. */
    public function ownsDestination(string $userId, string $destinationPublicId, string $deviceId): bool;

    /** @return list<string> */
    public function destinationIdsForDevice(string $userId, string $deviceId): array;
}
