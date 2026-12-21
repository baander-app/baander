<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Session\Domain\Model\Device\Device;
use App\Session\Infrastructure\Doctrine\PlaybackClientPresence;
use App\Session\Infrastructure\Doctrine\PlaybackStore;
use App\Session\Infrastructure\Doctrine\Repository\DeviceDoctrineRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Session\PlaybackPersistenceFixture;
use App\Tests\Support\FinalSchemaBootstrap;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Fixtures/Session/playback-concurrent-transfer.php';

final class PlaybackClientPresenceTest extends TestCase
{
    private string $schema;
    private EntityManager $manager;
    private Connection $connection;
    private PlaybackStore $store;
    private PlaybackClientPresence $presence;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
        $this->schema = 'playback_presence_' . bin2hex(random_bytes(8));
        $this->connection = PlaybackPersistenceFixture::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FinalSchemaBootstrap::bootstrap($this->connection);
        $this->manager = PlaybackPersistenceFixture::manager($this->connection);
        $this->store = new PlaybackStore($this->manager);
        $this->presence = new PlaybackClientPresence($this->manager);
    }

    protected function tearDown(): void
    {
        if (!isset($this->manager)) {
            return;
        }
        $this->manager->close();
        $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
        $this->connection->close();
    }

    public function testATabIsGoneOnlyOnceItsLastRegistrationHasLapsedForTheWholeAbsence(): void
    {
        [$owner, $device] = $this->browser();
        $tab = Uuid::generate()->toString();
        $first = $this->register($owner, $device, $tab);
        self::assertFalse($this->isGone($owner, $tab, 60), 'A registered tab is present.');

        $this->lapse($first, '59 seconds');
        self::assertFalse($this->isGone($owner, $tab, 60));
        $this->lapse($first, '61 seconds');
        self::assertTrue($this->isGone($owner, $tab, 60));
        self::assertFalse($this->isGone($owner, $tab, 120), 'A longer absence is not over yet.');

        // The page reloads: its tab registers again, which retires the lapsed registration.
        $this->register($owner, $device, $tab);
        self::assertFalse($this->isGone($owner, $tab, 60));
    }

    public function testARetiredRegistrationStopsCountingWhenItWasRetiredNotWhenItWouldHaveLapsed(): void
    {
        [$owner, $device] = $this->browser();
        $tab = Uuid::generate()->toString();
        $incarnation = $this->register($owner, $device, $tab);
        // A close report retired it 61 seconds ago, while its lease still had time left.
        $this->connection->executeStatement(
            "UPDATE playback_destination_incarnations SET retired_at = clock_timestamp() - interval '61 seconds', expires_at = clock_timestamp() + interval '1 hour' WHERE id = ?",
            [$incarnation],
        );

        self::assertTrue($this->isGone($owner, $tab, 60));
    }

    public function testAnIdentityThatNamesNoDestinationOfTheOwnerIsNeverGone(): void
    {
        [$owner, $device] = $this->browser();
        [$stranger] = $this->browser();
        $tab = Uuid::generate()->toString();
        $this->lapse($this->register($owner, $device, $tab), '1 hour');

        self::assertTrue($this->isGone($owner, $tab, 60));
        self::assertFalse($this->isGone($stranger, $tab, 60), 'Another account has no such destination.');
        self::assertFalse($this->isGone($owner, Uuid::generate()->toString(), 60), 'An unknown identity has no presence to judge.');
        self::assertFalse($this->isGone($owner, 'native-client', 60), 'A client that names its streams otherwise has no destination.');
    }

    public function testAnIdentityWithoutAPlaybackDestinationIsUnregistered(): void
    {
        [$owner, $device] = $this->browser();
        [$stranger] = $this->browser();
        $tab = Uuid::generate()->toString();
        $this->register($owner, $device, $tab);

        self::assertSame([
            'unknown' => true,
            'native' => true,
            'stranger' => true,
        ], $this->presence->unregistered([
            'tab' => [$owner, $tab],
            'unknown' => [$owner, Uuid::generate()->toString()],
            'native' => [$owner, 'native-client'],
            'stranger' => [$stranger, $tab],
        ]));
    }

    public function testOneReadJudgesEachClientByItsOwnOwnerAndEndpoint(): void
    {
        [$owner, $device] = $this->browser();
        [$other, $otherDevice] = $this->browser();
        $closed = Uuid::generate()->toString();
        $open = Uuid::generate()->toString();
        $this->lapse($this->register($owner, $device, $closed), '1 hour');
        // The other account names a closed tab with the same identity, and keeps another tab open.
        $this->lapse($this->register($other, $otherDevice, $closed), '1 hour');
        $this->register($other, $otherDevice, $open);

        self::assertSame(['closed' => true, 'shared' => true], $this->presence->gone([
            'closed' => [$owner, strtoupper($closed)],
            'open' => [$other, $open],
            'shared' => [$other, $closed],
            'not-the-owner' => [$owner, $open],
            'native' => [$owner, 'native-client'],
        ], 60));
        self::assertSame([], $this->presence->gone([], 60));
    }

    private function isGone(Uuid $owner, string $endpoint, int $absentSeconds): bool
    {
        return $this->presence->gone([[$owner, $endpoint]], $absentSeconds) === [0 => true];
    }

    /** @return array{Uuid, string} an account and one of its browser devices */
    private function browser(): array
    {
        $owner = new UserEntity(new PublicId(), 'Playback presence owner', Uuid::generate()->toString() . '@baander.app', 'unused-password');
        $this->manager->persist($owner);
        $this->manager->flush();
        $device = Uuid::generate();
        new DeviceDoctrineRepository($this->manager)->save(Device::create($owner->getId(), $device, 'Playback presence browser'));

        return [$owner->getId(), $device->toString()];
    }

    /** @return string the incarnation the registration created */
    private function register(Uuid $owner, string $device, string $tab): string
    {
        return $this->connection->transactional(function () use ($owner, $device, $tab): string {
            $this->store->lockSession($owner->toString());

            return $this->store->register($owner->toString(), ['deviceId' => $device, 'endpointId' => $tab])['incarnationId'];
        });
    }

    private function lapse(string $incarnation, string $ago): void
    {
        $this->connection->executeStatement(
            'UPDATE playback_destination_incarnations SET expires_at = clock_timestamp() - CAST(? AS interval) WHERE id = ?',
            [$ago, $incarnation],
        );
    }
}
