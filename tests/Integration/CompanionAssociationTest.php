<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Session\Application\Port\CompanionAssociationInterface;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationEntity;
use App\Shared\Application\Exception\ConflictException;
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

        $destinationId = Uuid::generate();
        $destinationPublicId = (new PublicId())->toString();
        $this->manager->persist(new PlaybackDestinationEntity(
            $destinationId,
            PublicId::fromString($destinationPublicId),
            $owner,
            Uuid::fromString($registered['deviceId']),
            Uuid::generate(),
            'Living room TV',
            ['song', 'video', 'volume'],
            new \DateTimeImmutable(),
            'dlna',
        ));
        $this->manager->flush();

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
}
