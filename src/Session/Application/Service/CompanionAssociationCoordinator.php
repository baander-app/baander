<?php

declare(strict_types=1);

namespace App\Session\Application\Service;

use App\Auth\Application\Port\WebSocketTicketIssuerInterface;
use App\Session\Application\Port\CompanionAssociationInterface;
use App\Session\Application\Port\CompanionAssociationStoreInterface;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Session\Domain\Model\Device\Device;
use App\Session\Domain\Repository\Device\DeviceRepositoryInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;

final readonly class CompanionAssociationCoordinator implements CompanionAssociationInterface
{
    private const int PAIRING_CODE_LIFETIME_SECONDS = 600;

    public function __construct(
        private CompanionAssociationStoreInterface $store,
        private TransactionPortInterface $transactions,
        private DeviceRepositoryInterface $devices,
        private WebSocketTicketIssuerInterface $tickets,
        private ReceiverPlaybackGrantInterface $grants,
    ) {}

    public function createPairingCode(Uuid $owner): array
    {
        $raw = random_bytes(4) |> bin2hex(...) |> strtoupper(...);
        $code = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify('+' . self::PAIRING_CODE_LIFETIME_SECONDS . ' seconds');
        $this->store->createPairingCode($owner->toString(), hash('sha256', $code), $now, $expiresAt);

        return ['code' => $code, 'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM)];
    }

    public function register(string $code, string $name): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 128) {
            throw new InvalidInputException('Companion name must contain 1 to 128 characters.');
        }
        $normalized = strtoupper(preg_replace('/\s+/', '', $code) ?? '');
        if (preg_match('/^[A-F0-9]{4}-[A-F0-9]{4}$/D', $normalized) !== 1) {
            throw new ConflictException('The pairing code is invalid or expired.');
        }
        $codeHash = hash('sha256', $normalized);
        $credential = bin2hex(random_bytes(32));
        $id = new Uuid();

        return $this->transactions->run(function () use ($codeHash, $name, $credential, $id): array {
            $ownerId = $this->store->consumePairingCode($codeHash)
                ?? throw new ConflictException('The pairing code is invalid or expired.');
            $owner = Uuid::fromString($ownerId);
            $deviceId = new Uuid();
            $this->devices->save(Device::create($owner, $deviceId, $name));
            $this->store->createAssociation([
                'id' => $id->toString(),
                'user_id' => $ownerId,
                'device_id' => $deviceId->toString(),
                'name' => $name,
                'credential_hash' => hash('sha256', $credential),
                'created_at' => new \DateTimeImmutable(),
            ]);

            return ['id' => $id->toString(), 'credential' => $credential, 'deviceId' => $deviceId->toString(), 'name' => $name];
        });
    }

    public function channelTicket(string $companionId, #[\SensitiveParameter] string $credential, string $origin): array
    {
        $association = $this->store->associationByCredential($companionId, hash('sha256', $credential));
        if ($association === null) {
            throw new ConflictException('Companion authority is invalid.');
        }
        $ticket = $this->tickets->issueForCompanion($association['user_id'], $companionId, $origin);
        $this->store->markSeen($companionId);

        return ['ticket' => $ticket->ticket, 'expiresAt' => $ticket->expiresAt->format(\DateTimeInterface::ATOM), 'url' => '/api/ws?ticket=' . $ticket->ticket];
    }

    public function channelContext(string $companionId): ?array
    {
        return $this->store->channelContext($companionId);
    }

    public function list(Uuid $owner): array
    {
        return $this->store->listForOwner($owner->toString());
    }

    public function revoke(Uuid $owner, string $companionId): void
    {
        $this->transactions->run(function () use ($owner, $companionId): void {
            $context = $this->store->channelContext($companionId);
            $this->store->revoke($owner->toString(), $companionId);
            if ($context !== null && $context['user_id'] === $owner->toString()) {
                foreach ($this->store->destinationIdsForDevice($owner->toString(), $context['device_id']) as $destinationId) {
                    $this->grants->revokeDestination($owner, $destinationId);
                }
            }
        });
    }

    public function revokeOnDevice(Uuid $owner, Uuid $deviceId): void
    {
        $companion = array_find(
            $this->list($owner),
            static fn(array $association): bool => $association['device_id'] === $deviceId->toString(),
        );
        if ($companion !== null) {
            $this->revoke($owner, $companion['id']);
        }
    }

    public function authorize(string $companionId, #[\SensitiveParameter] string $credential): array
    {
        $association = $this->store->associationByCredential($companionId, hash('sha256', $credential));
        if ($association === null) {
            throw new ConflictException('Companion authority is invalid.');
        }
        $this->store->markSeen($companionId);

        return ['ownerId' => $association['user_id'], 'deviceId' => $association['device_id']];
    }

    public function authorizeDestination(string $companionId, #[\SensitiveParameter] string $credential, string $destinationPublicId): array
    {
        $authority = $this->authorize($companionId, $credential);
        if (!$this->store->ownsDestination($authority['ownerId'], $destinationPublicId, $authority['deviceId'])) {
            throw new ConflictException('The playback destination is not managed by this companion.');
        }

        return $authority;
    }

    public function endpointInput(string $companionId, array $input): array
    {
        $context = $this->store->channelContext($companionId);
        if ($context === null) {
            throw new ConflictException('Companion authority is invalid.');
        }
        $deviceId = $input['deviceId'] ?? null;
        if (!is_string($deviceId) || strtolower($deviceId) !== $context['device_id']) {
            throw new ConflictException('The companion may only register its own destinations.');
        }
        $kind = $input['kind'] ?? null;
        if (!in_array($kind, ['dlna', 'cast'], true)) {
            throw new InvalidInputException('The companion may only register DLNA or Cast destinations.');
        }
        $name = $input['name'] ?? $context['name'];
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 128) {
            throw new InvalidInputException('Companion receiver name must contain 1 to 128 characters.');
        }
        $capabilities = $input['capabilities'] ?? ['song', 'video'];
        if (!is_array($capabilities) || !array_is_list($capabilities)
            || array_intersect($capabilities, ['song', 'video']) === []
            || array_diff($capabilities, ['song', 'video', 'volume']) !== []) {
            throw new InvalidInputException('Companion receiver capabilities are invalid.');
        }

        return [
            'deviceId' => $deviceId,
            'endpointId' => $input['endpointId'] ?? null,
            'name' => $name,
            'kind' => $kind,
            'capabilities' => $capabilities,
            'tabId' => null,
            'localRecoveryEligible' => false,
            'pageId' => null,
        ];
    }
}
