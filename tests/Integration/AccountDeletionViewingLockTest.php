<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Command\RecordPartyHistoryCommand;
use App\Activity\Application\Command\RecordVideoProgressCommand;
use App\Activity\Application\Command\SetWatchedCommand;
use App\Activity\Application\CommandHandler\RecordPartyHistoryHandler;
use App\Activity\Application\CommandHandler\RecordVideoProgressHandler;
use App\Activity\Application\CommandHandler\SetWatchedHandler;
use App\Activity\Application\DTO\WatchedMarkVideoMove;
use App\Activity\Application\Port\SeriesViewingProgressPortInterface;
use App\Activity\Application\Port\SongPlayRowsInterface;
use App\Activity\Application\Command\VideoProgressAction;
use App\Activity\Domain\Model\WatchedMark;
use App\Activity\Domain\Repository\ResumePositionRepositoryInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Activity\Infrastructure\Doctrine\Repository\ResumePositionRepository;
use App\Activity\Infrastructure\Doctrine\Repository\WatchedMarkRepository;
use App\Activity\Infrastructure\Doctrine\SeriesViewingProgress;
use App\Activity\Infrastructure\Doctrine\ViewingMemberLock;
use App\Activity\Infrastructure\Doctrine\WatchedMarkMove;
use App\Auth\Application\Port\WebSocketTicketIssuerInterface;
use App\Catalog\Application\Dto\WatchableTarget;
use App\Catalog\Application\Dto\WatchableTargets;
use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\SongLookupInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Session\Application\Port\PlaybackViewingAuthorityInterface;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Session\Application\Service\CompanionAssociationCoordinator;
use App\Session\Application\Service\ReceiverPlaybackGrantCoordinator;
use App\Session\Domain\Model\Device\Device;
use App\Session\Domain\Repository\Device\DeviceRepositoryInterface;
use App\Session\Infrastructure\Doctrine\CompanionAssociationStore;
use App\Session\Infrastructure\Doctrine\PlaybackStore;
use App\Session\Infrastructure\Doctrine\ReceiverPlaybackGrantStore;
use App\Session\Infrastructure\Doctrine\Repository\DeviceDoctrineRepository;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Fixtures\Session\PlaybackPersistenceFixture;
use App\Tests\Support\FixtureTables;
use App\Tests\Unit\Party\Application\PartySettings;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;

require_once dirname(__DIR__) . '/Fixtures/Session/playback-concurrent-transfer.php';

/**
 * Whatever writes a member's viewing, playback or companion rows locks the member's account first. Otherwise it
 * holds such a row when a foreign key makes it wait for the account, which the deletion of the
 * account holds while its cascade waits for the row.
 *
 * Each test starts the deletion in a child process after the first write of the production code and
 * before its next one, and both must complete.
 */
final class AccountDeletionViewingLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    /** The tables whose rows go with their member, beside those of the race's own schema. */
    private const array MEMBER_TABLES = [
        'resume_positions', 'series_viewing_progress', 'watched_marks',
        'listening_sessions', 'playback_destinations', 'receiver_playback_grants',
        'devices', 'companion_pairing_codes', 'companion_associations',
    ];

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    /** @var array{process: resource, output: resource, application: string}|null */
    private ?array $deletion = null;

    /** What the deletion waited for: the table and the row. */
    private ?string $wait = null;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, [
            ...self::MEMBER_TABLES, 'tv_episodes', 'video_placements', 'video_placement_episode', 'watched_mark_moves',
        ]);
        foreach (self::MEMBER_TABLES as $table) {
            $this->observer->executeStatement("ALTER TABLE {$table} ADD CONSTRAINT fk_{$table}_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE");
        }
        $this->member = $this->user('Member');
    }

    public function testMarkingAnEpisodeAsWatched(): void
    {
        $episode = $this->episode();
        $this->marks()->save(WatchedMark::episode($this->member['id'], $episode));

        new SetWatchedHandler(
            new ViewingMemberLock($this->writer),
            $this->titles($episode, Uuid::v7()),
            $this->positionsAfterTheDeletionStarted(),
            $this->marks(),
            PartyCreationRace::transaction($this->manager, null),
            new NativeClock(),
        )(new SetWatchedCommand($this->member['id'], 'episode', new PublicId(), true));

        $this->assertTheDeletionWaitedForTheAccount();
    }

    public function testReportingProgress(): void
    {
        [$episode, $video] = [$this->episode(), Uuid::v7()];
        $this->writer->transactional(fn () => $this->positions()->record($this->member['id'], $video, 40.0, new DateTimeImmutable('-1 minute'), false));
        $real = new SeriesViewingProgress($this->writer);
        $series = $this->createStub(SeriesViewingProgressPortInterface::class);
        $series->method('recordPlayback')->willReturnCallback(function (Uuid $member, Uuid $id, DateTimeImmutable $at, ?Uuid $completed) use ($real): void {
            $this->startTheDeletion();
            $real->recordPlayback($member, $id, $at, $completed);
        });

        new RecordVideoProgressHandler(
            new ViewingMemberLock($this->writer),
            $this->titles($episode, $video),
            $this->createStub(WatchMembershipPortInterface::class),
            $this->positions(),
            $this->marks(),
            PartyCreationRace::transaction($this->manager, null),
            new NativeClock(),
            $this->createStub(SystemSettingsPortInterface::class),
            $series,
            $this->createStub(PlaybackViewingAuthorityInterface::class),
        )(new RecordVideoProgressCommand($this->member['id'], new PublicId(), 'episode', new PublicId(), 20.0, VideoProgressAction::Pause, new DateTimeImmutable()));

        $this->assertTheDeletionWaitedForTheAccount();
    }

    public function testRecordingAPartysVideo(): void
    {
        $episode = $this->episode();
        $this->marks()->save(WatchedMark::episode($this->member['id'], $episode));

        new RecordPartyHistoryHandler(
            new PartySettings()->userSettings(),
            new ViewingMemberLock($this->writer),
            $this->titles($episode, Uuid::v7()),
            $this->marks(),
            $this->positionsAfterTheDeletionStarted(),
            $this->createStub(SongPlayRowsInterface::class),
            $this->createStub(LibraryReadScopeProviderInterface::class),
            $this->createStub(SongLookupInterface::class),
            $this->createStub(MessageBusInterface::class),
            PartyCreationRace::transaction($this->manager, null),
        )(new RecordPartyHistoryCommand([$this->member['id']], Uuid::v7(), null, new DateTimeImmutable()));

        $this->assertTheDeletionWaitedForTheAccount();
    }

    public function testMovingTheMarksOfAnEpisode(): void
    {
        $staying = $this->user('Staying member');
        [$before, $after] = [$this->episode(), $this->episode()];
        $real = $this->marks();
        $real->save(WatchedMark::episode($this->member['id'], $before));
        $real->save(WatchedMark::episode($staying['id'], $before));
        $marks = $this->createStub(WatchedMarkRepositoryInterface::class);
        $marks->method('findByEpisodeIds')->willReturnCallback($real->findByEpisodeIds(...));
        $marks->method('delete')->willReturnCallback($real->delete(...));
        $marks->method('save')->willReturnCallback(function (WatchedMark $mark) use ($real): void {
            $this->startTheDeletion();
            $real->save($mark);
        });

        $this->writer->transactional(fn () => new WatchedMarkMove($this->writer, $marks)->move(
            Uuid::v7(),
            [new WatchedMarkVideoMove(Uuid::v7(), [$before], [$after])],
            [],
        ));

        $this->assertTheDeletionWaitedForTheAccount();
        self::assertSame(
            [[$staying['id']->toString(), $after->toString()]],
            $this->observer->fetchAllNumeric('SELECT user_id, episode_id FROM watched_marks'),
            'The mark of the member who stays has moved.',
        );
    }

    public function testIssuingAReceiverGrant(): void
    {
        [$destination, $song] = $this->playback();

        $this->grants(fn () => $this->startTheDeletion())->issue($this->member['id'], [
            'destinationId' => $destination,
            'mediaKind' => 'song',
            'mediaPublicId' => $song,
        ]);

        $this->assertTheDeletionWaitedForTheAccount();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testRenewingAReceiverGrant(bool $withItsToken): void
    {
        [$destination, $song] = $this->playback();
        $issued = $this->grants(static fn () => null)->issue($this->member['id'], [
            'destinationId' => $destination,
            'mediaKind' => 'song',
            'mediaPublicId' => $song,
        ]);

        $grants = $this->grants(fn () => $this->startTheDeletion());
        $withItsToken
            ? $grants->renewWithToken($issued['id'], $issued['renewalToken'])
            : $grants->renew($this->member['id'], $issued['id']);

        $this->assertTheDeletionWaitedForTheAccount();
    }

    public function testPairingACompanion(): void
    {
        $companions = $this->companions(fn () => $this->startTheDeletion(), static fn () => null);

        $companions->register($companions->createPairingCode($this->member['id'])['code'], 'Living room');

        $this->assertTheDeletionWaitedForTheAccount();
    }

    public function testRemovingACompanion(): void
    {
        $companions = $this->companions(static fn () => null, fn () => $this->startTheDeletion());
        $companion = $companions->register($companions->createPairingCode($this->member['id'])['code'], 'Living room');
        [$destination, $song] = $this->playback();
        $this->observer->executeStatement('UPDATE playback_destinations SET device_id = ? WHERE public_id = ?', [$companion['deviceId'], $destination]);
        $this->grants(static fn () => null)->issue($this->member['id'], [
            'destinationId' => $destination,
            'mediaKind' => 'song',
            'mediaPublicId' => $song,
        ]);

        $companions->revoke($this->member['id'], $companion['id']);

        $this->assertTheDeletionWaitedForTheAccount();
    }

    public function testAWriteThatFindsTheAccountGoneIsRefused(): void
    {
        $this->observer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member['id']->toString()]);

        $this->expectException(NotFoundException::class);
        new SetWatchedHandler(
            new ViewingMemberLock($this->writer),
            $this->titles($this->episode(), Uuid::v7()),
            $this->positions(),
            $this->marks(),
            PartyCreationRace::transaction($this->manager, null),
            new NativeClock(),
        )(new SetWatchedCommand($this->member['id'], 'episode', new PublicId(), true));
    }

    private function startTheDeletion(): void
    {
        if ($this->deletion === null) {
            $this->deletion = $this->start('delete', $this->member['email']);
            $this->wait = $this->awaitWait($this->deletion);
        }
    }

    private function assertTheDeletionWaitedForTheAccount(): void
    {
        self::assertNotNull($this->deletion, 'The deletion must start between two writes.');
        self::assertSame(['done' => true], $this->finish($this->deletion));
        // Its DELETE strengthens the lock it already has on the account, which waits for the writer's
        // transaction. A cascade that waited for one of the writer's rows would name that row.
        self::assertStringStartsWith('transactionid ', (string) $this->wait);
        foreach (self::MEMBER_TABLES as $table) {
            self::assertSame(0, $this->observer->fetchOne("SELECT count(*) FROM {$table} WHERE user_id = ?", [$this->member['id']->toString()]), $table);
        }
    }

    private function marks(): WatchedMarkRepository
    {
        return new WatchedMarkRepository($this->writer, ArtistImportIdentityRace::entityManager($this->writer));
    }

    private function positions(): ResumePositionRepository
    {
        return new ResumePositionRepository($this->writer);
    }

    private function positionsAfterTheDeletionStarted(): ResumePositionRepositoryInterface
    {
        $positions = $this->createStub(ResumePositionRepositoryInterface::class);
        $positions->method('clear')->willReturnCallback(function (Uuid $member, array $videos, DateTimeImmutable $at): void {
            $this->startTheDeletion();
            $this->positions()->clear($member, $videos, $at);
        });

        return $positions;
    }

    private function titles(Uuid $episode, Uuid $video): WatchableTitlePortInterface
    {
        $targets = [new WatchableTarget('episode', $episode)];
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forMark')->willReturn(new WatchableTargets($targets, [$video]));
        $titles->method('forVideo')->willReturn(new WatchableTargets($targets, [$video]));
        $titles->method('forProgress')->willReturn(new WatchableVideo($video, 1000.0, $targets, seriesId: Uuid::v7()));

        return $titles;
    }

    /** @param \Closure(): mixed $beforeTheMediaCheck */
    private function grants(\Closure $beforeTheMediaCheck): ReceiverPlaybackGrantCoordinator
    {
        $manager = PlaybackPersistenceFixture::manager($this->writer);
        $access = $this->createStub(PlaybackMediaAccessInterface::class);
        $access->method('assertTrackAccess')->willReturnCallback(static function () use ($beforeTheMediaCheck): void {
            $beforeTheMediaCheck();
        });

        return new ReceiverPlaybackGrantCoordinator(
            new ReceiverPlaybackGrantStore($manager),
            new PlaybackStore($manager),
            PartyCreationRace::transaction($manager, null),
            $access,
        );
    }

    /**
     * @param \Closure(): mixed $beforeTheDevice runs before a pairing stores the companion's device
     * @param \Closure(): mixed $beforeTheGrants runs before a removal ends the grants of the companion's receivers
     */
    private function companions(\Closure $beforeTheDevice, \Closure $beforeTheGrants): CompanionAssociationCoordinator
    {
        $manager = PlaybackPersistenceFixture::manager($this->writer);
        $devices = $this->createStub(DeviceRepositoryInterface::class);
        $devices->method('save')->willReturnCallback(static function (Device $device) use ($beforeTheDevice, $manager): void {
            $beforeTheDevice();
            new DeviceDoctrineRepository($manager)->save($device);
        });
        $real = $this->grants(static fn () => null);
        $grants = $this->createStub(ReceiverPlaybackGrantInterface::class);
        $grants->method('revokeDestination')->willReturnCallback(static function (Uuid $owner, string $destination) use ($beforeTheGrants, $real): void {
            $beforeTheGrants();
            $real->revokeDestination($owner, $destination);
        });

        return new CompanionAssociationCoordinator(
            new CompanionAssociationStore($manager),
            PartyCreationRace::transaction($manager, null),
            $devices,
            $this->createStub(WebSocketTicketIssuerInterface::class),
            $grants,
        );
    }

    /** @return array{string, string} the public IDs of a destination and of the song the member plays */
    private function playback(): array
    {
        [$destination, $song] = [new PublicId()->toString(), new PublicId()->toString()];
        $member = $this->member['id']->toString();
        $this->observer->executeStatement(
            "INSERT INTO playback_destinations (id, public_id, user_id, device_id, name, created_at) VALUES (gen_random_uuid(), ?, ?, gen_random_uuid(), 'Kitchen', now())",
            [$destination, $member],
        );
        $this->observer->executeStatement(
            "INSERT INTO listening_sessions (id, public_id, user_id, media, playback_state, desired_state, created_at, updated_at) VALUES (gen_random_uuid(), ?, ?, ?, 'playing', 'playing', now(), now())",
            [new PublicId()->toString(), $member, json_encode(['kind' => 'song', 'publicId' => $song], JSON_THROW_ON_ERROR)],
        );

        return [$destination, $song];
    }

    private function episode(): Uuid
    {
        $id = Uuid::v7();
        $this->observer->insert('tv_episodes', [
            'id' => $id->toString(),
            'public_id' => new PublicId()->toString(),
            'series_id' => Uuid::v7()->toString(),
            'name' => 'Episode',
        ]);

        return $id;
    }
}
