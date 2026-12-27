<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Session\Application\Port\CompanionAssociationInterface;
use App\Session\Application\Port\DevicePortInterface;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationEntity;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class CompanionAssociationTest extends TestCase
{
    use OwnershipPersistenceHarness;

    public function testPairingCreatesOneDeviceOwnedDestinationAuthorityAndRevocationBlocksIt(): void
    {
        $owner = $this->createUser();
        $companions = $this->kernel->getContainer()->get('test.service_container')->get(CompanionAssociationInterface::class);
        $code = $companions->createPairingCode($owner)['code'];
        $before = new \DateTimeImmutable();
        $registered = $companions->register($code, 'Living room');
        $createdAt = $this->manager->getConnection()->fetchOne('SELECT created_at FROM companion_associations WHERE id = :id', ['id' => $registered['id']]);
        self::assertGreaterThanOrEqual($before, new \DateTimeImmutable((string) $createdAt), 'The association keeps the fraction of its creation time.');
        self::assertSame($registered['id'], $companions->channelContext($registered['id'])['id']);
        self::assertCount(1, $companions->list($owner));
        self::assertSame($registered['deviceId'], (string) $this->manager->getConnection()->fetchOne(
            'SELECT device_id FROM devices WHERE user_id = :owner AND device_id = :device',
            ['owner' => $owner->toString(), 'device' => $registered['deviceId']],
        ));

        try {
            $companions->register($code, 'Reused');
            self::fail('A pairing code must be single use.');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        $destinationPublicId = (new PublicId())->toString();
        $this->receiver($owner, $registered['deviceId'], $destinationPublicId);

        $authority = $companions->authorizeDestination($registered['id'], $registered['credential'], $destinationPublicId);
        self::assertSame($owner->toString(), $authority['ownerId']);
        self::assertSame($registered['deviceId'], $authority['deviceId']);

        try {
            $companions->authorizeDestination($registered['id'], str_repeat('0', 64), $destinationPublicId);
            self::fail('An invalid companion credential must be refused.');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        $companions->revoke($owner, $registered['id']);
        self::assertNull($companions->channelContext($registered['id']));
        self::assertSame([], $companions->list($owner));
        $this->expectException(ConflictException::class);
        $companions->authorize($registered['id'], $registered['credential']);
    }

    public function testEveryCodeThatPairsNothingIsRefusedInTheSameWords(): void
    {
        $companions = $this->kernel->getContainer()->get('test.service_container')->get(CompanionAssociationInterface::class);
        $connection = $this->manager->getConnection();
        $code = fn (?Uuid $owner = null): string => $companions->createPairingCode($owner ?? $this->createUser())['code'];
        $used = $code();
        $companions->register($used, 'Living room');
        $expired = $code();
        $connection->executeStatement("UPDATE companion_pairing_codes SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE code_hash = ?", [hash('sha256', $expired)]);
        $disabled = $code($blocked = $this->createUser());
        $connection->executeStatement('UPDATE users SET disabled = TRUE WHERE id = ?', [$blocked->toString()]);
        $orphaned = $code($deleted = $this->createUser());
        $this->deleteUser($deleted);

        $refusals = [];
        foreach (['unknown' => '0000-0000', 'used' => $used, 'expired' => $expired, 'disabled account' => $disabled, 'deleted account' => $orphaned] as $kind => $refused) {
            try {
                $companions->register($refused, 'Living room');
            } catch (ConflictException $error) {
                $refusals[$kind] = $error->getMessage();
            }
        }

        self::assertSame(['unknown', 'used', 'expired', 'disabled account', 'deleted account'], array_keys($refusals));
        $wordings = array_values(array_unique($refusals));
        self::assertSame(['The pairing code is invalid or expired.'], $wordings);
    }

    public function testForgettingTheDeviceEndsItsCompanionAndTheGrantsOfItsReceivers(): void
    {
        $owner = $this->createUser();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $companions = $container->get(CompanionAssociationInterface::class);
        $registered = $companions->register($companions->createPairingCode($owner)['code'], 'Living room');
        $kept = $companions->register($companions->createPairingCode($owner)['code'], 'Kitchen');
        $granted = $this->grant($owner, $this->receiver($owner, $registered['deviceId'], (new PublicId())->toString()));
        $keptGrant = $this->grant($owner, $this->receiver($owner, $kept['deviceId'], (new PublicId())->toString()));

        $devices = $container->get(DevicePortInterface::class);
        $device = array_find($devices->getDevices($owner), static fn(array $device): bool => $device['deviceId'] === $registered['deviceId']);
        self::assertNotNull($device);
        $devices->forgetDevice($owner, PublicId::fromString($device['publicId']));

        self::assertNull($companions->channelContext($registered['id']));
        self::assertSame([$kept['id']], array_column($companions->list($owner), 'id'));
        $connection = $this->manager->getConnection();
        self::assertSame([$keptGrant], $connection->fetchFirstColumn(
            'SELECT id FROM receiver_playback_grants WHERE user_id = :owner AND revoked_at IS NULL',
            ['owner' => $owner->toString()],
        ));
        self::assertNotNull($connection->fetchOne('SELECT revoked_at FROM receiver_playback_grants WHERE id = :id', ['id' => $granted]));
        $this->expectException(ConflictException::class);
        $companions->authorize($registered['id'], $registered['credential']);
    }

    private function receiver(Uuid $owner, string $deviceId, string $publicId): Uuid
    {
        $id = Uuid::generate();
        $this->manager->persist(new PlaybackDestinationEntity(
            $id,
            PublicId::fromString($publicId),
            $owner,
            Uuid::fromString($deviceId),
            Uuid::generate(),
            'Living room TV',
            ['song', 'video', 'volume'],
            new \DateTimeImmutable(),
            'dlna',
        ));
        $this->manager->flush();

        return $id;
    }

    private function grant(Uuid $owner, Uuid $destination): string
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $sessions = $container->get(PlaybackStoreInterface::class);
        $container->get(TransactionPortInterface::class)->run(static function () use ($sessions, $owner): void {
            $sessions->saveSession($sessions->lockSession($owner->toString()));
        });
        $id = Uuid::generate()->toString();
        $this->manager->getConnection()->executeStatement(<<<'SQL'
            INSERT INTO receiver_playback_grants
                (id, user_id, session_id, destination_id, media_kind, media_public_id, delivery, token_hash, created_at, expires_at)
            SELECT :id, user_id, id, :destination, 'song', :media, '{}', :hash, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP + interval '5 minutes'
              FROM listening_sessions WHERE user_id = :owner
            SQL, [
                'id' => $id,
                'destination' => $destination->toString(),
                'media' => (new PublicId())->toString(),
                'hash' => hash('sha256', $id),
                'owner' => $owner->toString(),
            ]);

        return $id;
    }
}
