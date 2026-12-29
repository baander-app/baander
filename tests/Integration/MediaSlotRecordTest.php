<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\MediaSlotBounds;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\HeldTranscodeSession;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Service\TranscodeSessionShare;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PreparationStage;
use App\Transcode\Infrastructure\Doctrine\TranscodeRuntimeState;
use App\Transcode\Infrastructure\Doctrine\TranscodeSessionShareStore;
use App\Transcode\Infrastructure\Worker\DoctrineMediaSlotRecord;
use App\Transcode\Infrastructure\Worker\MediaSlotHolder;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * The media worker's slot record on migrated PostgreSQL, and the counts that read it: the video
 * slots a start makes room in, the slot wait its 503 names, and whether a held session holds a
 * slot. Each test copies the slot tables into a schema of its own inside the rolled-back transaction
 * and writes holder rows through the record beside the runtime and disc menu rows they cover, so
 * every case is shown without running a worker.
 */
final class MediaSlotRecordTest extends TestCase
{
    use OwnershipPersistenceHarness {
        setUp as private startHarness;
    }

    private const array TABLES = [
        'videos',
        'transcode_jobs',
        'transcode_sessions',
        'transcode_runtime_state',
        'transcode_control_receipts',
        'disc_menu_sessions',
        'media_slot_holders',
        'worker_deployment_leases',
        'worker_deployment_boots',
    ];
    private const string NAMESPACE = 'baander.app:workers';

    private Connection $connection;
    private TranscodeRuntimeState $runtime;
    private string $schema;
    /** The media worker launch that holds the namespace's active lease. */
    private MediaWorkerIdentity $worker;

    protected function setUp(): void
    {
        $this->startHarness();
        $this->connection = $this->manager->getConnection();
        $this->schema = 'media_slots_' . (random_bytes(6) |> bin2hex(...));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement(sprintf('CREATE TABLE %1$s.%2$s (LIKE public.%2$s INCLUDING ALL)', $this->schema, $table));
        }
        $this->connection->executeStatement(sprintf('SET LOCAL search_path TO %s, public', $this->schema));
        $this->runtime = new TranscodeRuntimeState($this->connection, self::transaction($this->connection));
        $this->worker = new MediaWorkerIdentity(self::NAMESPACE, str_repeat('a', 32), 'media', 1);
        $this->lease(self::NAMESPACE, $this->worker->bootId);
    }

    public function testAChildOfAnotherStartWhoseAdmissionWasRefusedKeepsItsSlotAndAStartNamesTheSlotWait(): void
    {
        $profile = self::videoSlots(1);
        $refused = $this->admit(Uuid::generate());
        $this->hold($this->worker, $this->video($refused, 'media-video-0'));
        self::assertTrue($this->runtime->expireAdmission($refused->getJobId(), $refused->getId(), $this->requestOf($refused)));

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots(), 'The refused admission\'s child still runs on the slot.');
        self::assertSame(PreparationStage::AwaitingVideoSlot, $this->stage($profile, $this->admit(Uuid::generate())));
    }

    /** @return iterable<string, array{string}> */
    public static function endedOutcomes(): iterable
    {
        yield 'cancelled' => ['cancelled'];
        yield 'completed' => ['complete'];
        yield 'failed' => ['failed'];
    }

    #[DataProvider('endedOutcomes')]
    public function testAChildWhoseExecutionEndedHoldsItsSlotUntilItIsReaped(string $outcome): void
    {
        $profile = self::videoSlots(1);
        $ended = $this->admit(Uuid::generate(), $outcome);
        $this->hold($this->worker, $this->video($ended, 'media-video-0'));

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots());
        self::assertSame(PreparationStage::AwaitingVideoSlot, $this->stage($profile, $this->admit(Uuid::generate())));

        $this->hold($this->worker);
        self::assertSame(0, $this->store($profile)->occupiedVideoSlots(), 'A reaped child holds nothing.');
    }

    public function testADiscMenuChildWhoseSessionClosedHoldsItsSlotUntilItIsReaped(): void
    {
        $profile = self::videoSlots(1);
        $menu = $this->discMenu(Uuid::generate(), 'closed');
        $this->hold($this->worker, $this->menuChild($menu, 'media-video-0'));

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots());
        self::assertSame(PreparationStage::AwaitingVideoSlot, $this->stage($profile, $this->admit(Uuid::generate())));
    }

    public function testFiveParkedDiscMenuChildrenWithholdOneVideoSlot(): void
    {
        $profile = self::videoSlots(1);
        $parked = [];
        foreach (range(1, 5) as $ignored) {
            // Each plays its title without a pop-up, so its row reads as giving the slot back.
            $parked[] = $this->menuChild($this->discMenu(Uuid::generate(), 'content'), null);
        }
        $this->hold($this->worker, ...$parked);

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots(), 'The fifth parked child keeps its pooled connections, so the worker withholds a slot.');
        self::assertSame(PreparationStage::AwaitingVideoSlot, $this->stage($profile, $this->admit(Uuid::generate())));
    }

    public function testUnderRemuxTheSlotWaitCountsAnAudioCopyThatRoomMakingLeavesOut(): void
    {
        $profile = new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2);
        $copy = $this->admit(Uuid::generate(), 'accepted');
        $this->hold($this->worker, $this->audioChild('track-copy', 'media-copy-0'), $this->video($copy, 'media-copy-1'));

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots(), 'No session holds the audio copy, so no start can end it for its slot.');
        self::assertSame(PreparationStage::AwaitingVideoSlot, $this->stage($profile, $this->admit(Uuid::generate())), 'The audio copy fills the second copy slot.');
    }

    /**
     * The worker takes a download's slot back for a start, so the slot counts as free: a start
     * neither waits for it nor ends another member's silent session to get one.
     */
    public function testADownloadChildOnTheLastVideoSlotLeavesTheSlotFreeAndEndsNoSilentSession(): void
    {
        $profile = self::videoSlots(2);
        $silent = $this->admit(Uuid::generate(), 'accepted');
        $this->hold($this->worker, $this->video($silent, 'media-video-0'), $this->downloadChild('media-video-1'));

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots());
        self::assertFalse($this->share($profile)->everyVideoSlotOccupied([]));
        $this->share($profile, sessionsPerUser: 2)->makeRoom(Uuid::generate(), $this->videoRow(), Uuid::generate()->toString());
        self::assertSame('active', $this->connection->fetchOne('SELECT state FROM transcode_sessions WHERE id = ?', [$silent->getId()->toString()]));
    }

    public function testATranscodeDeploymentsAudioChildrenTakeNoVideoSlot(): void
    {
        $profile = new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 1);
        $this->hold($this->worker, $this->audioChild('track-encode', 'media-audio-0'));

        self::assertSame(0, $this->store($profile)->occupiedVideoSlots());
        self::assertNull($this->stage($profile, $this->admit(Uuid::generate())));
    }

    public function testAPageChildIsRecordedAndTakesNoSlotOfAStart(): void
    {
        $profile = new DeploymentProfile('remux', 1, 2, 1, sharedCopySlots: 1);
        $this->hold($this->worker, new MediaSlotHolder('page', '0123456789abcdef-1600-1', null, 'media-page-0', 1, self::now()));

        self::assertSame('page', $this->connection->fetchOne('SELECT holder_kind FROM media_slot_holders'));
        self::assertSame(0, $this->store($profile)->occupiedVideoSlots());
        self::assertNull($this->stage($profile, $this->admit(Uuid::generate())));
    }

    /** @return iterable<string, array{bool}> */
    public static function ownership(): iterable
    {
        yield 'live claim' => [false];
        yield 'lapsed claim' => [true];
    }

    #[DataProvider('ownership')]
    public function testAnExecutionWithALiveRowCountsOnce(bool $lapsed): void
    {
        $profile = self::videoSlots(2);
        $running = $this->admit(Uuid::generate());
        $this->hold($this->worker, $this->video($running, 'media-video-0'));
        $this->accept($running);
        if ($lapsed) {
            $this->connection->executeStatement("UPDATE transcode_runtime_state SET lease_expires_at = transaction_timestamp() - interval '1 second' WHERE job_id = ?", [$running->getJobId()->toString()]);
        }

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots());
        self::assertNull($this->stage($profile, $this->admit(Uuid::generate())), 'The second slot is free.');
    }

    public function testAnOldChildOfAnotherSessionForAReadmittedJobCountsOnceAsOtherWork(): void
    {
        $profile = self::videoSlots(1);
        $user = Uuid::generate();
        $first = $this->admit($user);
        $this->hold($this->worker, $this->video($first, 'media-video-0'));
        self::assertTrue($this->runtime->expireAdmission($first->getJobId(), $first->getId(), $this->requestOf($first)));
        $second = $this->readmit($first, $user);
        $store = $this->store($profile);

        self::assertSame(1, $store->occupiedVideoSlots(), 'The old child, not the pending re-admission.');
        self::assertSame([false], $this->slotHolding($store, $user), 'The re-admitted session has no child yet.');
        self::assertTrue($this->share($profile)->everyVideoSlotOccupied([$second->getId()]), 'The old child belongs to another session.');
    }

    public function testRowsOfALaunchWhoseLeaseExpiredOrIsNotActiveDoNotCount(): void
    {
        $profile = self::videoSlots(3);
        $expired = new MediaWorkerIdentity('baander.app:expired', str_repeat('b', 32), 'media', 1);
        $this->lease($expired->namespace, $expired->bootId, expiresIn: '-1 second');
        $available = new MediaWorkerIdentity('baander.app:available', str_repeat('c', 32), 'media', 1);
        $this->lease($available->namespace, $available->bootId, state: 'available');
        // An earlier boot of the active namespace, whose lease another boot now holds.
        $replaced = new MediaWorkerIdentity(self::NAMESPACE, str_repeat('d', 32), 'media', 1);
        foreach ([$expired, $available, $replaced] as $index => $launch) {
            $this->hold($launch, $this->video($this->admit(Uuid::generate(), 'failed'), 'media-video-' . $index));
        }

        self::assertSame(0, $this->store($profile)->occupiedVideoSlots());
        self::assertFalse($this->share($profile)->everyVideoSlotOccupied([]));
    }

    public function testRowsOfARetiringBootStillCountWhileItsLeaseIsActive(): void
    {
        $profile = self::videoSlots(1);
        $this->connection->executeStatement(
            "INSERT INTO worker_deployment_boots (namespace, boot_id, daemon_id, manifest_hash, retirement_requested_at) VALUES (?, ?, 'control', ?, clock_timestamp())",
            [self::NAMESPACE, $this->worker->bootId, str_repeat('e', 16)],
        );
        $this->hold($this->worker, $this->video($this->admit(Uuid::generate(), 'cancelled'), 'media-video-0'));

        self::assertSame(1, $this->store($profile)->occupiedVideoSlots(), 'Its children hold their slots while they drain.');
    }

    public function testAStartWhoseOwnRefusedChildHoldsTheOnlySlotNamesNoStage(): void
    {
        $profile = self::videoSlots(1);
        $start = $this->admit(Uuid::generate());
        $this->hold($this->worker, $this->video($start, 'media-video-0'));

        self::assertNull($this->stage($profile, $start), 'The start\'s own refused admissions do not count toward the slots.');
    }

    public function testAStartWhoseOwnRefusedAdmissionWasTheOnlyWorkNamesNoStage(): void
    {
        $profile = self::videoSlots(1);

        self::assertNull($this->stage($profile, $this->admit(Uuid::generate())));
    }

    public function testTheStartsAcceptedTierCountsAndItsMissedTierNamesTheSlotWait(): void
    {
        $profile = self::videoSlots(2);
        $other = $this->admit(Uuid::generate());
        $user = Uuid::generate();
        $request = Uuid::generate()->toString();
        $low = $this->admit($user, tier: '360p', request: $request);
        $high = $this->admit($user, tier: '720p', request: $request);
        $this->hold($this->worker, $this->video($other, 'media-video-0'), $this->video($low, 'media-video-1'));
        $this->accept($other);
        $this->accept($low);

        self::assertSame(PreparationStage::AwaitingVideoSlot, $this->stage($profile, $low, $high));
    }

    public function testATierAWorkerAcceptsAsTheDeadlinePassesCountsAsAccepted(): void
    {
        $profile = self::videoSlots(1);
        $user = Uuid::generate();
        $request = Uuid::generate()->toString();
        $low = $this->admit($user, tier: '360p', request: $request);
        $high = $this->admit($user, tier: '720p', request: $request);
        $this->hold($this->worker, $this->video($low, 'media-video-0'));

        // The child on the only slot claims its tier after the start's last poll.
        $stage = $this->stage($profile, $low, $high, onLastPoll: fn () => $this->accept($low));

        self::assertSame('accepted', $this->outcomeOf($low));
        self::assertSame(PreparationStage::AwaitingVideoSlot, $stage, 'The accepted tier holds the slot the missed tier waited for.');
    }

    public function testAChildLaunchedForARefusedAdmissionHoldsTheSlotOfTheSessionThatTookItsJobOver(): void
    {
        $profile = self::videoSlots(1);
        $user = Uuid::generate();
        $first = $this->admit($user);
        $this->hold($this->worker, $this->video($first, 'media-video-0'));
        self::assertTrue($this->runtime->expireAdmission($first->getJobId(), $first->getId(), $this->requestOf($first)));
        $second = $this->readmit($first, $user);
        // The child claims by job, so it claims the job for the session that took it over.
        $this->accept($second);
        $store = $this->store($profile);
        $share = $this->share($profile);

        self::assertSame(1, $store->occupiedVideoSlots());
        self::assertSame([true], $this->slotHolding($store, $user));
        self::assertFalse($share->everyVideoSlotOccupied([$second->getId()]), 'The child belongs to the session that took the job over.');
        self::assertTrue($share->everyVideoSlotOccupied([$first->getId()]));

        $share->withdraw([$second->getId()]);
        self::assertSame('cancelled', $this->outcomeOf($second), 'Ending the session stops the encoder it holds.');
    }

    public function testAHeldSessionHoldsASlotExactlyWhenItsLiveRowIsOnOne(): void
    {
        $profile = self::videoSlots(2);
        $viewer = Uuid::generate();
        $playing = $this->admit($viewer, 'complete');
        $member = Uuid::generate();
        $menu = $this->discMenu($member, 'menu');
        $this->hold($this->worker, $this->video($playing, 'media-video-0'), $this->menuChild($menu, null));
        $store = $this->store($profile);
        $silentSince = new DateTimeImmutable('+1 hour', new DateTimeZone('UTC'));

        self::assertSame([true], $this->slotHolding($store, $viewer), 'Its child still runs on the slot, although the execution completed.');
        self::assertSame([false], $this->slotHolding($store, $member), 'Its child parked, although the menu shows.');
        self::assertSame($playing->getId()->toString(), $store->oldestSlotHolder($silentSince, [])?->sessionId->toString());
        self::assertNull($store->oldestSlotHolder($silentSince, [$playing->getId()]));
        self::assertSame(1, $store->occupiedVideoSlots());
    }

    /** @return iterable<string, array{int}> */
    public static function slotlessChildren(): iterable
    {
        foreach (range(0, 6) as $count) {
            yield $count . ' slotless' => [$count];
        }
    }

    #[DataProvider('slotlessChildren')]
    public function testTheWithheldSlotsMatchWhatTheRunnerWithholds(int $slotless): void
    {
        $profile = self::videoSlots(8);
        $children = array_map(fn (): MediaSlotHolder => $this->menuChild(Uuid::generate(), null), $slotless === 0 ? [] : range(1, $slotless));
        $this->hold($this->worker, ...$children);

        self::assertSame(MediaWorkerRunner::withheldVideoSlotsFor($slotless), $this->store($profile)->occupiedVideoSlots());
        self::assertSame(max(0, $slotless - MediaSlotBounds::PARKED_DISC_MENUS), MediaWorkerRunner::withheldVideoSlotsFor($slotless));
    }

    public function testASyncRewritesOnlyItsOwnLaunchsRows(): void
    {
        $next = new MediaWorkerIdentity(self::NAMESPACE, $this->worker->bootId, 'media', 2);
        $session = $this->admit(Uuid::generate());
        $this->hold($next, $this->audioChild('track-next', 'media-audio-0'));
        $this->hold($this->worker, $this->video($session, 'media-video-0'), $this->menuChild(Uuid::generate(), null));
        self::assertSame([[1, 'disc-menu'], [1, 'video'], [2, 'audio']], $this->rows());

        $this->hold($this->worker, $this->video($session, 'media-video-1'));
        self::assertSame([[1, 'video'], [2, 'audio']], $this->rows());
        self::assertSame(
            ['session_id' => $session->getId()->toString(), 'client_id' => 'media-video-1', 'client_generation' => 1],
            $this->connection->fetchAssociative('SELECT session_id, client_id, client_generation FROM media_slot_holders WHERE launch_generation = 1'),
        );

        $this->hold($this->worker);
        self::assertSame([[2, 'audio']], $this->rows());
    }

    public function testRemovingOtherLaunchesKeepsThisLaunchAndOtherNamespacesWhileTheLeaseIsActive(): void
    {
        $earlier = new MediaWorkerIdentity(self::NAMESPACE, $this->worker->bootId, 'media', 2);
        $current = new MediaWorkerIdentity(self::NAMESPACE, $this->worker->bootId, 'media', 3);
        $otherBoot = new MediaWorkerIdentity(self::NAMESPACE, str_repeat('d', 32), 'media', 1);
        $otherNamespace = new MediaWorkerIdentity('baander.app:other', str_repeat('f', 32), 'media', 1);
        foreach ([$earlier, $current, $otherBoot, $otherNamespace] as $index => $launch) {
            $this->hold($launch, $this->audioChild('track-' . $index, 'media-audio-' . $index));
        }

        $this->connection->executeStatement("UPDATE worker_deployment_leases SET state = 'available' WHERE namespace = ?", [self::NAMESPACE]);
        $this->record($current)->removeOtherLaunches();
        self::assertCount(4, $this->rows(), 'Without the active lease the launch removes nothing.');

        $this->connection->executeStatement("UPDATE worker_deployment_leases SET state = 'active' WHERE namespace = ?", [self::NAMESPACE]);
        $this->record($current)->removeOtherLaunches();
        self::assertSame(
            [[self::NAMESPACE, 3], ['baander.app:other', 1]],
            $this->connection->fetchAllNumeric('SELECT namespace, launch_generation FROM media_slot_holders ORDER BY namespace DESC'),
        );
    }

    public function testASetThatPutsTwoChildrenOnOneSlotViolatesTheRecordAndThrows(): void
    {
        $record = $this->record($this->worker);
        $this->expectException(DriverException::class);

        $record->sync([$this->audioChild('track-one', 'media-audio-0'), $this->audioChild('track-two', 'media-audio-0')]);
    }

    public function testAWriteTheDatabaseRefusesForAnotherReasonIsLoggedAndReportedForARetry(): void
    {
        $logger = new BufferingLogger();
        $record = new DoctrineMediaSlotRecord($this->connection, $this->worker, $logger);
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('DROP TABLE media_slot_holders');
            $this->connection->executeStatement('SET LOCAL search_path TO ' . $this->schema);

            self::assertFalse($record->sync([$this->audioChild('track', 'media-audio-0')]));
        } finally {
            $this->connection->rollBack();
        }

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame(LogLevel::WARNING, $logs[0][0]);
        self::assertTrue($record->sync([$this->audioChild('track', 'media-audio-0')]), 'The next step writes the set.');
    }

    private static function videoSlots(int $slots): DeploymentProfile
    {
        return new DeploymentProfile(videoEncoderSlots: $slots, audioEncoderSlots: 1);
    }

    /** Writes the launch's whole set of children through its record. */
    private function hold(MediaWorkerIdentity $launch, MediaSlotHolder ...$holders): void
    {
        $children = array_values($holders);
        self::assertTrue($this->record($launch)->sync($children));
    }

    private function record(MediaWorkerIdentity $launch): DoctrineMediaSlotRecord
    {
        return new DoctrineMediaSlotRecord($this->connection, $launch, new NullLogger());
    }

    private function video(TranscodeSession $session, ?string $client): MediaSlotHolder
    {
        return new MediaSlotHolder('video', $session->getJobId()->toString(), $session->getId()->toString(), $client, $client === null ? null : 1, self::now());
    }

    private function menuChild(Uuid $menu, ?string $client): MediaSlotHolder
    {
        return new MediaSlotHolder('disc-menu', $menu->toString(), null, $client, $client === null ? null : 1, self::now());
    }

    private function downloadChild(string $client): MediaSlotHolder
    {
        return new MediaSlotHolder('download', Uuid::generate()->toString(), null, $client, 1, self::now());
    }

    private function audioChild(string $key, string $client): MediaSlotHolder
    {
        return new MediaSlotHolder('audio', $key, null, $client, 1, self::now());
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function lease(string $namespace, string $boot, string $state = 'active', string $expiresIn = '30 seconds'): void
    {
        $this->connection->executeStatement(
            'INSERT INTO worker_deployment_leases (namespace, owner_boot_id, epoch, state, expires_at) VALUES (?, ?, 1, ?, transaction_timestamp() + CAST(? AS interval))',
            [$namespace, $boot, $state, $expiresIn],
        );
    }

    /** @return list<array{int, string}> each row's launch generation and kind */
    private function rows(): array
    {
        return array_map(
            static fn (array $row): array => [(int) $row[0], (string) $row[1]],
            $this->connection->fetchAllNumeric('SELECT launch_generation, holder_kind FROM media_slot_holders ORDER BY launch_generation, holder_kind'),
        );
    }

    /**
     * A session of the user whose execution was admitted and is now in the given outcome. The tiers
     * of one start share its request.
     */
    private function admit(Uuid $user, string $outcome = 'pending', string $tier = '720p', ?string $request = null): TranscodeSession
    {
        $video = $this->videoRow();
        $session = TranscodeSession::create($user, Uuid::generate(), $video, AudioProfile::streamingStereo());
        $request ??= Uuid::generate()->toString();
        $this->connection->executeStatement(
            'INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, status, reference_count, output_directory, owner_user_id, request_id, created_at, updated_at)'
            . " VALUES (:job, :public, :video, :tier, 'in_progress', 1, '/fixture/slots', :user, :request, clock_timestamp(), clock_timestamp())",
            ['job' => $session->getJobId()->toString(), 'public' => new PublicId()->toString(), 'video' => $video->toString(), 'tier' => $tier, 'user' => $user->toString(), 'request' => $request],
        );
        $this->sessionRow($session, $user);
        $this->connection->transactional(fn (): mixed => $this->runtime->admit($session->getJobId(), $session->getId(), $request, new DesiredTranscodeState(AudioProfile::streamingStereo())));
        $this->connection->executeStatement('UPDATE transcode_runtime_state SET outcome = ? WHERE job_id = ?', [$outcome, $session->getJobId()->toString()]);

        return $session;
    }

    /** A new session of the user that takes over the job of a refused admission, as a start does. */
    private function readmit(TranscodeSession $refused, Uuid $user): TranscodeSession
    {
        $session = TranscodeSession::create($user, $refused->getJobId(), $refused->getVideoId(), AudioProfile::streamingStereo());
        $this->sessionRow($session, $user);
        $this->connection->transactional(fn (): mixed => $this->runtime->admit($session->getJobId(), $session->getId(), Uuid::generate()->toString(), new DesiredTranscodeState(AudioProfile::streamingStereo())));
        self::assertSame($session->getId()->toString(), $this->connection->fetchOne('SELECT session_id FROM transcode_runtime_state WHERE job_id = ?', [$session->getJobId()->toString()]));

        return $session;
    }

    /** The worker's child claims the session's execution and accepts it. */
    private function accept(TranscodeSession $session): void
    {
        $claim = $this->runtime->claim($session->getJobId(), $this->worker);
        self::assertNotNull($claim);
        self::assertTrue($this->runtime->observe($claim, 'accepted'));
    }

    private function videoRow(): Uuid
    {
        $video = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO videos (id, public_id, path, hash, width, height, created_at, updated_at)'
            . " VALUES (:id, :public, '/media/slots.mkv', :hash, 1280, 720, clock_timestamp(), clock_timestamp())",
            ['id' => $video->toString(), 'public' => new PublicId()->toString(), 'hash' => random_bytes(16) |> bin2hex(...)],
        );

        return $video;
    }

    private function sessionRow(TranscodeSession $session, Uuid $user): void
    {
        $this->connection->executeStatement(
            'INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, state, created_at, updated_at)'
            . " VALUES (:session, :public, :user, :job, :video, 'active', clock_timestamp(), clock_timestamp() - interval '2 hours')",
            ['session' => $session->getId()->toString(), 'public' => $session->getPublicId()->toString(), 'user' => $user->toString(), 'job' => $session->getJobId()->toString(), 'video' => $session->getVideoId()->toString()],
        );
    }

    /**
     * An open disc menu session of the member, its runtime under a live lease. A menu shows and
     * holds a slot by today's rule; content without a pop-up gave its slot back.
     */
    private function discMenu(Uuid $member, string $status): Uuid
    {
        $menu = Uuid::generate();
        $video = $this->videoRow();
        $this->connection->executeStatement(
            'INSERT INTO disc_menu_sessions (id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs, last_input_sequence, forwarded_input_sequence,'
            . ' claim_token, lease_expires_at, client_read_at, idle_since, created_at, updated_at)'
            . " VALUES (:id, :member, :client, :video, :public, :status, 0, '{}', '[]', 0, 0, 'menu-claim', transaction_timestamp() + interval '30 seconds',"
            . " clock_timestamp(), clock_timestamp() - interval '2 hours', clock_timestamp(), clock_timestamp())",
            ['id' => $menu->toString(), 'member' => $member->toString(), 'client' => Uuid::v7()->toString(), 'video' => $video->toString(), 'public' => new PublicId()->toString(), 'status' => $status],
        );

        return $menu;
    }

    private function store(DeploymentProfile $profile): TranscodeSessionShareStore
    {
        return new TranscodeSessionShareStore($this->connection, $profile);
    }

    private function share(DeploymentProfile $profile, int $sessionsPerUser = 0): TranscodeSessionShare
    {
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturn($sessionsPerUser);

        return new TranscodeSessionShare(
            $this->store($profile),
            $this->runtime,
            self::transaction($this->connection),
            $settings,
            $profile,
            new NativeClock(),
        );
    }

    /**
     * Waits out the admission deadline of a start no media worker accepts in time, and returns the
     * stage its 503 names.
     *
     * @param (\Closure(): void)|null $onLastPoll runs in the start's last wait, after its last poll
     */
    private function stage(DeploymentProfile $profile, TranscodeSession $tier, ?TranscodeSession $other = null, ?\Closure $onLastPoll = null): ?PreparationStage
    {
        $sleeps = 0;
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(static function () use (&$sleeps, $onLastPoll): void {
            if (++$sleeps === 50) {
                $onLastPoll?->__invoke();
            }
        });
        $tiers = $other === null ? [$tier] : [$tier, $other];
        try {
            new TranscodeStartupWait($this->runtime, $sleeper, $this->share($profile))->await($tiers, $this->requestOf($tier));
        } catch (TranscodeStartupUnavailableException $refusal) {
            return $refusal->preparationStage;
        }
        self::fail('No media worker accepted the start in time.');
    }

    /** @return list<bool> whether each of the user's held sessions holds a slot */
    private function slotHolding(TranscodeSessionShareStore $store, Uuid $user): array
    {
        return array_map(static fn (HeldTranscodeSession $held): bool => $held->holdsSlot, $store->heldBy($user));
    }

    private function requestOf(TranscodeSession $session): string
    {
        return (string) $this->connection->fetchOne('SELECT request_id FROM transcode_runtime_state WHERE job_id = ?', [$session->getJobId()->toString()]);
    }

    private function outcomeOf(TranscodeSession $session): string
    {
        return (string) $this->connection->fetchOne('SELECT outcome FROM transcode_runtime_state WHERE job_id = ?', [$session->getJobId()->toString()]);
    }

    private static function transaction(Connection $connection): TransactionPortInterface
    {
        return new readonly class ($connection) implements TransactionPortInterface {
            public function __construct(private Connection $connection)
            {
            }

            public function run(callable $operation): mixed
            {
                return $this->connection->transactional(static fn (): mixed => $operation());
            }
        };
    }
}
