<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Application;

use App\Auth\Application\DTO\WebSocketTicket;
use App\Auth\Application\Port\WebSocketTicketIssuerInterface;
use App\Session\Application\Port\CompanionAssociationStoreInterface;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Session\Application\Service\CompanionAssociationCoordinator;
use App\Session\Domain\Repository\Device\DeviceRepositoryInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class CompanionAssociationCoordinatorTest extends TestCase
{
    private FakeCompanionStore $store;
    private CompanionAssociationCoordinator $service;

    protected function setUp(): void
    {
        $this->store = new FakeCompanionStore();
        $devices = $this->createMock(DeviceRepositoryInterface::class);
        $devices->expects($this->atLeastOnce())->method('save');
        $tickets = $this->createStub(WebSocketTicketIssuerInterface::class);
        $tickets->method('issueForCompanion')->willReturn(new WebSocketTicket(str_repeat('a', 64), new \DateTimeImmutable('+30 seconds')));
        $grants = $this->createStub(ReceiverPlaybackGrantInterface::class);
        $transactions = new class implements TransactionPortInterface {
            public function run(callable $operation): mixed
            {
                return $operation();
            }
        };
        $this->service = new CompanionAssociationCoordinator($this->store, $transactions, $devices, $tickets, $grants);
    }

    public function testPairingCodeIsSingleUseAndRegisterCreatesActiveAssociation(): void
    {
        $owner = Uuid::generate();
        $created = $this->service->createPairingCode($owner);
        self::assertMatchesRegularExpression('/^[A-F0-9]{4}-[A-F0-9]{4}$/D', $created['code']);
        self::assertArrayHasKey('expiresAt', $created);

        $registered = $this->service->register($created['code'], 'Living room');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $registered['credential']);
        self::assertCount(1, $this->service->list($owner));

        $this->expectException(ConflictException::class);
        $this->service->register($created['code'], 'Second');
    }

    public function testChannelTicketRequiresThePairedCredentialAndValidOrigin(): void
    {
        $owner = Uuid::generate();
        $registered = $this->service->register($this->service->createPairingCode($owner)['code'], 'Living room');
        $ticket = $this->service->channelTicket($registered['id'], $registered['credential'], 'https://baander.app');
        self::assertSame(str_repeat('a', 64), $ticket['ticket']);

        $this->expectException(ConflictException::class);
        $this->service->channelTicket($registered['id'], str_repeat('b', 64), 'https://baander.app');
    }

    public function testEndpointInputCannotClaimABrowserOrAnotherDevice(): void
    {
        $owner = Uuid::generate();
        $registered = $this->service->register($this->service->createPairingCode($owner)['code'], 'Living room');
        $input = $this->service->endpointInput($registered['id'], [
            'deviceId' => $registered['deviceId'],
            'endpointId' => (new Uuid())->toString(),
            'name' => 'TV',
            'kind' => 'dlna',
            'capabilities' => ['song', 'video', 'volume'],
            'localRecoveryEligible' => true,
        ]);
        self::assertSame('dlna', $input['kind']);
        self::assertFalse($input['localRecoveryEligible']);
        self::assertNull($input['pageId']);

        foreach ([
            ['deviceId' => (new Uuid())->toString(), 'kind' => 'dlna'],
            ['deviceId' => $registered['deviceId'], 'kind' => 'browser'],
            ['deviceId' => $registered['deviceId'], 'kind' => 'mobile'],
        ] as $invalid) {
            try {
                $this->service->endpointInput($registered['id'], $invalid + ['endpointId' => (new Uuid())->toString()]);
                self::fail('Invalid companion endpoint input must be rejected.');
            } catch (ConflictException|InvalidInputException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRevokeBlocksAuthorityAndRejectsUnknownDestination(): void
    {
        $owner = Uuid::generate();
        $registered = $this->service->register($this->service->createPairingCode($owner)['code'], 'Living room');
        $this->store->destinations[$owner->toString()] = [$registered['deviceId'] => ['publicId' => 'dest']];
        $this->store->ownedDestinations['dest'] = $registered['deviceId'];

        $authority = $this->service->authorizeDestination($registered['id'], $registered['credential'], 'dest');
        self::assertSame($owner->toString(), $authority['ownerId']);

        try {
            $this->service->authorizeDestination($registered['id'], $registered['credential'], 'other');
            self::fail('An unknown destination must be refused.');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        $this->service->revoke($owner, $registered['id']);
        self::assertNull($this->service->channelContext($registered['id']));
        $this->expectException(ConflictException::class);
        $this->service->authorize($registered['id'], $registered['credential']);
    }
}

final class FakeCompanionStore implements CompanionAssociationStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $codes = [];
    /** @var array<string, array<string, mixed>> */
    public array $associations = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $destinations = [];
    /** @var array<string, string> */
    public array $ownedDestinations = [];

    public function createPairingCode(string $userId, string $codeHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->codes[$codeHash] = ['user_id' => $userId, 'expires_at' => $expiresAt, 'consumed' => false];
    }

    public function consumePairingCode(string $codeHash): ?string
    {
        $code = $this->codes[$codeHash] ?? null;
        if ($code === null || $code['consumed']) {
            return null;
        }
        $this->codes[$codeHash]['consumed'] = true;

        return $code['user_id'];
    }

    public function createAssociation(array $association): void
    {
        $this->associations[$association['id']] = $association + ['last_seen_at' => null, 'revoked_at' => null];
    }

    public function associationByCredential(string $companionId, string $credentialHash): ?array
    {
        $row = $this->channelContext($companionId);

        return $row !== null && $this->associations[$companionId]['credential_hash'] === $credentialHash ? $row : null;
    }

    public function channelContext(string $companionId): ?array
    {
        $row = $this->associations[$companionId] ?? null;

        return $row !== null && $row['revoked_at'] === null ? $row : null;
    }

    public function listForOwner(string $userId): array
    {
        return array_values(array_filter($this->associations, static fn(array $row): bool => $row['user_id'] === $userId && $row['revoked_at'] === null));
    }

    public function markSeen(string $companionId): void
    {
        if (isset($this->associations[$companionId])) {
            $this->associations[$companionId]['last_seen_at'] = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
        }
    }

    public function revoke(string $userId, string $companionId): void
    {
        if (isset($this->associations[$companionId]) && $this->associations[$companionId]['user_id'] === $userId) {
            $this->associations[$companionId]['revoked_at'] = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
        }
    }

    public function ownsDestination(string $userId, string $destinationPublicId, string $deviceId): bool
    {
        return ($this->ownedDestinations[$destinationPublicId] ?? null) === $deviceId;
    }

    public function destinationIdsForDevice(string $userId, string $deviceId): array
    {
        $ids = [];
        foreach ($this->ownedDestinations as $publicId => $device) {
            if ($device === $deviceId) {
                $ids[] = 'dest-id-' . $publicId;
            }
        }

        return $ids;
    }
}
