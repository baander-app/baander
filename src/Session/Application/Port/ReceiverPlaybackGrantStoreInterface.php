<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

/**
 * Stores receiver delivery grants. The token is an opaque bearer capability for media delivery;
 * only its hash is stored, and the grant is addressable by its internal identity for renewal and
 * revocation by the owning account.
 */
interface ReceiverPlaybackGrantStoreInterface
{
    /** @return array{id:string,public_id:string}|null The owner's destination with this public identity. */
    public function destination(string $owner, string $publicId): ?array;

    /** @param array<string, mixed> $grant */
    public function insert(array $grant): void;

    /** @return array<string, mixed>|null The active grant for the presented token hash. */
    public function activeByTokenHash(string $tokenHash): ?array;

    /** @return array<string, mixed>|null The owner's grant, active or not. */
    public function find(string $owner, string $grantId): ?array;

    /** @return array{media:?array<string,mixed>,desired_state:string}|null The session's current selection and desired state. */
    public function sessionPlayback(string $owner, string $sessionId): ?array;

    /** The owner of the active grant matching its renewal credential hash, read without a lock. */
    public function ownerOfRenewal(string $grantId, string $renewalTokenHash): ?string;

    /** @return array<string, mixed>|null The active grant matching its renewal credential hash. */
    public function findActiveWithRenewalHash(string $grantId, string $renewalTokenHash): ?array;

    /** @return array<string, mixed>|null The owner's grant with its status after the guarded extension. */
    public function renew(string $owner, string $grantId, \DateTimeImmutable $expiresAt): ?array;

    public function revoke(string $owner, string $grantId): void;

    public function revokeForSession(string $owner, string $sessionId): void;

    public function revokeForDestination(string $owner, string $destinationId): void;
}
