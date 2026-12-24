<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Session\Domain\Model\Device\Device;
use App\Session\Infrastructure\Doctrine\PlaybackClientPresence;
use App\Session\Infrastructure\Doctrine\PlaybackStore;
use App\Session\Infrastructure\Doctrine\Repository\DeviceDoctrineRepository;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\DoctrineTransaction;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Tests\Unit\Transcode\FreeTranscodeSessionShare;
use App\Transcode\Application\Command\CleanupOrphanedJobsCommand;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\CommandHandler\CleanupOrphanedJobsHandler;
use App\Transcode\Application\CommandHandler\CreateTranscodeSessionHandler;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PlaybackEndReason;
use App\Transcode\Application\DTO\TranscodeExecutionClaim;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Service\StaleTranscodeSessionExpiry;
use App\Transcode\Application\Service\TranscodePlaybackControl;
use App\Transcode\Application\Service\TranscodeSessionControl;
use App\Transcode\Application\Service\TranscodeSessionShare;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\Model\TranscodeSessionState;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SessionPriority;
use App\Transcode\Domain\ValueObject\SessionState;
use App\Transcode\Infrastructure\Auth\AuthorizedPlayback;
use App\Transcode\Infrastructure\Doctrine\Entity\TranscodeJobEntity;
use App\Transcode\Infrastructure\Doctrine\Entity\TranscodeSessionEntity;
use App\Transcode\Infrastructure\Doctrine\Repository\TranscodeJobRepository;
use App\Transcode\Infrastructure\Doctrine\Repository\TranscodeSessionRepository;
use App\Transcode\Infrastructure\Doctrine\TranscodeRuntimeState;
use App\Transcode\Infrastructure\Doctrine\TranscodeSessionShareStore;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Transcode\TranscodeJobService;
use App\Transcode\Infrastructure\Transcode\TranscodeSessionService;
use App\Transcode\Infrastructure\VideoQualityChoices;
use App\Transcode\Interface\Console\TranscodeJobCleanupCommand;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

final class TranscodeSessionOwnershipPersistenceTest extends TestCase
{
    use OwnershipPersistenceHarness;
    use FreeTranscodeSessionShare;

    private ?Uuid $video = null;

    public function testOwnerIsAScalarUuidField(): void
    {
        $this->assertScalarUuidOwners([TranscodeSessionEntity::class => ['userId', 'user_id']]);
    }

    public function testDeclaredForeignKeyMatchesTheCatalog(): void
    {
        $this->assertDeclaredForeignKeysMatchCatalog(['transcode_sessions' => ['user_id', 'fk_transcode_sessions_user_id']]);
    }

    public function testSchemaComparisonIsCleanForTranscodeSessions(): void
    {
        $this->assertSchemaComparisonIsClean(['transcode_sessions']);
    }

    public function testSchemaComparisonIsCleanForMediaRuntimeAuthorities(): void
    {
        $this->assertSchemaComparisonIsClean(['transcode_runtime_state', 'audio_rendition_runtime']);
    }

    public function testJobsForTheSameVideoAndTierRemainScopedToTheirOwner(): void
    {
        $alice = $this->createUser();
        $bob = $this->createUser();
        $video = $this->createVideo();
        $tier = QualityTier::p720();
        $first = TranscodeJob::create($video, $tier, '/fixture/alice', $alice);
        $second = TranscodeJob::create($video, $tier, '/fixture/bob', $bob);
        $repository = new TranscodeJobRepository($this->manager);
        $repository->save($first);
        $repository->save($second);
        $unowned = new TranscodeJobEntity(new PublicId(), $video, $tier->name, ownerUserId: null);
        $this->manager->persist($unowned);
        $this->manager->flush();
        $this->manager->clear();
        self::assertTrue($repository->findByOwnerVideoAndQuality($alice, $video, $tier->name, requestId: $first->getRequestId())?->getId()->equals($first->getId()));
        self::assertTrue($repository->findByOwnerVideoAndQuality($bob, $video, $tier->name, requestId: $second->getRequestId())?->getId()->equals($second->getId()));
        self::assertSame([$first->getId()->toString()], array_map(static fn(TranscodeJob $job): string => $job->getId()->toString(), $repository->findActiveByOwnerAndVideo($alice, $video)));
        self::assertNull($repository->findByUuid($unowned->getId())?->getOwnerUserId());
    }

    public function testPresentationIdentityIsPersistedAndSeparatesSelectedAudioStreams(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $repository = new TranscodeJobRepository($this->manager);
        $firstSelection = new PresentationSelection('copy', 'source-hash', 2, 4, 'mp4');
        $secondSelection = new PresentationSelection('copy', 'source-hash', 2, 5, 'mp4');
        $first = TranscodeJob::createCopy($video, '/fixture/copy-first', $owner, $firstSelection, 1920, 1080);
        $second = TranscodeJob::createCopy($video, '/fixture/copy-second', $owner, $secondSelection, 1920, 1080);
        $repository->save($first);
        $repository->save($second);
        $this->manager->clear();
        self::assertSame($firstSelection->jsonSerialize(), $repository->findByUuid($first->getId())?->getPresentationSelection()?->jsonSerialize());
        self::assertTrue($repository->findByOwnerVideoAndQuality($owner, $video, 'copy', $firstSelection->canonicalKey(), $first->getRequestId())?->getId()->equals($first->getId()));
        self::assertTrue($repository->findByOwnerVideoAndQuality($owner, $video, 'copy', $secondSelection->canonicalKey(), $second->getRequestId())?->getId()->equals($second->getId()));
        self::assertNull($repository->findByOwnerVideoAndQuality($owner, $video, 'copy'));
        $this->assertSchemaComparisonIsClean(['transcode_jobs']);
    }

    public function testCurrentSessionsAreIsolatedByLogicalPlaybackRequest(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $selection = new PresentationSelection('copy', 'source-hash', 2, 4, 'mp4');
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        $transaction = new class($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed { return $this->connection->transactional(static fn (): mixed => $operation()); }
        };
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $expected = [];
        foreach (['first-client', 'second-client'] as $request) {
            $job = TranscodeJob::createCopy($video, '/fixture/' . $request, $owner, $selection, 1920, 1080, $request);
            $jobs->save($job);
            $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
            $sessions->save($session);
            $runtime->admit($job->getId(), $session->getId(), $request, new DesiredTranscodeState(AudioProfile::streamingStereo(), presentationSelection: $selection));
            $expected[$request] = [$job->getPublicId()->toString() => $session->getPublicId()->toString()];
        }
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $playback = new AuthorizedPlayback(
            $security,
            $connection,
            $this->createStub(MessageBusInterface::class),
            new NativeClock(),
            $this->createStub(AllowedQualityTiersPortInterface::class),
            $this->freeSessionShare(),
            $this->createStub(EncodePresentationPort::class),
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->createStub(VideoQualityChoicesPortInterface::class),
            new TranscodeStartupWait($runtime, $this->createStub(SleeperInterface::class), $this->freeSessionShare()),
        );
        foreach ($expected as $request => $sessions) {
            self::assertSame($sessions, array_map(static fn (PublicId $id): string => $id->toString(), $playback->findSessions($video, $request, [PublicId::fromString(array_key_first($sessions))])));
            self::assertSame([], $playback->findSessions($video, $request, []));
        }
        self::assertSame([], $playback->findSessions($video, 'unknown-client', [PublicId::fromString(array_key_first($expected['first-client']))]));
    }

    public function testPlaybackControlsChangeOnlyTheMatchingClientTiers(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        $transaction = new class($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed { return $this->connection->transactional(static fn (): mixed => $operation()); }
        };
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $jobService = new TranscodeJobService($jobs, $this->createStub(TranscodeStoragePortInterface::class), new EventDispatcher(), $runtime, $transaction, new NullLogger());
        $control = new TranscodePlaybackControl(
            self::sessionService($sessions, $runtime, $jobService, $transaction),
            $runtime,
            $transaction,
            $jobService,
        );
        $controlled = [];
        $protected = [];
        $mismatchedSession = null;
        foreach ([
            ['first-client', 'first-client', QualityTier::p360()],
            ['first-client', 'first-client', QualityTier::p720()],
            ['second-client', 'second-client', QualityTier::p360()],
            ['second-client', 'second-client', QualityTier::p720()],
            ['first-client', 'mismatched-client', QualityTier::p1080()],
        ] as [$jobRequest, $runtimeRequest, $tier]) {
            $job = TranscodeJob::create($video, $tier, '/fixture/' . $jobRequest . '/' . $tier->name, $owner, requestId: $jobRequest);
            $job->attachSession();
            $job->markInProgress();
            $jobs->save($job);
            $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
            $session->markPreparing();
            $session->markActive();
            $sessions->save($session);
            $runtime->admit($job->getId(), $session->getId(), $runtimeRequest, new DesiredTranscodeState(AudioProfile::streamingStereo()));
            if ($jobRequest === 'first-client' && $runtimeRequest === $jobRequest) {
                $controlled[] = [$job->getId(), $session->getId()];
            } else {
                $protected[$job->getId()->toString()] = $this->playbackRows($job->getId());
                if ($runtimeRequest !== $jobRequest) {
                    $mismatchedSession = $session;
                }
            }
        }
        self::assertNotNull($mismatchedSession);
        $allBefore = [];
        foreach ($controlled as [$jobId]) {
            $allBefore[$jobId->toString()] = $this->playbackRows($jobId);
        }
        self::assertNull($control->apply($mismatchedSession->getId(), 'ignored-control', status: 'paused'));
        foreach ($allBefore as $jobId => $snapshot) {
            self::assertSame($snapshot, $this->playbackRows(Uuid::fromString($jobId)), 'A mismatched source cannot change another client tier.');
        }

        foreach (['pause', 'seek', 'cancel'] as $operation) {
            match ($operation) {
                'pause' => $control->apply($controlled[0][1], 'first-client-pause', status: 'paused'),
                'seek' => $control->apply($controlled[0][1], 'first-client-seek', position: 17.25, seek: true),
                'cancel' => $control->apply($controlled[0][1], 'first-client-cancel', status: 'cancelled'),
            };
            foreach ($protected as $jobId => $snapshot) {
                self::assertSame($snapshot, $this->playbackRows(Uuid::fromString($jobId)), 'Other clients and mismatched runtime identities stay byte-for-byte unchanged.');
            }
            foreach ($controlled as [$jobId, $sessionId]) {
                $observed = $runtime->find($jobId);
                $session = $sessions->findByUuid($sessionId);
                $job = $jobs->findByUuid($jobId);
                self::assertNotNull($observed);
                self::assertNotNull($session);
                self::assertNotNull($job);
                self::assertSame('first-client', $job->getRequestId());
                self::assertSame($job->getRequestId(), $observed->requestId);
                self::assertSame($operation === 'cancel' ? 'cancelled' : 'paused', $observed->desired->status);
                self::assertSame($operation === 'cancel' ? SessionState::Cancelled : SessionState::Paused, $session->getSessionState());
                self::assertSame($operation === 'pause' ? 0.0 : 17.25, $observed->desired->position);
                self::assertSame($observed->desired->position, $session->getWallClockOffset());
                self::assertSame($operation === 'pause' ? 1 : 2, $observed->generation);
                self::assertSame($operation === 'cancel' ? 0 : 1, $job->getReferenceCount());
                self::assertSame($operation === 'cancel' ? 'cancelled' : 'in_progress', $job->getStatus()->value);
            }
            // One statement reads the runtimes of the named jobs, and of no other.
            $group = $runtime->findGroup([...array_column($controlled, 0), Uuid::generate()]);
            self::assertEqualsCanonicalizing(array_map(static fn (array $pair): string => $pair[0]->toString(), $controlled), array_keys($group));
            foreach ($controlled as [$jobId]) {
                self::assertEquals($runtime->find($jobId), $group[$jobId->toString()]);
            }
        }
        self::assertSame([], $runtime->findGroup([]));
    }

    public function testAbandonedSessionExpiresAndItsJobIsReclaimedWhileAFreshSessionStays(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        $transaction = new class($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed { return $this->connection->transactional(static fn (): mixed => $operation()); }
        };
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $storage = $this->createMock(TranscodeStoragePortInterface::class);
        $jobService = new TranscodeJobService($jobs, $storage, new EventDispatcher(), $runtime, $transaction, new NullLogger());
        $expiry = self::expiry($sessions, $runtime, $jobService, $transaction, new NullLogger());
        $handler = new CleanupOrphanedJobsHandler($jobService, $expiry, new NullLogger());
        $ids = [];
        foreach (['abandoned' => QualityTier::p360(), 'fresh' => QualityTier::p720(), 'paused' => QualityTier::p1080()] as $name => $tier) {
            $job = TranscodeJob::create($video, $tier, '/fixture/' . $name, $owner, requestId: $name . '-client');
            $job->attachSession();
            $job->markInProgress();
            $jobs->save($job);
            $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
            $session->markPreparing();
            $session->markActive();
            $sessions->save($session);
            $connection->transactional(static fn () => $runtime->admit($job->getId(), $session->getId(), $name . '-client', new DesiredTranscodeState(AudioProfile::streamingStereo(), position: 118.86)));
            $ids[$name] = [$job->getId(), $session->getId(), $session->getPublicId()];
        }
        // The abandoned client last reported or signed just over a day ago.
        $connection->executeStatement("UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '24 hours 1 minute' WHERE id = ?", [$ids['abandoned'][1]->toString()]);
        $connection->executeStatement("UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '23 hours' WHERE id = ?", [$ids['fresh'][1]->toString()]);
        // The paused client was last written just as long ago, but it still signs its stream URL.
        $connection->executeStatement("UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '24 hours 1 minute' WHERE id = ?", [$ids['paused'][1]->toString()]);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $playback = new AuthorizedPlayback(
            $security,
            $connection,
            $this->createStub(MessageBusInterface::class),
            new NativeClock(),
            $this->createStub(AllowedQualityTiersPortInterface::class),
            $this->freeSessionShare(),
            $this->createStub(EncodePresentationPort::class),
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->createStub(VideoQualityChoicesPortInterface::class),
            new TranscodeStartupWait($runtime, $this->createStub(SleeperInterface::class), $this->freeSessionShare()),
        );
        $playback->touchSessions([$ids['paused'][2]]);
        self::assertTrue((bool) $connection->fetchOne("SELECT updated_at > clock_timestamp() - interval '1 minute' FROM transcode_sessions WHERE id = ?", [$ids['paused'][1]->toString()]));
        // A session written within the last hour is left alone: a signing beside a playback report takes no row lock.
        $connection->executeStatement("UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '30 minutes' WHERE id = ?", [$ids['paused'][1]->toString()]);
        $playback->touchSessions([$ids['paused'][2]]);
        self::assertTrue((bool) $connection->fetchOne("SELECT updated_at < clock_timestamp() - interval '29 minutes' FROM transcode_sessions WHERE id = ?", [$ids['paused'][1]->toString()]));
        $this->manager->clear();
        $storage->expects(self::once())->method('deleteIfUnretained')->with('/fixture/abandoned')->willReturn(true);

        self::assertSame(['expired' => 1, 'cleaned' => 1], $handler(new CleanupOrphanedJobsCommand())->toArray());

        $this->manager->clear();
        // The job went with its output; its session and execution rows cascade with it.
        self::assertNull($jobs->findByUuid($ids['abandoned'][0]));
        self::assertNull($sessions->findByUuid($ids['abandoned'][1]));
        self::assertNull($runtime->find($ids['abandoned'][0]));
        $kept = $runtime->find($ids['fresh'][0]);
        self::assertNotNull($kept);
        self::assertSame('running', $kept->desired->status);
        self::assertSame('pending', $kept->outcome);
        self::assertSame(SessionState::Active, $sessions->findByUuid($ids['fresh'][1])?->getSessionState());
        self::assertSame(1, $jobs->findByUuid($ids['fresh'][0])?->getReferenceCount());
        self::assertSame(SessionState::Active, $sessions->findByUuid($ids['paused'][1])?->getSessionState());
        self::assertSame(1, $jobs->findByUuid($ids['paused'][0])?->getReferenceCount());
    }

    public function testASessionWhoseTabHasBeenUnregisteredForAMinuteExpiresWhileARegisteredTabAndAClientWithoutADestinationKeepTheirs(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        $transaction = new class($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed { return $this->connection->transactional(static fn (): mixed => $operation()); }
        };
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $jobService = new TranscodeJobService($jobs, $this->createStub(TranscodeStoragePortInterface::class), new EventDispatcher(), $runtime, $transaction, new NullLogger());
        $control = new TranscodeSessionControl($sessions, $runtime, $jobService, $transaction);
        $expiry = new StaleTranscodeSessionExpiry(new TranscodeSessionService($sessions, $control), $control, new NativeClock(), new NullLogger(),
            $jobService, new PlaybackClientPresence($this->manager));
        // Two tabs of one browser register their playback endpoints; a third client registers none.
        $device = Uuid::generate();
        new DeviceDoctrineRepository($this->manager)->save(Device::create($owner, $device, 'Browser'));
        $store = new PlaybackStore($this->manager);
        $tabs = [];
        foreach (['closed', 'open'] as $tab) {
            $tabs[$tab] = Uuid::generate()->toString();
            $connection->transactional(static function () use ($store, $owner, $device, $tabs, $tab): void {
                $store->lockSession($owner->toString());
                $store->register($owner->toString(), ['deviceId' => $device->toString(), 'endpointId' => $tabs[$tab]]);
            });
        }
        $clients = ['closed' => $tabs['closed'], 'open' => $tabs['open'], 'signed-url' => 'native-client'];
        $ids = [];
        foreach ($clients as $name => $client) {
            $job = TranscodeJob::create($video, QualityTier::p720(), '/fixture/' . $name, $owner, requestId: $client);
            $job->attachSession();
            $job->markInProgress();
            $jobs->save($job);
            $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
            $session->markPreparing();
            $session->markActive();
            $sessions->save($session);
            $connection->transactional(static fn () => $runtime->admit($job->getId(), $session->getId(), $client, new DesiredTranscodeState(AudioProfile::streamingStereo(), position: 0.0)));
            $ids[$name] = $session->getId();
        }
        $lapse = static fn (string $ago) => $connection->executeStatement(
            "UPDATE playback_destination_incarnations i SET expires_at = clock_timestamp() - CAST(:ago AS interval) FROM playback_destinations d WHERE d.id = i.destination_id AND d.endpoint_id = :tab",
            ['ago' => $ago, 'tab' => $tabs['closed']],
        );
        $this->manager->clear();

        // The tab stopped renewing its registration 30 seconds ago, as a hidden tab's throttled timers can.
        $lapse('30 seconds');
        self::assertSame(0, $expiry->expire());

        $lapse('61 seconds');
        self::assertSame(1, $expiry->expire());

        $this->manager->clear();
        self::assertSame(SessionState::Cancelled, $sessions->findByUuid($ids['closed'])?->getSessionState());
        self::assertSame(SessionState::Active, $sessions->findByUuid($ids['open'])?->getSessionState());
        self::assertSame(SessionState::Active, $sessions->findByUuid($ids['signed-url'])?->getSessionState());
    }

    public function testExpiryCancelsTheExecutionAWorkerHoldsAndCleanupWaitsForTheWorkerToLetGo(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        $transaction = new class($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed { return $this->connection->transactional(static fn (): mixed => $operation()); }
        };
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $storage = $this->createMock(TranscodeStoragePortInterface::class);
        $jobService = new TranscodeJobService($jobs, $storage, new EventDispatcher(), $runtime, $transaction, new NullLogger());
        $handler = new CleanupOrphanedJobsHandler($jobService, self::expiry($sessions, $runtime, $jobService, $transaction, new NullLogger()), new NullLogger());
        $job = TranscodeJob::create($video, QualityTier::p1080(), '/fixture/held', $owner, requestId: 'held-client');
        $job->attachSession();
        $job->markInProgress();
        $jobs->save($job);
        $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
        $session->markPreparing();
        $session->markActive();
        $sessions->save($session);
        $connection->transactional(static fn () => $runtime->admit($job->getId(), $session->getId(), 'held-client', new DesiredTranscodeState(AudioProfile::streamingStereo())));
        // A worker holds the execution with a live lease, as it does at the lead throttle.
        $claim = $runtime->claim($job->getId(), new MediaWorkerIdentity('baander.app:workers', str_repeat('a', 32), 'media', 1));
        self::assertNotNull($claim);
        $connection->executeStatement("UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '2 days' WHERE id = ?", [$session->getId()->toString()]);
        $this->manager->clear();
        $storage->expects(self::once())->method('deleteIfUnretained')->with('/fixture/held')->willReturn(true);

        self::assertSame(['expired' => 1, 'cleaned' => 0], $handler(new CleanupOrphanedJobsCommand())->toArray());

        $this->manager->clear();
        $cancelled = $runtime->find($job->getId());
        self::assertNotNull($cancelled);
        self::assertSame('cancelled', $cancelled->desired->status);
        self::assertSame('cancelled', $cancelled->outcome);
        self::assertTrue($cancelled->ownershipLive);
        self::assertSame(SessionState::Cancelled, $sessions->findByUuid($session->getId())?->getSessionState());
        $released = $jobs->findByUuid($job->getId());
        self::assertNotNull($released);
        self::assertSame(0, $released->getReferenceCount());
        self::assertSame('in_progress', $released->getStatus()->value);
        // Until cleanup removes the job, its client is told that the session expired, not that it still holds it.
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $playback = new AuthorizedPlayback(
            $security,
            $connection,
            $this->createStub(MessageBusInterface::class),
            new NativeClock(),
            $this->createStub(AllowedQualityTiersPortInterface::class),
            $this->freeSessionShare(),
            $this->createStub(EncodePresentationPort::class),
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->createStub(VideoQualityChoicesPortInterface::class),
            new TranscodeStartupWait($runtime, $this->createStub(SleeperInterface::class), $this->freeSessionShare()),
        );
        self::assertSame([], $playback->findSessions($video, 'held-client', [$job->getPublicId()]));
        self::assertSame(PlaybackEndReason::Expired, $playback->endReason($video, 'held-client', [$job->getPublicId()]));

        // The worker reads the cancellation and gives up the execution; the next run reclaims the job.
        $latest = $runtime->refresh($claim);
        self::assertNotNull($latest);
        self::assertTrue($runtime->release($latest));
        $this->manager->clear();
        self::assertSame(['expired' => 0, 'cleaned' => 1], $handler(new CleanupOrphanedJobsCommand())->toArray());
        $this->manager->clear();
        self::assertNull($jobs->findByUuid($job->getId()));
        self::assertSame(PlaybackEndReason::Expired, $playback->endReason($video, 'held-client', [$job->getPublicId()]));
    }

    #[DataProvider('endedPresentations')]
    public function testRestartAfterPlaybackEndsHoldsANewSessionWhetherOrNotTheWorkerHasLetGo(
        bool $explicitCancellation,
        ?string $qualityTier,
    ): void {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        if ($qualityTier !== null) {
            $connection->executeStatement(
                'UPDATE videos SET width = 1280, height = 720 WHERE id = ?',
                [$video->toString()],
            );
        }
        $transaction = new class ($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed
            {
                return $this->connection->transactional(static fn(): mixed => $operation());
            }
        };
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $storage = $this->createStub(TranscodeStoragePortInterface::class);
        $storage->method('forGeneration')->willReturnSelf();
        $storage->method('resolveJobDirectory')->willReturn('/fixture/restart/generation-1');
        $jobService = new TranscodeJobService(
            $jobs,
            $storage,
            new EventDispatcher(),
            $runtime,
            $transaction,
            new NullLogger(),
        );
        $sessionService = self::sessionService($sessions, $runtime, $jobService, $transaction);
        $expiry = self::expiry($sessions, $runtime, $jobService, $transaction, new NullLogger());
        $request = Uuid::generate()->toString();
        $worker = new MediaWorkerIdentity(
            'baander.app:workers',
            str_repeat('b', 32),
            'media',
            1,
        );
        /** @var list<TranscodeExecutionClaim> $claims Every execution the worker accepted, in order */
        $claims = [];
        // The worker: while a start waits for its execution to be accepted, it claims and accepts it.
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(function () use (
            $connection,
            $runtime,
            $worker,
            &$claims,
        ): void {
            $job = $connection->fetchOne(
                'SELECT j.id FROM transcode_jobs j'
                . ' JOIN transcode_runtime_state r ON r.job_id = j.id'
                . " WHERE r.outcome = 'pending' ORDER BY j.id LIMIT 1",
            );
            $claim = is_string($job) ? $runtime->claim(Uuid::fromString($job), $worker) : null;
            if ($claim !== null) {
                self::assertTrue($runtime->observe($claim, 'accepted'));
                $claims[] = $claim;
            }
        });
        $presentations = $this->createStub(EncodePresentationPort::class);
        $presentations->method('select')->willReturn(new PresentationSelection(
            'encode',
            'source',
            0,
            1,
            'mp4',
            'configuration',
        ));
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnCallback(static fn (string $key): int|string => $key === TranscodeSettingDefinitions::SESSIONS_PER_USER ? 6 : 'fdk_aac');
        $share = new TranscodeSessionShare(
            new TranscodeSessionShareStore($connection, new DeploymentProfile()),
            $runtime,
            $transaction,
            $settings,
            new DeploymentProfile(),
            new NativeClock(),
        );
        $startup = new TranscodeStartupWait($runtime, $sleeper, $share);
        $handler = new CreateTranscodeSessionHandler(
            new MediaExecutionPolicy(new DeploymentProfile()),
            $jobService,
            $sessionService,
            $storage,
            $runtime,
            $transaction,
            $startup,
            $presentations,
            $settings,
            $share,
        );
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser(
            $owner->toString(),
            'viewer@baander.app',
            '',
        ));
        $security->method('isGranted')->willReturn(true);
        $handlers = new HandlersLocator([
            CreateTranscodeSessionCommand::class => [$handler],
        ]);
        $bus = new MessageBus([
            new HandleMessageMiddleware($handlers),
        ]);
        $qualityPolicy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $qualityPolicy->method('qualifiedTierNames')->willReturn(['480p', '720p']);
        $control = new TranscodePlaybackControl(
            $sessionService,
            $runtime,
            $transaction,
            $jobService,
        );
        $playback = new AuthorizedPlayback(
            $security,
            $connection,
            $bus,
            new NativeClock(),
            $qualityPolicy,
            $share,
            $presentations,
            new MediaExecutionPolicy(new DeploymentProfile()),
            new VideoQualityChoices($qualityPolicy, self::unreportedWorker()),
            $startup,
        );
        $endPresentation = function (PublicId $session) use (
            $connection,
            $expiry,
            $explicitCancellation,
            $control,
            $sessionService,
        ): void {
            if ($explicitCancellation) {
                $owned = $sessionService->findByPublicId($session);
                self::assertNotNull($owned);
                $control->apply($owned->getId(), Uuid::generate()->toString(), status: 'cancelled');
                $this->manager->clear();
                return;
            }
            $connection->executeStatement(
                "UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '2 days'"
                . ' WHERE public_id = ?',
                [$session->toString()],
            );
            $this->manager->clear();
            self::assertSame(1, $expiry->expire());
            $this->manager->clear();
        };

        $first = $playback->start($video, $request, qualityTier: $qualityTier);
        self::assertCount(1, $first, 'Only the baseline presentation is admitted.');
        $jobPublicId = PublicId::fromString((string) array_key_first($first));
        $jobId = $connection->fetchOne(
            'SELECT id FROM transcode_jobs WHERE public_id = ?',
            [$jobPublicId->toString()],
        ) |> (static fn(mixed $id): Uuid => Uuid::fromString((string) $id));
        self::assertCount(1, $claims);

        // Ending playback cancels the execution at once; the worker has not read that yet and still holds its lease.
        $endPresentation($first[$jobPublicId->toString()]);
        $cancelled = $runtime->find($jobId);
        self::assertNotNull($cancelled);
        self::assertSame('cancelled', $cancelled->outcome);
        self::assertTrue($cancelled->ownershipLive);
        self::assertSame([], $playback->findSessions($video, $request, [$jobPublicId]));

        // The same client starts again before the worker has let go and before job cleanup.
        $second = $playback->start($video, $request, qualityTier: $qualityTier);
        self::assertSame([$jobPublicId->toString()], array_keys($second), 'The start holds a session on the same job.');
        self::assertFalse($second[$jobPublicId->toString()]->equals($first[$jobPublicId->toString()]));
        self::assertEquals($second, $playback->findSessions($video, $request, [$jobPublicId]));
        $readmitted = $runtime->find($jobId);
        self::assertNotNull($readmitted);
        self::assertSame('accepted', $readmitted->outcome);
        self::assertTrue($readmitted->ownershipLive);
        self::assertGreaterThan($cancelled->generation, $readmitted->generation);
        self::assertCount(2, $claims);
        self::assertNull($runtime->refresh($claims[0]), 'The worker of the ended execution finds it replaced and stops.');

        // The new session ends as well; this time the worker reads the cancellation and lets go first.
        $endPresentation($second[$jobPublicId->toString()]);
        $latest = $runtime->refresh($claims[1]);
        self::assertNotNull($latest);
        self::assertTrue($runtime->release($latest));
        self::assertFalse($runtime->find($jobId)?->ownershipLive);
        $third = $playback->start($video, $request, qualityTier: $qualityTier);
        self::assertSame([$jobPublicId->toString()], array_keys($third));
        self::assertFalse($third[$jobPublicId->toString()]->equals($second[$jobPublicId->toString()]));
        self::assertEquals($third, $playback->findSessions($video, $request, [$jobPublicId]));
        self::assertSame('accepted', $runtime->find($jobId)?->outcome);
        self::assertCount(3, $claims);

        // A session ended without its execution being cancelled is not handed back either: the
        // start takes the running execution over for a new session.
        $connection->executeStatement(
            "UPDATE transcode_sessions SET state = 'cancelled' WHERE public_id = ?",
            [$third[$jobPublicId->toString()]->toString()],
        );
        $this->manager->clear();
        self::assertSame('accepted', $runtime->find($jobId)?->outcome);
        self::assertSame([], $playback->findSessions($video, $request, [$jobPublicId]));
        $fourth = $playback->start($video, $request, qualityTier: $qualityTier);
        self::assertSame([$jobPublicId->toString()], array_keys($fourth));
        self::assertFalse($fourth[$jobPublicId->toString()]->equals($third[$jobPublicId->toString()]));
        self::assertEquals($fourth, $playback->findSessions($video, $request, [$jobPublicId]));
        self::assertNull($runtime->refresh($claims[2]));
        self::assertCount(4, $claims);
        self::assertSame(
            1,
            (int) $connection->fetchOne('SELECT count(*) FROM transcode_jobs WHERE request_id = ?', [$request]),
            'Every start reused the one job.',
        );
        if ($explicitCancellation) {
            $otherRequest = Uuid::generate()->toString();
            $other = $playback->start($video, $otherRequest, qualityTier: '720p');
            $endPresentation($fourth[$jobPublicId->toString()]);
            self::assertSame([], $playback->findSessions($video, $request, [$jobPublicId]));
            $otherJobs = array_map(PublicId::fromString(...), array_keys($other));
            self::assertEquals($other, $playback->findSessions($video, $otherRequest, $otherJobs));

            $replacement = $playback->start($video, $request, qualityTier: '480p');
            self::assertCount(1, $replacement);
            $replacementJob = PublicId::fromString((string) array_key_first($replacement));
            self::assertFalse($replacementJob->equals($jobPublicId));
            self::assertSame('480p', $connection->fetchOne(
                'SELECT quality_tier_name FROM transcode_jobs WHERE public_id = ?',
                [$replacementJob->toString()],
            ));
            $otherJobsAfterReplacement = array_map(PublicId::fromString(...), array_keys($other));
            self::assertEquals($other, $playback->findSessions($video, $otherRequest, $otherJobsAfterReplacement));

            $endPresentation($replacement[$replacementJob->toString()]);
            $restored = $playback->start($video, $request, qualityTier: '720p');
            self::assertSame([$jobPublicId->toString()], array_keys($restored));
            self::assertFalse($restored[$jobPublicId->toString()]->equals($fourth[$jobPublicId->toString()]));
            self::assertSame([], $playback->findSessions($video, $request, [$replacementJob]));
            self::assertEquals($restored, $playback->findSessions($video, $request, [$jobPublicId]));
            $otherJobsAfterRestore = array_map(PublicId::fromString(...), array_keys($other));
            self::assertEquals($other, $playback->findSessions($video, $otherRequest, $otherJobsAfterRestore));
        }
    }

    /** @return iterable<string, array{bool, ?string}> */
    public static function endedPresentations(): iterable
    {
        yield 'expired automatic playback' => [false, null];
        yield 'cancelled manual playback' => [true, '720p'];
    }

    public function testOneCleanupRunExpiresStaleSessionsAndRemovesEveryJobTheirWorkersLetGo(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        // The transaction port the application runs: it flushes the entity manager inside each transaction.
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->manager);
        $transaction = new DoctrineTransaction($registry, new Swoole());
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $storage = $this->createStub(TranscodeStoragePortInterface::class);
        $storage->method('deleteIfUnretained')->willReturn(true);
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = $level . ': ' . $message;
            }
        };
        $jobService = new TranscodeJobService($jobs, $storage, new EventDispatcher(), $runtime, $transaction, $logger);
        $handler = new CleanupOrphanedJobsHandler($jobService, self::expiry($sessions, $runtime, $jobService, $transaction, $logger), $logger);
        $command = new TranscodeJobCleanupCommand(new AdminCommandSupport(
            new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
                CleanupOrphanedJobsCommand::class => [$handler],
            ]))]),
        ));
        $worker = new MediaWorkerIdentity('baander.app:workers', str_repeat('c', 32), 'media', 1);
        // One user left one video open in three players two days ago. Each player holds the tiers of
        // its own play; some were paused. Two executions still have a worker renewing its lease, as
        // at the lead throttle; the workers of the others have let go.
        $plays = [
            'first-player' => ['360p' => ['active', 'held'], '720p' => ['active', 'released'], '1080p' => ['paused', 'released']],
            'second-player' => ['360p' => ['paused', 'held'], '720p' => ['active', 'never claimed'], '1080p' => ['active', 'released']],
            'third-player' => ['360p' => ['paused', 'released'], '720p' => ['active', 'never claimed']],
        ];
        $held = [];
        $let = [];
        foreach ($plays as $player => $tiers) {
            foreach ($tiers as $tier => [$state, $lease]) {
                $job = TranscodeJob::create($video, QualityTier::fromString($tier), '/fixture/' . $player . '/' . $tier, $owner, requestId: $player);
                $job->attachSession();
                $job->markInProgress();
                $jobs->save($job);
                $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
                $session->markPreparing();
                $session->markActive();
                if ($state === 'paused') {
                    $session->markPaused();
                }
                $sessions->save($session);
                $connection->transactional(static fn () => $runtime->admit($job->getId(), $session->getId(), $player, new DesiredTranscodeState(AudioProfile::streamingStereo(), $state === 'paused' ? 'paused' : 'running', 118.86)));
                if ($lease !== 'never claimed') {
                    $claim = $runtime->claim($job->getId(), $worker);
                    self::assertNotNull($claim);
                    self::assertTrue($runtime->observe($claim, 'ready', '/fixture/' . $player . '/' . $tier . '/generation-' . $claim->runtime->generation));
                    if ($lease === 'released') {
                        self::assertTrue($runtime->release($runtime->refresh($claim) ?? $claim));
                    }
                }
                if ($lease === 'held') {
                    $held[] = $job->getId();
                } else {
                    $let[] = $job->getId();
                }
            }
        }
        $connection->executeStatement("UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '2 days' WHERE user_id = ?", [$owner->toString()]);
        // The command runs in a process of its own: nothing is managed when it starts.
        $this->manager->clear();

        $tester = new CommandTester($command);
        $exit = $tester->execute(['--json' => true], ['capture_stderr_separately' => true]);

        self::assertSame('', $tester->getErrorOutput());
        self::assertSame([], $logger->records);
        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame(['expired' => 8, 'cleaned' => 6], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertTrue($this->manager->isOpen());
        $this->manager->clear();
        foreach ($let as $jobId) {
            self::assertNull($jobs->findByUuid($jobId));
            self::assertNull($runtime->find($jobId));
        }
        self::assertSame(0, (int) $connection->fetchOne("SELECT count(*) FROM transcode_sessions WHERE user_id = ? AND state NOT IN ('cancelled')", [$owner->toString()]));
        // A worker that still holds its lease may be writing: its job waits for it to let go.
        foreach ($held as $jobId) {
            $kept = $runtime->find($jobId);
            self::assertNotNull($kept);
            self::assertSame('cancelled', $kept->outcome);
            self::assertTrue($kept->ownershipLive);
            self::assertSame(0, $jobs->findByUuid($jobId)?->getReferenceCount());
        }
        self::assertSame(2, (int) $connection->fetchOne('SELECT count(*) FROM transcode_sessions WHERE user_id = ?', [$owner->toString()]));

        // The next run, in the same process as a scheduler runs it, finds nothing to expire and still nothing to remove.
        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        self::assertSame(['expired' => 0, 'cleaned' => 0], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testAJobWhoseRowCannotBeRemovedFailsTheRunWithoutKeepingTheOtherJobs(): void
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        // The registry and the pooled manager the application runs: a flush the database refuses
        // closes the manager, and the transaction port has to hand the next job a working one.
        $registry = $this->kernel->getContainer()->get('test.service_container')->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $transaction = new DoctrineTransaction($registry, new Swoole());
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $storage = $this->createStub(TranscodeStoragePortInterface::class);
        $storage->method('deleteIfUnretained')->willReturn(true);
        $logger = new class extends AbstractLogger {
            /** @var list<array{message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['message' => $level . ': ' . $message, 'context' => $context];
            }
        };
        $jobService = new TranscodeJobService($jobs, $storage, new EventDispatcher(), $runtime, $transaction, $logger);
        $handler = new CleanupOrphanedJobsHandler($jobService, self::expiry($sessions, $runtime, $jobService, $transaction, $logger), $logger);
        $command = new TranscodeJobCleanupCommand(new AdminCommandSupport(
            new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
                CleanupOrphanedJobsCommand::class => [$handler],
            ]))]),
        ));
        // Three tiers of one abandoned play; no worker ever claimed them.
        $ids = [];
        foreach (['360p', '720p', '1080p'] as $tier) {
            $job = TranscodeJob::create($video, QualityTier::fromString($tier), '/fixture/abandoned/' . $tier, $owner, requestId: 'abandoned-player');
            $job->attachSession();
            $job->markInProgress();
            $jobs->save($job);
            $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
            $session->markPreparing();
            $session->markActive();
            $sessions->save($session);
            $connection->transactional(static fn () => $runtime->admit($job->getId(), $session->getId(), 'abandoned-player', new DesiredTranscodeState(AudioProfile::streamingStereo(), 'running', 12.0)));
            $ids[] = $job->getId();
        }
        [$first, $refused, $last] = $ids;
        $connection->executeStatement("UPDATE transcode_sessions SET updated_at = clock_timestamp() - interval '2 days' WHERE user_id = ?", [$owner->toString()]);
        // The database refuses to delete the middle job's row, as a lock timeout or a failing constraint would.
        $connection->executeStatement("CREATE FUNCTION refuse_transcode_job_removal() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''The job row is not removable.''; END'");
        $connection->executeStatement(sprintf("CREATE TRIGGER refuse_transcode_job_removal BEFORE DELETE ON transcode_jobs FOR EACH ROW WHEN (OLD.id = '%s') EXECUTE FUNCTION refuse_transcode_job_removal()", $refused->toString()));
        $this->manager->clear();

        $tester = new CommandTester($command);
        $exit = $tester->execute(['--json' => true], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame('', $tester->getDisplay(), 'A run that left a job behind prints no result.');
        self::assertStringContainsString('removed 2 orphaned jobs and could not remove 1', (string) preg_replace('/\s+/', ' ', $tester->getErrorOutput()));
        // One record names the job, one closes the run with its counts.
        self::assertSame(
            ['error: An orphaned transcode job could not be removed.', 'error: The transcode job cleanup failed after stale sessions were expired.'],
            array_column($logger->records, 'message'),
        );
        self::assertSame($refused->toString(), $logger->records[0]['context']['job']);
        self::assertSame('record removal', $logger->records[0]['context']['step']);
        self::assertStringContainsString('The job row is not removable.', $logger->records[0]['context']['exception']->getMessage());
        self::assertSame(['expired' => 3, 'cleaned' => 2, 'failed' => 1], array_diff_key($logger->records[1]['context'], ['exception' => true]));
        // The refused flush closed the manager it ran on; the jobs after it still went.
        self::assertTrue($this->manager->isOpen());
        self::assertNull($jobs->findByUuid($first));
        self::assertNull($jobs->findByUuid($last));
        // The refused job is whole: it keeps its session row and its runtime state.
        self::assertSame(0, $jobs->findByUuid($refused)?->getReferenceCount());
        self::assertSame(['cancelled'], $connection->fetchFirstColumn('SELECT state FROM transcode_sessions WHERE job_id = ?', [$refused->toString()]));
        self::assertNotNull($runtime->find($refused));

        // Once the database lets the row go, the next run in the same process removes it.
        $connection->executeStatement('DROP TRIGGER refuse_transcode_job_removal ON transcode_jobs');
        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        self::assertSame(['expired' => 0, 'cleaned' => 1], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertNull($jobs->findByUuid($refused));
    }

    public function testCancellingASessionCancelsTheExecutionAWorkerHoldsAndReleasesItsJobOnce(): void
    {
        // The job counts a second session, so a second release would show.
        ['service' => $service, 'runtime' => $runtime, 'jobs' => $jobs, 'sessions' => $sessions, 'job' => $job, 'session' => $session] = $this->sessionAWorkerHolds(references: 2);

        $service->cancelSession($session);
        $service->cancelSession($session);

        $this->manager->clear();
        $cancelled = $runtime->find($job);
        self::assertNotNull($cancelled);
        self::assertSame('cancelled', $cancelled->desired->status);
        self::assertSame('cancelled', $cancelled->outcome);
        self::assertTrue($cancelled->ownershipLive, 'The worker still holds its lease until it reads the cancellation.');
        self::assertSame(SessionState::Cancelled, $sessions->findByUuid($session)?->getSessionState());
        $released = $jobs->findByUuid($job);
        self::assertNotNull($released);
        self::assertSame(1, $released->getReferenceCount());
        self::assertSame('in_progress', $released->getStatus()->value, 'The job is released, not cancelled.');
    }

    public function testPausingAndResumingASessionReachTheExecutionAWorkerHolds(): void
    {
        ['service' => $service, 'runtime' => $runtime, 'sessions' => $sessions, 'job' => $job, 'session' => $session] = $this->sessionAWorkerHolds();

        $service->pauseSession($session);

        $this->manager->clear();
        self::assertSame('paused', $runtime->find($job)?->desired->status);
        self::assertSame(SessionState::Paused, $sessions->findByUuid($session)?->getSessionState());

        $service->resumeSession($session);

        $this->manager->clear();
        self::assertSame('running', $runtime->find($job)?->desired->status);
        self::assertSame('accepted', $runtime->find($job)?->outcome);
        self::assertSame(SessionState::Active, $sessions->findByUuid($session)?->getSessionState());
    }

    /**
     * A playing session whose execution a worker accepted and holds with a live lease.
     *
     * @return array{service: TranscodeSessionService, runtime: TranscodeRuntimeState, jobs: TranscodeJobRepository, sessions: TranscodeSessionRepository, job: Uuid, session: Uuid}
     */
    private function sessionAWorkerHolds(int $references = 1): array
    {
        $owner = $this->createUser();
        $video = $this->createVideo();
        $jobs = new TranscodeJobRepository($this->manager);
        $sessions = new TranscodeSessionRepository($this->manager);
        $connection = $this->manager->getConnection();
        $transaction = new class($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}
            public function run(callable $operation): mixed { return $this->connection->transactional(static fn (): mixed => $operation()); }
        };
        $runtime = new TranscodeRuntimeState($connection, $transaction);
        $job = TranscodeJob::create($video, QualityTier::p720(), '/fixture/controlled', $owner, requestId: 'controlled-client');
        foreach (range(1, $references) as $ignored) {
            $job->attachSession();
        }
        $job->markInProgress();
        $jobs->save($job);
        $session = TranscodeSession::create($owner, $job->getId(), $video, AudioProfile::streamingStereo());
        $session->markPreparing();
        $session->markActive();
        $sessions->save($session);
        $connection->transactional(static fn () => $runtime->admit($job->getId(), $session->getId(), 'controlled-client', new DesiredTranscodeState(AudioProfile::streamingStereo())));
        $claim = $runtime->claim($job->getId(), new MediaWorkerIdentity('baander.app:workers', str_repeat('d', 32), 'media', 1));
        self::assertNotNull($claim);
        self::assertTrue($runtime->observe($claim, 'accepted'));
        $this->manager->clear();

        $jobService = new TranscodeJobService($jobs, $this->createStub(TranscodeStoragePortInterface::class), new EventDispatcher(), $runtime, $transaction, new NullLogger());

        return [
            'service' => self::sessionService($sessions, $runtime, $jobService, $transaction),
            'runtime' => $runtime,
            'jobs' => $jobs,
            'sessions' => $sessions,
            'job' => $job->getId(),
            'session' => $session->getId(),
        ];
    }

    private static function sessionService(TranscodeSessionRepository $sessions, TranscodeRuntimeState $runtime, TranscodeJobService $jobs, TransactionPortInterface $transaction): TranscodeSessionService
    {
        return new TranscodeSessionService($sessions, new TranscodeSessionControl($sessions, $runtime, $jobs, $transaction));
    }

    private static function expiry(TranscodeSessionRepository $sessions, TranscodeRuntimeState $runtime, TranscodeJobService $jobs, TransactionPortInterface $transaction, LoggerInterface $logger): StaleTranscodeSessionExpiry
    {
        $control = new TranscodeSessionControl($sessions, $runtime, $jobs, $transaction);

        // These sessions' request identities name no playback destination.
        $noDestinations = new class implements PlaybackClientPresenceInterface {
            public function gone(array $clients, int $absentSeconds): array
            {
                return [];
            }

            public function unregistered(array $clients): array
            {
                return [];
            }
        };

        return new StaleTranscodeSessionExpiry(new TranscodeSessionService($sessions, $control), $control, new NativeClock(), $logger, $jobs, $noDestinations);
    }

    /** @return array<string, mixed> */
    private function playbackRows(Uuid $jobId): array
    {
        $rows = $this->manager->getConnection()->fetchAssociative(
            'SELECT row_to_json(j)::text AS job, row_to_json(s)::text AS session, row_to_json(r)::text AS runtime'
            . ' FROM transcode_jobs j JOIN transcode_sessions s ON s.job_id = j.id'
            . ' JOIN transcode_runtime_state r ON r.job_id = j.id AND r.session_id = s.id WHERE j.id = ?',
            [$jobId->toString()],
        );
        self::assertNotFalse($rows);
        return $rows;
    }

    public function testLookupsByUserAndByJobStayOwnerScoped(): void
    {
        $first = $this->createUser();
        $second = $this->createUser();
        $shared = $this->createJob();
        $own = $this->createJob();
        $repository = new TranscodeSessionRepository($this->manager);

        $firstShared = $this->session($first, $shared);
        $secondShared = $this->session($second, $shared);
        $firstOwn = $this->session($first, $own);
        $firstOwn->markPreparing();
        $firstDone = $this->session($first, $own);
        $firstDone->markCancelled();
        foreach ([$firstShared, $secondShared, $firstOwn, $firstDone] as $session) {
            $repository->save($session);
        }
        $this->manager->clear();

        $ids = static function (array $sessions): array {
            $values = array_map(static fn (TranscodeSession $session): string => $session->getId()->toString(), $sessions);
            sort($values);

            return $values;
        };
        $expected = static function (TranscodeSession ...$sessions) use ($ids): array {
            return $ids($sessions);
        };

        self::assertSame($expected($firstShared, $firstOwn, $firstDone), $ids($repository->findByUser($first)));
        self::assertSame($expected($secondShared), $ids($repository->findByUser($second)));
        self::assertSame($expected($firstShared, $firstOwn), $ids($repository->findActiveSessions($first)));
        self::assertSame($expected($firstShared, $secondShared), $ids($repository->findByJob($shared)));
        $created = $ids([$firstShared, $secondShared, $firstOwn, $firstDone]);
        $expectedActive = $expected($firstShared, $secondShared, $firstOwn);
        $activeIds = $ids($repository->findAllActiveSessions());
        self::assertSame(
            $expectedActive,
            array_intersect($activeIds, $created) |> array_values(...),
        );

        foreach ($repository->findByJob($own) as $session) {
            self::assertTrue($session->getUserId()->equals($first));
            self::assertTrue($session->getJobId()->equals($own));
        }
        $loaded = $repository->findByUuid($secondShared->getId());
        self::assertNotNull($loaded);
        self::assertTrue($loaded->getUserId()->equals($second));
        self::assertTrue($loaded->getJobId()->equals($shared));
    }

    public function testUserDeletionCascadesOnlyThatUsersSessions(): void
    {
        $first = $this->createUser();
        $second = $this->createUser();
        $job = $this->createJob();
        $repository = new TranscodeSessionRepository($this->manager);
        foreach ([$first, $second] as $owner) {
            $repository->save($this->session($owner, $job));
        }
        $this->manager->clear();

        $this->deleteUser($first);

        self::assertSame(0, $this->countOwnedRows('transcode_sessions', 'user_id', $first));
        self::assertSame(1, $this->countOwnedRows('transcode_sessions', 'user_id', $second));
    }

    public function testForeignKeyRejectsAnUnknownOwner(): void
    {
        $job = $this->createJob();

        $this->expectException(ForeignKeyConstraintViolationException::class);

        new TranscodeSessionRepository($this->manager)->save($this->session(Uuid::generate(), $job));
    }

    public function testJobIsRequiredByMappingAndCatalog(): void
    {
        $mapped = new SchemaTool($this->manager)->getSchemaFromMetadata($this->manager->getMetadataFactory()->getAllMetadata());
        self::assertTrue($mapped->getTable('transcode_sessions')->getColumn('job_id')->getNotnull());
        self::assertTrue($this->manager->getConnection()->createSchemaManager()->introspectTable('transcode_sessions')->getColumn('job_id')->getNotnull());

        $this->expectException(NotNullConstraintViolationException::class);

        $this->insertSessionRow($this->createUser(), null);
    }

    public function testNewAndUnchangedSessionsPersistTheAggregatesTimestamps(): void
    {
        $createdAt = new \DateTimeImmutable('2023-11-05 01:02:03+00:00');
        $updatedAt = new \DateTimeImmutable('2024-02-29 13:14:15+00:00');
        $session = TranscodeSession::reconstitute(new TranscodeSessionState(
            id: Uuid::generate(),
            publicId: new PublicId(),
            userId: $this->createUser(),
            jobId: $this->createJob(),
            videoId: $this->video(),
            state: SessionState::Active,
            priority: SessionPriority::Normal,
            audioProfile: AudioProfile::streamingStereo(),
            currentSegmentIndex: 3,
            wallClockOffset: 1.5,
            metrics: [],
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        ));
        $repository = new TranscodeSessionRepository($this->manager);

        $repository->save($session);
        $this->manager->clear();
        $loaded = $repository->findByUuid($session->getId());
        self::assertNotNull($loaded);
        self::assertSame($createdAt->getTimestamp(), $loaded->getCreatedAt()->getTimestamp());
        self::assertSame($updatedAt->getTimestamp(), $loaded->getUpdatedAt()->getTimestamp());

        // Saving the unchanged aggregate through the managed entity keeps its timestamps.
        $repository->save($loaded);
        $this->manager->clear();
        $reloaded = $repository->findByUuid($session->getId());
        self::assertNotNull($reloaded);
        self::assertSame($createdAt->getTimestamp(), $reloaded->getCreatedAt()->getTimestamp());
        self::assertSame($updatedAt->getTimestamp(), $reloaded->getUpdatedAt()->getTimestamp());
    }

    private function insertSessionRow(Uuid $owner, ?Uuid $job): Uuid
    {
        $id = Uuid::generate();
        $this->manager->getConnection()->insert('transcode_sessions', [
            'id' => $id->toString(),
            'public_id' => new PublicId()->toString(),
            'user_id' => $owner->toString(),
            'job_id' => $job?->toString(),
            'video_id' => $this->video()->toString(),
            'created_at' => '2026-10-06 12:00:00+00',
            'updated_at' => '2026-10-06 12:00:00+00',
        ]);

        return $id;
    }

    private function createJob(): Uuid
    {
        $job = new TranscodeJobEntity(new PublicId(), $this->createVideo(), '1080p', ownerUserId: null);
        $this->manager->persist($job);
        $this->manager->flush();

        return $job->getId();
    }

    private function session(Uuid $owner, Uuid $job): TranscodeSession
    {
        return TranscodeSession::create($owner, $job, $this->video(), AudioProfile::streamingStereo());
    }

    /** An existing video for sessions; each job has its own, as a video has one job per quality tier. */
    private function video(): Uuid
    {
        return $this->video ??= $this->createVideo();
    }

    private static function unreportedWorker(): WorkerEncoderCapabilitiesSnapshotStore
    {
        return new WorkerEncoderCapabilitiesSnapshotStore(sys_get_temp_dir() . '/baander-absent-capabilities-' . bin2hex(random_bytes(6)) . '.json');
    }
}
