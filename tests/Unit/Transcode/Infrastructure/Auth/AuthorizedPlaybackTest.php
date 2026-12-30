<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Auth;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Unit\Transcode\AcceptingTranscodeStartup;
use App\Tests\Unit\Transcode\FreeTranscodeSessionShare;
use App\Shared\Application\Exception\HandlerFailure;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Application\DTO\HeldTranscodeSession;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\DTO\PlaybackEndReason;
use App\Transcode\Application\Exception\RequestedQualityUnavailableException;
use App\Transcode\Application\Exception\TranscodeSessionLimitException;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeSessionSharePort;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\Auth\AuthorizedPlayback;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\VideoQualityChoices;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use App\Shared\Domain\ValueObject\LibraryReadScope;

final class AuthorizedPlaybackTest extends TestCase
{
    /** @var list<string> capability snapshots a test published */
    private array $snapshotPaths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->snapshotPaths, is_file(...)));
    }

    use AcceptingTranscodeStartup;
    use FreeTranscodeSessionShare;

    /** @param list<int> $expectedHeights */
    #[DataProvider('actors')]
    public function testPlaybackChecksLibraryMembership(
        string $actor,
        bool $exists,
        bool $allowed,
        ?int $sourceHeight = 1080,
        array $expectedHeights = [360, 720, 1080],
        ?string $qualityTier = null,
        ?int $sourceWidth = 3840,
        bool $refused = false,
        bool $qualified = true,
        int $videoSlots = 8,
        int $sessionsPerUser = 6,
    ): void {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE videos (id TEXT PRIMARY KEY, height INTEGER, width INTEGER, probe TEXT)');
        $connection->executeStatement('CREATE TABLE movies (id TEXT PRIMARY KEY, library_id TEXT)');
        $connection->executeStatement('CREATE TABLE movie_video (video_id TEXT, movie_id TEXT)');
        $connection->executeStatement('CREATE TABLE video_placements (id TEXT PRIMARY KEY, library_id TEXT, video_id TEXT, movie_id TEXT, extra_kind TEXT)');
        $connection->executeStatement('CREATE TABLE video_placement_episode (placement_id TEXT, episode_id TEXT)');
        $connection->executeStatement('CREATE TABLE user_library_access (user_id TEXT, library_id TEXT)');
        $connection->executeStatement('CREATE TABLE library_disc_backups (id TEXT PRIMARY KEY, library_id TEXT NOT NULL, observed_present BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TABLE video_disc_titles (video_id TEXT PRIMARY KEY, disc_backup_id TEXT NOT NULL, title_key TEXT NOT NULL)');
        $connection->executeStatement('CREATE TABLE transcode_jobs (id TEXT PRIMARY KEY, public_id TEXT, owner_user_id TEXT, video_id TEXT, height INTEGER, status TEXT, request_id TEXT)');
        $connection->executeStatement("CREATE TABLE transcode_sessions (id TEXT PRIMARY KEY, public_id TEXT, user_id TEXT, video_id TEXT, job_id TEXT, updated_at TEXT, state TEXT NOT NULL DEFAULT 'active')");
        $connection->executeStatement('CREATE TABLE transcode_runtime_state (job_id TEXT PRIMARY KEY, session_id TEXT, request_id TEXT)');
        $userId = new Uuid();
        $videoId = new Uuid();
        $requestId = new Uuid()->toString();
        if ($exists) {
            $connection->insert('videos', ['id' => $videoId->toString(), 'height' => $sourceHeight, 'width' => $sourceWidth]);
            $connection->insert('movies', ['id' => 'movie', 'library_id' => 'library']);
            $connection->insert('movie_video', ['video_id' => $videoId->toString(), 'movie_id' => 'movie']);
        }
        $connection->insert('user_library_access', ['user_id' => $userId->toString(), 'library_id' => $actor === 'member' ? 'library' : 'another-library']);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($actor === 'anonymous' ? null : new SecurityUser($userId->toString(), 'test@baander.app', ''));
        $security->method('isGranted')->willReturnCallback(static fn(string $role): bool => match ($actor) {
            'admin' => $role === 'ROLE_ADMIN',
            'administrator on a television' => $role === LibraryReadScope::UNRESTRICTED_ROLE,
            default => false,
        });
        $bus = $this->createMock(MessageBusInterface::class);
        $heights = [];
        $bus->expects($allowed && !$refused ? $this->exactly(count($expectedHeights)) : $this->never())->method('dispatch')
            ->willReturnCallback(static function (CreateTranscodeSessionCommand $command) use ($userId, $videoId, $requestId, $connection, $qualityTier, $sourceWidth, &$heights): Envelope {
                self::assertTrue($command->getUserId()->equals($userId));
                self::assertTrue($command->getVideoId()->equals($videoId));
                self::assertSame($requestId, $command->requestId);
                self::assertSame(2, $command->audioStreamIndex);
                self::assertSame(-125, $command->audioOffsetMs);
                self::assertSame(12.5, $command->startPosition);
                self::assertSame('paused', $command->startStatus);
                self::assertNotNull($command->presentation, 'Every tier is dispatched with the presentation selected before the first.');
                if ($qualityTier !== null) {
                    self::assertSame(RequestedQuality::fromString($qualityTier)->id, $command->getQualityTier()->name);
                }
                if ($qualityTier === 'source') {
                    self::assertSame($sourceWidth, $command->getQualityTier()->width, 'the source quality keeps the source frame');
                }
                $heights[] = $command->getQualityTier()->height;
                $jobId = new Uuid();
                $session = TranscodeSession::create($userId, $jobId, $videoId, AudioProfile::streamingStereo());
                $connection->insert('transcode_jobs', [
                    'id' => $jobId->toString(),
                    'public_id' => new PublicId()->toString(),
                    'owner_user_id' => $userId->toString(),
                    'video_id' => $videoId->toString(),
                    'height' => $command->getQualityTier()->height,
                    'status' => 'pending',
                    'request_id' => $requestId,
                ]);
                $connection->insert('transcode_sessions', [
                    'id' => $session->getId()->toString(),
                    'public_id' => $session->getPublicId()->toString(),
                    'user_id' => $userId->toString(),
                    'video_id' => $videoId->toString(),
                    'job_id' => $jobId->toString(),
                ]);
                $connection->insert('transcode_runtime_state', [
                    'job_id' => $jobId->toString(),
                    'session_id' => $session->getId()->toString(),
                    'request_id' => $requestId,
                ]);
                return new Envelope($command, [new HandledStamp($session, 'test-handler')]);
            });
        $playback = new AuthorizedPlayback(
            $security,
            $connection,
            $bus,
            new MockClock(),
            $this->qualityTiers($qualified),
            $this->freeSessionShare(sessionsPerUser: $sessionsPerUser),
            $this->presentations(),
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->qualityChoices($qualified),
            $this->acceptingStartup($connection),
            new DeploymentProfile(videoEncoderSlots: $videoSlots),
        );
        if (!$allowed) {
            $this->expectException(AccessDeniedException::class);
        } elseif ($refused) {
            $this->expectException(RequestedQualityUnavailableException::class);
        }
        try {
            self::assertCount(count($expectedHeights), $playback->start($videoId, $requestId, 2, -125, $qualityTier, position: 12.5, status: 'paused'));
            self::assertSame($expectedHeights, $heights);
        } catch (RequestedQualityUnavailableException $refusal) {
            // The refusal names the canonical quality, as session creation's does.
            self::assertSame(['reason' => 'requested_quality_unavailable', 'qualityTier' => RequestedQuality::fromString((string) $qualityTier)->id], $refusal->details);
            throw $refusal;
        } finally {
            $connection->close();
        }
    }

    /** @return iterable<array{0: string, 1: bool, 2: bool, 3?: ?int, 4?: list<int>, 5?: ?string, 6?: ?int, 7?: bool, 8?: bool, 9?: int, 10?: int}> */
    public static function actors(): iterable
    {
        yield ['member', true, true];
        yield ['unrelated', true, false];
        yield ['admin', true, true];
        yield ['administrator on a television', true, true];
        yield ['anonymous', true, false];
        yield ['admin', false, false];
        yield ['member', false, false];
        yield 'one video slot admits only the automatic baseline' => [
            'member', true, true, 1080, [360], null, 3840, false, true, 1,
        ];
        yield 'two video slots admit two automatic tiers' => [
            'member', true, true, 1080, [360, 720], null, 3840, false, true, 2,
        ];
        yield 'one video slot preserves the exact manual tier' => [
            'member', true, true, 1080, [1080], '1080p', 1920, false, true, 1,
        ];
        yield 'a share of two sessions admits two automatic tiers' => [
            'member', true, true, 1080, [360, 720], null, 3840, false, true, 3, 2,
        ];
        yield 'a share of one session admits only the automatic baseline' => [
            'admin', true, true, 2160, [360], null, 3840, false, true, 3, 1,
        ];
        yield 'source below minimum tier' => ['member', true, true, 180, [360]];
        yield 'source at minimum tier' => ['member', true, true, 360, [360]];
        yield 'source just below 480 lines' => ['member', true, true, 479, [360]];
        yield 'source at 480 lines adds its own tier' => ['member', true, true, 480, [360, 480]];
        yield 'source just below 720 lines keeps 480p' => ['member', true, true, 719, [360, 480]];
        yield 'one video slot keeps the baseline below 720 lines' => [
            'member', true, true, 480, [360], null, 720, false, true, 1,
        ];
        yield 'source at middle tier' => ['member', true, true, 720, [360, 720]];
        yield 'large source keeps existing tier set' => ['member', true, true, 2160, [360, 720, 1080]];
        yield 'unknown source height uses minimum tier' => ['member', true, true, null, [360]];
        foreach (['360p' => 360, '480p' => 480, '720p' => 720, '1080p' => 1080, '1440p' => 1440, '4K' => 2160, '2160p' => 2160, '4k' => 2160] as $tier => $height) {
            yield 'manual ' . $tier => ['member', true, true, 2160, [$height], $tier];
        }
        yield 'manual tier fits exact source dimensions' => ['member', true, true, 720, [720], '720p', 1280];
        yield 'manual source height unknown' => ['member', true, true, null, [], '360p', 1920, true];
        yield 'manual source width unknown' => ['member', true, true, 1080, [], '360p', null, true];
        yield 'manual source below requested height' => ['member', true, true, 719, [], '720p', 1920, true];
        yield 'manual landscape source narrower than the tier' => ['member', true, true, 1080, [720], '720p', 1279];
        yield 'manual NTSC DVD frame at its own height' => ['member', true, true, 480, [480], '480p', 720];
        yield 'manual upright tier at the source\'s width' => ['member', true, true, 1920, [1920], '1080p', 1080];
        yield 'manual upright tier wider than the source' => ['member', true, true, 1920, [], '1440p', 1080, true];
        yield 'automatic tiers of an upright source' => ['member', true, true, 1920, [640, 1280, 1920], null, 1080];
        yield 'automatic tiers of an upright source below 720 columns' => ['member', true, true, 1280, [640, 854], null, 576];
        yield 'manual source below minimum tier' => ['member', true, true, 180, [], '360p', 320, true];
        yield 'manual zero source dimension' => ['member', true, true, 0, [], '360p', 640, true];
        yield 'manual tier no longer qualified' => ['member', true, true, 2160, [], '720p', 3840, true, false];
        yield 'manual tier the policy does not qualify, as above the worker\'s encoder frame' => ['member', true, true, 4320, [], '8K', 7680, true];
        yield 'manual still requires library access' => ['unrelated', true, false, 2160, [], '720p'];
        yield 'source quality of an NTSC DVD frame' => ['member', true, true, 480, [480], 'source', 720];
        yield 'source quality of a 4K frame' => ['member', true, true, 2160, [2160], 'source', 3840];
        yield 'source quality below the smallest tier' => ['member', true, true, 240, [240], 'source', 320];
        yield 'source quality of a portrait frame' => ['member', true, true, 1920, [1920], 'source', 1080];
        yield 'source quality with one video slot' => ['member', true, true, 1080, [1080], 'source', 1920, false, true, 1];
        yield 'source quality of an unknown frame' => ['member', true, true, null, [], 'source', 1920, true];
        yield 'source quality whose reference tier is not qualified' => ['member', true, true, 1080, [], 'source', 1920, true, false];
        yield 'source quality of a frame wider than the worker\'s encoder takes' => ['member', true, true, 2160, [], 'source', 5120, true];
        yield 'source quality of a DCI 4K frame the common frame holds' => ['member', true, true, 2160, [2160], 'source', 4096];
        yield 'source quality still requires library access' => ['unrelated', true, false, 1080, [], 'source', 1920];

    }

    public function testATierRefusedForTheUsersShareCancelsOnlyTheSessionsTheStartCreated(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE videos (id TEXT PRIMARY KEY, height INTEGER, width INTEGER, probe TEXT)');
        $userId = new Uuid();
        $videoId = new Uuid();
        $requestId = new Uuid()->toString();
        $connection->insert('videos', ['id' => $videoId->toString(), 'height' => 1080, 'width' => 1920]);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($userId->toString(), 'test@baander.app', ''));
        $security->method('isGranted')->willReturn(true);
        $handedBack = TranscodeSession::create($userId, new Uuid(), $videoId, AudioProfile::streamingStereo());
        $created = TranscodeSession::create($userId, new Uuid(), $videoId, AudioProfile::streamingStereo());
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (CreateTranscodeSessionCommand $command) use ($handedBack, $created): Envelope {
            $envelope = new Envelope($command);

            return match ($command->getQualityTier()->name) {
                '360p' => $envelope->with(new HandledStamp($handedBack, 'test-handler')),
                '720p' => $envelope->with(new HandledStamp($created, 'test-handler')),
                default => throw new HandlerFailedException($envelope, [TranscodeSessionLimitException::at(6)]),
            };
        });
        $store = $this->createMock(TranscodeSessionSharePort::class);
        $store->method('heldBy')->willReturn([
            new HeldTranscodeSession($handedBack->getId(), $handedBack->getJobId(), $videoId, $requestId, '360p', new \DateTimeImmutable(), true),
        ]);
        $store->method('lock')->willReturnCallback(static fn (Uuid $session): HeldTranscodeSession => new HeldTranscodeSession($session, $created->getJobId(), $videoId, $requestId, '720p', new \DateTimeImmutable(), false));
        $store->expects(self::once())->method('end')->with(self::callback(static fn (HeldTranscodeSession $session): bool => $session->sessionId->equals($created->getId())));
        $playback = new AuthorizedPlayback($security, $connection, $bus, new MockClock(), $this->qualityTiers(), $this->freeSessionShare($store), $this->presentations(), $this->createStub(MediaExecutionPolicyInterface::class), $this->qualityChoices(), $this->acceptingStartup($connection));

        try {
            $playback->start($videoId, $requestId);
            self::fail('The third tier was refused.');
        } catch (HandlerFailedException $failure) {
            self::assertInstanceOf(TranscodeSessionLimitException::class, HandlerFailure::cause($failure));
        } finally {
            $connection->close();
        }
    }

    public function testEveryTierIsAdmittedBeforeAnyIsAwaited(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE videos (id TEXT PRIMARY KEY, height INTEGER, width INTEGER, probe TEXT)');
        $connection->executeStatement('CREATE TABLE transcode_jobs (id TEXT PRIMARY KEY, public_id TEXT, owner_user_id TEXT, video_id TEXT, height INTEGER, status TEXT, request_id TEXT)');
        $connection->executeStatement("CREATE TABLE transcode_sessions (id TEXT PRIMARY KEY, public_id TEXT, user_id TEXT, video_id TEXT, job_id TEXT, updated_at TEXT, state TEXT NOT NULL DEFAULT 'active')");
        $connection->executeStatement('CREATE TABLE transcode_runtime_state (job_id TEXT PRIMARY KEY, session_id TEXT, request_id TEXT)');
        $userId = new Uuid();
        $videoId = new Uuid();
        $requestId = new Uuid()->toString();
        $connection->insert('videos', ['id' => $videoId->toString(), 'height' => 1080, 'width' => 1920]);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($userId->toString(), 'test@baander.app', ''));
        $security->method('isGranted')->willReturn(true);
        $events = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (CreateTranscodeSessionCommand $command) use ($connection, $userId, $videoId, $requestId, &$events): Envelope {
            self::assertFalse($command->awaitAcceptance, 'The start waits for its tiers itself.');
            $session = TranscodeSession::create($userId, new Uuid(), $videoId, AudioProfile::streamingStereo());
            $job = $session->getJobId()->toString();
            $connection->insert('transcode_jobs', ['id' => $job, 'public_id' => new PublicId()->toString(), 'owner_user_id' => $userId->toString(), 'video_id' => $videoId->toString(), 'height' => $command->getQualityTier()->height, 'status' => 'pending', 'request_id' => $requestId]);
            $connection->insert('transcode_sessions', ['id' => $session->getId()->toString(), 'public_id' => $session->getPublicId()->toString(), 'user_id' => $userId->toString(), 'video_id' => $videoId->toString(), 'job_id' => $job]);
            $connection->insert('transcode_runtime_state', ['job_id' => $job, 'session_id' => $session->getId()->toString(), 'request_id' => $requestId]);
            $events[] = 'admit ' . $command->getQualityTier()->name;

            return new Envelope($command, [new HandledStamp($session, 'test-handler')]);
        });
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $ownership->method('find')->willReturnCallback(static function (Uuid $job) use ($connection, $requestId, &$events): TranscodeRuntimeSnapshot {
            $events[] = 'await ' . $connection->fetchOne('SELECT height FROM transcode_jobs WHERE id = ?', [$job->toString()]) . 'p';
            $session = (string) $connection->fetchOne('SELECT session_id FROM transcode_runtime_state WHERE job_id = ?', [$job->toString()]);

            return new TranscodeRuntimeSnapshot($job, Uuid::fromString($session), $requestId, new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 1, 1, 'accepted', null, null, true);
        });
        $startup = new TranscodeStartupWait($ownership, $this->createStub(SleeperInterface::class), $this->freeSessionShare());
        $playback = new AuthorizedPlayback($security, $connection, $bus, new MockClock(), $this->qualityTiers(), $this->freeSessionShare(), $this->presentations(), $this->createStub(MediaExecutionPolicyInterface::class), $this->qualityChoices(), $startup);

        try {
            self::assertCount(3, $playback->start($videoId, $requestId));
            // Workers accept the admitted tiers in parallel, so the start waits for the slowest tier, not their sum.
            self::assertSame(['admit 360p', 'admit 720p', 'admit 1080p', 'await 360p', 'await 720p', 'await 1080p'], $events);
        } finally {
            $connection->close();
        }
    }

    public function testSigningRenewsOnlyAnAgedSignOfLifeOfTheActorsOwnSessions(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE transcode_sessions (id TEXT PRIMARY KEY, public_id TEXT, user_id TEXT, updated_at TEXT)');
        $actor = new Uuid();
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($actor->toString(), 'viewer@baander.app', ''));
        // A paused player signs every second; its last write was two hours ago.
        $paused = new PublicId();
        // A playing session's report renewed it a moment ago.
        $playing = new PublicId();
        $foreign = new PublicId();
        $connection->insert('transcode_sessions', [
            'id' => 'paused',
            'public_id' => $paused->toString(),
            'user_id' => $actor->toString(),
            'updated_at' => '2026-11-10 10:00:00.000000+00:00',
        ]);
        $connection->insert('transcode_sessions', [
            'id' => 'playing',
            'public_id' => $playing->toString(),
            'user_id' => $actor->toString(),
            'updated_at' => '2026-11-10 11:59:58.000000+00:00',
        ]);
        $connection->insert('transcode_sessions', [
            'id' => 'foreign',
            'public_id' => $foreign->toString(),
            'user_id' => new Uuid()->toString(),
            'updated_at' => '2026-11-10 10:00:00.000000+00:00',
        ]);
        $clock = new MockClock(new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('UTC')));
        $playback = new AuthorizedPlayback($security, $connection, $this->createStub(MessageBusInterface::class), $clock, $this->qualityTiers(), $this->freeSessionShare(), $this->presentations(), $this->createStub(MediaExecutionPolicyInterface::class), $this->qualityChoices(), $this->acceptingStartup($connection));
        $signs = static fn(string $id): string => (string) $connection->fetchOne('SELECT updated_at FROM transcode_sessions WHERE id = :id', ['id' => $id]);
        try {
            $playback->touchSessions([$paused, $playing, $foreign]);

            self::assertSame('2026-11-10 12:00:00.000000+00:00', $signs('paused'));
            self::assertSame('2026-11-10 11:59:58.000000+00:00', $signs('playing'), 'A session renewed within the interval is not written.');
            self::assertSame('2026-11-10 10:00:00.000000+00:00', $signs('foreign'), 'Another user\'s session is never renewed.');

            // The next signings inside the interval write nothing.
            $clock->modify('2026-11-10 12:59:59');
            $playback->touchSessions([$paused]);
            self::assertSame('2026-11-10 12:00:00.000000+00:00', $signs('paused'));
            $clock->modify('2026-11-10 13:00:01');
            $playback->touchSessions([$paused]);
            self::assertSame('2026-11-10 13:00:01.000000+00:00', $signs('paused'));
            // A refreshing signing renews an aged sign of life on the native client's heartbeat cadence.
            $clock->modify('2026-11-10 13:00:32');
            $playback->touchSessions([$paused], PlaybackPortInterface::REFRESH_SIGN_OF_LIFE_SECONDS);
            self::assertSame('2026-11-10 13:00:32.000000+00:00', $signs('paused'));

            $playback->touchSessions([]);
        } finally {
            $connection->close();
        }
    }

    public function testControlsExposeOnlyTheActorsCurrentRuntimeSession(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE transcode_jobs (id TEXT PRIMARY KEY, public_id TEXT, owner_user_id TEXT, video_id TEXT, height INTEGER, status TEXT, request_id TEXT, presentation_selection TEXT)');
        $connection->executeStatement("CREATE TABLE transcode_sessions (id TEXT PRIMARY KEY, public_id TEXT, user_id TEXT, video_id TEXT, job_id TEXT, updated_at TEXT, state TEXT NOT NULL DEFAULT 'active')");
        $connection->executeStatement('CREATE TABLE transcode_runtime_state (job_id TEXT PRIMARY KEY, session_id TEXT, request_id TEXT)');
        $actor = new Uuid();
        $video = new Uuid();
        $job = new PublicId();
        $session = new PublicId();
        $requestId = new Uuid()->toString();
        $otherRequestId = new Uuid()->toString();
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($actor->toString(), 'viewer@baander.app', ''));
        $connection->insert('transcode_jobs', [
            'id' => 'job',
            'public_id' => $job->toString(),
            'owner_user_id' => $actor->toString(),
            'video_id' => $video->toString(),
            'height' => 720,
            'status' => 'in_progress',
            'request_id' => $requestId,
        ]);
        $connection->insert('transcode_sessions', [
            'id' => 'session',
            'public_id' => $session->toString(),
            'user_id' => $actor->toString(),
            'video_id' => $video->toString(),
            'job_id' => 'job',
        ]);
        $connection->insert('transcode_runtime_state', ['job_id' => 'job', 'session_id' => 'session', 'request_id' => $requestId]);
        $connection->insert('transcode_jobs', [
            'id' => 'other-job',
            'public_id' => new PublicId()->toString(),
            'owner_user_id' => $actor->toString(),
            'video_id' => $video->toString(),
            'height' => 720,
            'status' => 'in_progress',
            'request_id' => $otherRequestId,
        ]);
        $connection->insert('transcode_sessions', [
            'id' => 'other-session',
            'public_id' => new PublicId()->toString(),
            'user_id' => $actor->toString(),
            'video_id' => $video->toString(),
            'job_id' => 'other-job',
        ]);
        $connection->insert('transcode_runtime_state', ['job_id' => 'other-job', 'session_id' => 'other-session', 'request_id' => $otherRequestId]);
        $copyJob = new PublicId();
        $copySession = new PublicId();
        $connection->insert('transcode_jobs', [
            'id' => 'copy-job',
            'public_id' => $copyJob->toString(),
            'owner_user_id' => $actor->toString(),
            'video_id' => $video->toString(),
            'height' => 720,
            'status' => 'in_progress',
            'request_id' => $requestId,
            'presentation_selection' => '{"mode":"copy"}',
        ]);
        $connection->insert('transcode_sessions', [
            'id' => 'copy-session',
            'public_id' => $copySession->toString(),
            'user_id' => $actor->toString(),
            'video_id' => $video->toString(),
            'job_id' => 'copy-job',
        ]);
        $connection->insert('transcode_runtime_state', ['job_id' => 'copy-job', 'session_id' => 'copy-session', 'request_id' => $requestId]);
        $playback = new AuthorizedPlayback($security, $connection, $this->createStub(MessageBusInterface::class), new MockClock(), $this->qualityTiers(), $this->freeSessionShare(), $this->presentations(), $this->createStub(MediaExecutionPolicyInterface::class), $this->qualityChoices(), $this->acceptingStartup($connection));
        try {
            self::assertSame([$job->toString()], array_keys($this->currentSessions($playback, $video, $requestId, $job)));
            self::assertSame($session->toString(), $this->currentSessions($playback, $video, $requestId, $job)[$job->toString()]->toString());
            self::assertEquals([$copyJob->toString() => $copySession], $playback->findSessions($video, $requestId, [$copyJob]));
            // The lookup also serves the quality ladder, which is no sign of life: it writes nothing.
            self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM transcode_sessions WHERE updated_at IS NOT NULL'));
            self::assertSame([], $playback->findSessions($video, $otherRequestId, [$copyJob]));
            self::assertSame([], $playback->findSessions($video, $requestId, [new PublicId()]));
            self::assertSame([], $playback->findSessions($video, $requestId, []));
            $connection->update('transcode_sessions', ['user_id' => new Uuid()->toString()], ['id' => 'session']);
            self::assertSame([], $this->currentSessions($playback, $video, $requestId, $job));
            $connection->update('transcode_sessions', ['user_id' => $actor->toString()], ['id' => 'session']);
            $connection->update('transcode_runtime_state', ['session_id' => 'retired-session'], ['job_id' => 'job']);
            self::assertSame([], $this->currentSessions($playback, $video, $requestId, $job));
        } finally {
            $connection->close();
        }
    }

    /**
     * @param array<int, array{job: ?string, session: string, outcome: string}> $jobs Job status (null when the job is gone), session state and execution outcome by tier height
     */
    #[DataProvider('endedSessions')]
    public function testEndedSessionsAreNotHeldAndSayWhyTheyEnded(array $jobs, ?PlaybackEndReason $reason): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE transcode_jobs (id TEXT PRIMARY KEY, public_id TEXT, owner_user_id TEXT, video_id TEXT, height INTEGER, status TEXT, request_id TEXT)');
        $connection->executeStatement('CREATE TABLE transcode_sessions (id TEXT PRIMARY KEY, public_id TEXT, user_id TEXT, video_id TEXT, job_id TEXT, updated_at TEXT, state TEXT NOT NULL)');
        $connection->executeStatement('CREATE TABLE transcode_runtime_state (job_id TEXT PRIMARY KEY, session_id TEXT, request_id TEXT, outcome TEXT)');
        $actor = new Uuid();
        $video = new Uuid();
        $requestId = new Uuid()->toString();
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($actor->toString(), 'viewer@baander.app', ''));
        $named = [];
        $held = [];
        foreach ($jobs as $height => $row) {
            $job = new PublicId();
            $named[] = $job;
            if ($row['job'] === null) {
                continue;
            }
            $connection->insert('transcode_jobs', [
                'id' => 'job-' . $height,
                'public_id' => $job->toString(),
                'owner_user_id' => $actor->toString(),
                'video_id' => $video->toString(),
                'height' => $height,
                'status' => $row['job'],
                'request_id' => $requestId,
            ]);
            $connection->insert('transcode_sessions', [
                'id' => 'session-' . $height,
                'public_id' => new PublicId()->toString(),
                'user_id' => $actor->toString(),
                'video_id' => $video->toString(),
                'job_id' => 'job-' . $height,
                'state' => $row['session'],
            ]);
            $connection->insert('transcode_runtime_state', [
                'job_id' => 'job-' . $height,
                'session_id' => 'session-' . $height,
                'request_id' => $requestId,
                'outcome' => $row['outcome'],
            ]);
            if (in_array($row['job'], ['pending', 'in_progress', 'completed'], true) && !in_array($row['session'], ['cancelled', 'failed'], true)) {
                $held[] = $job->toString();
            }
        }
        // Another client's failed job for the same video never explains this client's sessions.
        $connection->insert('transcode_jobs', [
            'id' => 'other',
            'public_id' => new PublicId()->toString(),
            'owner_user_id' => $actor->toString(),
            'video_id' => $video->toString(),
            'height' => 360,
            'status' => 'failed',
            'request_id' => new Uuid()->toString(),
        ]);
        $playback = new AuthorizedPlayback($security, $connection, $this->createStub(MessageBusInterface::class), new MockClock(), $this->qualityTiers(), $this->freeSessionShare(), $this->presentations(), $this->createStub(MediaExecutionPolicyInterface::class), $this->qualityChoices(), $this->acceptingStartup($connection));
        try {
            self::assertSame($held, array_keys($playback->findSessions($video, $requestId, $named)));
            if ($reason !== null) {
                self::assertSame($reason, $playback->endReason($video, $requestId, $named));
            }
        } finally {
            $connection->close();
        }
    }

    /** @return iterable<string, array{array<int, array{job: ?string, session: string, outcome: string}>, ?PlaybackEndReason}> */
    public static function endedSessions(): iterable
    {
        $row = static fn(?string $job, string $session, string $outcome): array => ['job' => $job, 'session' => $session, 'outcome' => $outcome];
        yield 'held sessions' => [[360 => $row('in_progress', 'active', 'ready'), 720 => $row('completed', 'paused', 'complete')], null];
        yield 'expired, before job cleanup' => [[360 => $row('in_progress', 'cancelled', 'cancelled'), 720 => $row('pending', 'cancelled', 'cancelled')], PlaybackEndReason::Expired];
        yield 'jobs removed by cleanup' => [[360 => $row(null, 'cancelled', 'cancelled'), 720 => $row(null, 'cancelled', 'cancelled')], PlaybackEndReason::Expired];
        yield 'one rendition expired, another still held' => [[360 => $row('in_progress', 'cancelled', 'cancelled'), 720 => $row('in_progress', 'active', 'ready')], null];
        yield 'failed job' => [[360 => $row('failed', 'active', 'failed'), 720 => $row('in_progress', 'cancelled', 'cancelled')], PlaybackEndReason::Failed];
        yield 'refused execution' => [[360 => $row('pending', 'cancelled', 'refused')], PlaybackEndReason::Failed];
        yield 'session failed after an interruption' => [[360 => $row('in_progress', 'failed', 'accepted')], PlaybackEndReason::Failed];
        yield 'cancelled job' => [[360 => $row('cancelled', 'cancelled', 'cancelled'), 720 => $row('cancelled', 'cancelled', 'cancelled')], PlaybackEndReason::Cancelled];
        yield 'cancelled session of a finished presentation' => [[360 => $row('completed', 'cancelled', 'cancelled')], PlaybackEndReason::Cancelled];
        yield 'finished presentation that gave way to another start' => [[360 => $row('completed', 'cancelled', 'complete')], PlaybackEndReason::Expired];
    }

    #[DataProvider('namedTiers')]
    public function testAQualityNamedAtCreationMustBeOneTheSourceCanGet(
        int $width,
        int $height,
        string $quality,
        ?string $frame,
        bool $qualified = true,
        ?string $encoder = null,
        ?float $sampleAspectRatio = null,
    ): void {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE videos (id TEXT PRIMARY KEY, height INTEGER, width INTEGER, probe TEXT)');
        $videoId = new Uuid();
        $connection->insert('videos', ['id' => $videoId->toString(), 'height' => $height, 'width' => $width,
            'probe' => json_encode($sampleAspectRatio === null ? [] : ['sampleAspectRatio' => $sampleAspectRatio], JSON_THROW_ON_ERROR)]);
        $tiers = $this->createStub(AllowedQualityTiersPortInterface::class);
        $tiers->method('qualifiedTierNames')->willReturn($qualified ? QualityTier::NAMES : ['360p', '480p', '720p']);
        $playback = new AuthorizedPlayback(
            $this->createStub(Security::class),
            $connection,
            $this->createStub(MessageBusInterface::class),
            new MockClock(),
            $tiers,
            $this->freeSessionShare(),
            $this->presentations(),
            $this->createStub(MediaExecutionPolicyInterface::class),
            new VideoQualityChoices($tiers, $encoder === null ? self::unreportedWorker() : $this->reportedWorker($encoder)),
            $this->acceptingStartup(),
        );
        if ($frame === null) {
            $this->expectException(RequestedQualityUnavailableException::class);
        }
        try {
            $tier = $playback->availableTier($videoId, $quality);
            self::assertSame($frame, sprintf('%s %dx%d', $tier->name, $tier->width, $tier->height));
        } catch (RequestedQualityUnavailableException $refusal) {
            self::assertSame(['reason' => 'requested_quality_unavailable', 'qualityTier' => RequestedQuality::fromString($quality)->id], $refusal->details);
            throw $refusal;
        } finally {
            $connection->close();
        }
    }

    /** @return iterable<string, array{0: int, 1: int, 2: string, 3: ?string, 4?: bool, 5?: string, 6?: float}> */
    public static function namedTiers(): iterable
    {
        yield '12K of a 1080p source upscales' => [1920, 1080, '12K', null];
        yield '1080p of a 1080p source' => [1920, 1080, '1080p', '1080p 1920x1080'];
        yield '2160p names the 4K tier' => [3840, 2160, '2160p', '4K 3840x2160'];
        yield '360p of a 300-line source, as on Auto' => [400, 300, '360p', '360p 640x360'];
        yield '480p of a 300-line source upscales' => [400, 300, '480p', null];
        yield '1080p of an upright phone video' => [1080, 1920, '1080p', '1080p 1080x1920'];
        yield '1440p of an upright 4K video, taller than an unmeasured device takes' => [2160, 3840, '1440p', null, true, 'hevc_vaapi'];
        yield '1440p of an upright 4K video on libx265' => [2160, 3840, '1440p', '1440p 1440x2560', true, 'libx265'];
        yield '360p of an upright 240-column source, as on Auto' => [240, 426, '360p', '360p 360x640'];
        yield '480p of a 16:9 broadcast stored taller than wide' => [544, 576, '480p', '480p 854x480', true, 'libx265', 32 / 17];
        yield '480p of an upright 544x576 video' => [544, 576, '480p', '480p 480x854', true, 'libx265', 1.0];
        yield 'unqualified tier of a large enough source' => [3840, 2160, '1080p', null, false];
        yield 'source of an NTSC DVD frame' => [720, 480, 'source', 'source 720x480'];
        yield 'source of an odd frame, rounded down to even dimensions' => [721, 481, 'source', 'source 720x480'];
        yield 'source of a DCI 4K frame' => [4096, 2160, 'source', 'source 4096x2160'];
        yield 'source of a frame wider than the worker\'s encoder takes' => [5120, 2160, 'source', null];
        yield 'source of an 8K frame before a worker reports a larger frame' => [7680, 4320, 'source', null];
        yield 'source whose reference tier is not qualified' => [1920, 1080, 'source', null, false];
        yield 'source of an unknown frame' => [0, 0, 'source', null];
        // libx265 takes every frame, so only the quality policy, which stops at 720p here, can refuse these.
        yield 'source of a crafted 8192x360 frame, whose pixels need 1440p' => [8192, 360, 'source', null, false, 'libx265'];
        yield 'source of a 640x360 frame, through 360p' => [640, 360, 'source', 'source 640x360', false, 'libx265'];
    }

    private function presentations(): EncodePresentationPort
    {
        $presentations = $this->createStub(EncodePresentationPort::class);
        $presentations->method('select')->willReturn(new PresentationSelection('encode', 'source', 0, 1, 'mp4', 'configuration'));

        return $presentations;
    }

    /** Delivery's source-quality rule before any worker has reported its encoder. */
    private function qualityChoices(bool $qualified = true): VideoQualityChoicesPortInterface
    {
        return new VideoQualityChoices($this->qualityTiers($qualified), self::unreportedWorker());
    }

    /** A worker that reported this encoder, without a measured frame. */
    private function reportedWorker(string $encoder): WorkerEncoderCapabilitiesSnapshotStore
    {
        $path = sys_get_temp_dir() . '/baander-reported-capabilities-' . bin2hex(random_bytes(6)) . '.json';
        $this->snapshotPaths[] = $path;
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($path);
        $snapshots->publish(EncoderProfile::fromEncoderName($encoder), 1.0, 'worker.baander.app');

        return $snapshots;
    }

    /** A worker that has not reported its encoder: every encode keeps the common 4096x2304 frame. */
    private static function unreportedWorker(): WorkerEncoderCapabilitiesSnapshotStore
    {
        return new WorkerEncoderCapabilitiesSnapshotStore(sys_get_temp_dir() . '/baander-absent-capabilities-' . bin2hex(random_bytes(6)) . '.json');
    }

    private function qualityTiers(bool $qualified = true): AllowedQualityTiersPortInterface
    {
        $tiers = $this->createStub(AllowedQualityTiersPortInterface::class);
        $tiers->method('allowedTierNames')->willReturn([]);
        $tiers->method('qualifiedTierNames')->willReturn($qualified ? ['360p', '480p', '720p', '1080p', '1440p', '4K'] : []);
        return $tiers;
    }

    /**
     * @return array<string, PublicId>
     * @phpstan-impure
     */
    private function currentSessions(AuthorizedPlayback $playback, Uuid $video, string $requestId, PublicId $jobId): array
    {
        return $playback->findSessions($video, $requestId, [$jobId]);
    }
}
