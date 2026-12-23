<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Manages paired local companions and the dedicated companion channel authority. */
interface CompanionAssociationInterface
{
    /** @return array{code:string,expiresAt:string} */
    public function createPairingCode(Uuid $owner): array;

    /** @return array{id:string,credential:string,deviceId:string,name:string} */
    public function register(string $code, string $name): array;

    /** @return array{ticket:string,expiresAt:string,url:string} */
    public function channelTicket(string $companionId, #[\SensitiveParameter] string $credential, string $origin): array;

    /** @return array<string,mixed>|null */
    public function channelContext(string $companionId): ?array;

    /** @return list<array<string,mixed>> */
    public function list(Uuid $owner): array;

    public function revoke(Uuid $owner, string $companionId): void;

    /** Revokes the companion that runs on this device, if one does. */
    public function revokeOnDevice(Uuid $owner, Uuid $deviceId): void;

    /** @return array{ownerId:string,deviceId:string} */
    public function authorize(string $companionId, #[\SensitiveParameter] string $credential): array;

    /**
     * Validate a companion credential and destination ownership for receiver grants.
     *
     * @return array{ownerId:string,deviceId:string}
     */
    public function authorizeDestination(string $companionId, #[\SensitiveParameter] string $credential, string $destinationPublicId): array;

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function endpointInput(string $companionId, array $input): array;
}
