<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\Service;

use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeControlResult;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Service\StaleTranscodeSessionExpiry;
use App\Transcode\Application\Service\TranscodeSessionControl;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\Model\TranscodeSessionState;
use App\Transcode\Domain\Repository\TranscodeSessionRepositoryInterface;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SessionPriority;
use App\Transcode\Domain\ValueObject\SessionState;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

final class StaleTranscodeSessionExpiryTest extends TestCase
{
    private const string NOW = '2026-11-10 12:00:00+00';

    private TranscodeJob $job;
    /** @var list<TranscodeSession> */
    private array $listed = [];
    /** @var array<string, TranscodeSession> */
    private array $current = [];
    private ?TranscodeRuntimeSnapshot $runtime = null;
    /** @var list<array{session: string, status: ?string, seek: bool}> */
    private array $controls = [];
    /** @var list<string> */
    private array $locks = [];
    private int $savedSessions = 0;
    private int $savedJobs = 0;
    private StaleTranscodeSessionExpiry $expiry;
    /** @var list<array{string, array<string, mixed>}> */
    private array $errors = [];
    /** @var list<string> Sessions whose save fails */
    private array $failing = [];
    /** @var list<string> Client identities whose playback destination has gone */
    private array $goneClients = [];
    /** @var list<string> Client identities that have no playback destination */
    private array $unregisteredClients = [];
    /** @var list<array{string, string, int}> Each presence question: owner, client and absence */
    private array $presenceQuestions = [];
    /** After this many presence questions a gone client counts as present again. */
    private ?int $clientReturnsAfter = null;
    private bool $presenceFails = false;

    protected function setUp(): void
    {
        $this->job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), '/fixture/video/job', Uuid::generate(), requestId: Uuid::generate()->toString());
        $this->job->attachSession();
        $this->job->markInProgress();
        $sessions = $this->createStub(TranscodeSessionPortInterface::class);
        $sessions->method('findActive')->willReturnCallback(fn (): array => $this->listed);
        $repository = $this->createStub(TranscodeSessionRepositoryInterface::class);
        $repository->method('findByUuid')->willReturnCallback(fn (Uuid $id): ?TranscodeSession => $this->current[$id->toString()] ?? null);
        $repository->method('save')->willReturnCallback(function (TranscodeSession $session): void {
            if (in_array($session->getId()->toString(), $this->failing, true)) {
                throw new \RuntimeException('The session could not be saved.');
            }
            ++$this->savedSessions;
        });
        $jobs = $this->createStub(TranscodeJobPortInterface::class);
        $jobs->method('findByUuid')->willReturnCallback(fn (): TranscodeJob => $this->job);
        $jobs->method('requestIds')->willReturnCallback(fn (array $ids): array => array_fill_keys(
            array_map(static fn (Uuid $id): string => $id->toString(), $ids),
            $this->job->getRequestId(),
        ));
        $jobs->method('save')->willReturnCallback(function (): void { ++$this->savedJobs; });
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $ownership->method('lockAdmission')->willReturnCallback(function (): void { $this->locks[] = 'admission'; });
        $ownership->method('lockSession')->willReturnCallback(function (): void { $this->locks[] = 'session'; });
        $ownership->method('find')->willReturnCallback(fn (): ?TranscodeRuntimeSnapshot => $this->runtime);
        $ownership->method('findGroup')->willReturnCallback(fn (): array => $this->runtime === null ? [] : [$this->runtime->jobId->toString() => $this->runtime]);
        $ownership->method('control')->willReturnCallback(function (Uuid $jobId, Uuid $sessionId, string $requestId, ?string $status = null, ?AudioProfile $audioProfile = null, ?float $position = null, ?int $segmentIndex = null, bool $seek = true): TranscodeControlResult {
            self::assertSame(['admission', 'session'], $this->locks, 'The execution is cancelled under the admission and session locks.');
            self::assertSame($requestId, Uuid::fromString($requestId)->toString());
            self::assertNull($position);
            $this->controls[] = ['session' => $sessionId->toString(), 'status' => $status, 'seek' => $seek];
            return new TranscodeControlResult($this->runtime ?? throw new \LogicException('No runtime.'), true);
        });
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
            $this->errors[] = [(string) $message, $context];
        });
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $control = new TranscodeSessionControl($repository, $ownership, $jobs, $transaction);
        $clients = $this->createStub(PlaybackClientPresenceInterface::class);
        $clients->method('gone')->willReturnCallback(function (array $asked, int $absentSeconds): array {
            if ($this->presenceFails) {
                throw new \RuntimeException('The playback destinations could not be read.');
            }
            $gone = [];
            foreach ($asked as $key => [$owner, $client]) {
                $this->presenceQuestions[] = [$owner->toString(), $client, $absentSeconds];
                $returned = $this->clientReturnsAfter !== null && count($this->presenceQuestions) > $this->clientReturnsAfter;
                if (!$returned && in_array($client, $this->goneClients, true)) {
                    $gone[$key] = true;
                }
            }

            return $gone;
        });
        $clients->method('unregistered')->willReturnCallback(function (array $asked): array {
            if ($this->presenceFails) {
                throw new \RuntimeException('The playback destinations could not be read.');
            }
            $unregistered = [];
            foreach ($asked as $key => [$owner, $client]) {
                if (in_array($client, $this->unregisteredClients, true)) {
                    $unregistered[$key] = true;
                }
            }

            return $unregistered;
        });
        $this->expiry = new StaleTranscodeSessionExpiry($sessions, $control, new MockClock(new DateTimeImmutable(self::NOW)), $logger, $jobs, $clients);
    }

    public function testAbandonedSessionCancelsItsHeldExecutionAndReleasesItsJob(): void
    {
        // The client left a day ago; the worker still holds the execution at the
        // lead throttle with a live lease.
        $session = $this->session(SessionState::Active, '-24 hours -1 second');
        $this->runtime = $this->runtimeFor($session, 'ready', live: true);

        self::assertSame(1, $this->expiry->expire());

        self::assertSame([['session' => $session->getId()->toString(), 'status' => 'cancelled', 'seek' => false]], $this->controls);
        self::assertSame(SessionState::Cancelled, $session->getSessionState());
        // Released, not cancelled: an in-progress job without a session is what cleanup removes.
        self::assertSame(0, $this->job->getReferenceCount());
        self::assertSame('in_progress', $this->job->getStatus()->value);
        self::assertSame([1, 1], [$this->savedSessions, $this->savedJobs]);
    }

    /** @return iterable<string, array{SessionState, string}> */
    public static function sessionsInsideTheBound(): iterable
    {
        yield 'a paused player that renewed its stream URL an hour ago' => [SessionState::Paused, '-1 hour'];
        yield 'a paused player just inside the bound' => [SessionState::Paused, '-23 hours -59 minutes'];
        yield 'a playing session that just reported' => [SessionState::Active, '-5 seconds'];
    }

    #[DataProvider('sessionsInsideTheBound')]
    public function testSessionInsideTheBoundKeepsItsExecutionAndJob(SessionState $state, string $touched): void
    {
        $session = $this->session($state, $touched);
        $this->runtime = $this->runtimeFor($session, 'ready', live: true);

        self::assertSame(0, $this->expiry->expire());

        self::assertSame([], $this->controls);
        self::assertSame($state, $session->getSessionState());
        self::assertSame(1, $this->job->getReferenceCount());
        self::assertSame([0, 0], [$this->savedSessions, $this->savedJobs]);
    }

    public function testClientThatSignsBeforeTheLockKeepsItsSession(): void
    {
        $listed = $this->session(SessionState::Paused, '-25 hours');
        // The same session, read again under the lock after its client signed.
        $this->current[$listed->getId()->toString()] = $this->reconstitute($listed, SessionState::Paused, '-1 second');
        $this->runtime = $this->runtimeFor($listed, 'ready', live: true);

        self::assertSame(0, $this->expiry->expire());

        self::assertSame(['admission', 'session'], $this->locks);
        self::assertSame([], $this->controls);
        self::assertSame(1, $this->job->getReferenceCount());
    }

    public function testASessionWhoseTabHasGoneEndsAlthoughItReportedRecently(): void
    {
        // The tab closed or crashed a few minutes after it last signed its stream.
        $session = $this->session(SessionState::Active, '-3 minutes');
        $this->runtime = $this->runtimeFor($session, 'ready', live: true);
        $this->goneClients[] = $this->job->getRequestId();

        self::assertSame(1, $this->expiry->expire());

        self::assertSame([['session' => $session->getId()->toString(), 'status' => 'cancelled', 'seek' => false]], $this->controls);
        self::assertSame(SessionState::Cancelled, $session->getSessionState());
        self::assertSame(0, $this->job->getReferenceCount());
        self::assertSame(
            [$session->getUserId()->toString(), $this->job->getRequestId(), StaleTranscodeSessionExpiry::ABSENT_CLIENT_SECONDS],
            $this->presenceQuestions[0],
        );
    }

    public function testASessionWhoseTabRegisteredAgainBeforeTheLockKeepsItsExecution(): void
    {
        $session = $this->session(SessionState::Active, '-3 minutes');
        $this->runtime = $this->runtimeFor($session, 'ready', live: true);
        $this->goneClients[] = $this->job->getRequestId();
        // The page reloaded and registered again between the listing and the lock.
        $this->clientReturnsAfter = 1;

        self::assertSame(0, $this->expiry->expire());

        self::assertCount(2, $this->presenceQuestions, 'The client is asked again under the lock.');
        self::assertSame(['admission', 'session'], $this->locks);
        self::assertSame([], $this->controls);
        self::assertSame(SessionState::Active, $session->getSessionState());
        self::assertSame(1, $this->job->getReferenceCount());
    }

    public function testASessionWithoutAPlaybackDestinationKeepsItsExecutionWhileItsSignedStreamRenews(): void
    {
        // A loaded native client has no playback destination registration; its refreshing sign is its sign of life.
        $session = $this->session(SessionState::Active, '-1 minute');
        $this->runtime = $this->runtimeFor($session, 'ready', live: true);
        $this->unregisteredClients[] = $this->job->getRequestId();

        self::assertSame(0, $this->expiry->expire());

        self::assertSame([], $this->controls);
        self::assertSame(SessionState::Active, $session->getSessionState());
        self::assertCount(1, $this->presenceQuestions);
    }

    public function testASessionWithoutAPlaybackDestinationExpiresAfterItsSignedStreamStopsRenewing(): void
    {
        $session = $this->session(SessionState::Active, '-3 minutes');
        $this->runtime = $this->runtimeFor($session, 'ready', live: true);
        $this->unregisteredClients[] = $this->job->getRequestId();

        self::assertSame(1, $this->expiry->expire());

        self::assertSame(
            [['session' => $session->getId()->toString(), 'status' => 'cancelled', 'seek' => false]],
            $this->controls,
        );
        self::assertSame(SessionState::Cancelled, $session->getSessionState());
        self::assertSame(0, $this->job->getReferenceCount());
    }

    public function testAFinishedPresentationOfATabThatHasGoneKeepsItsSession(): void
    {
        $session = $this->session(SessionState::Active, '-3 minutes');
        $this->runtime = $this->runtimeFor($session, 'complete', live: false);
        $this->goneClients[] = $this->job->getRequestId();

        self::assertSame(0, $this->expiry->expire());

        self::assertSame([], $this->controls);
        self::assertSame([], $this->locks, 'A finished presentation is neither asked about nor locked.');
        self::assertSame([], $this->presenceQuestions);
        self::assertSame(SessionState::Active, $session->getSessionState());
    }

    public function testAFinishedPresentationInsideTheBoundKeepsItsSessionForResume(): void
    {
        $session = $this->session(SessionState::Active, '-23 hours -59 minutes');
        $this->runtime = $this->runtimeFor($session, 'complete', live: false);

        self::assertSame(0, $this->expiry->expire());

        self::assertSame([], $this->controls);
        self::assertSame([], $this->locks, 'A finished presentation inside the bound is neither locked nor asked about.');
        self::assertSame([], $this->presenceQuestions);
        self::assertSame(SessionState::Active, $session->getSessionState());
        self::assertSame(1, $this->job->getReferenceCount());
    }

    /** @return iterable<string, array{SessionState, string}> */
    public static function finishedPresentationsPastTheBound(): iterable
    {
        yield 'a player that left a day ago' => [SessionState::Active, '-24 hours -1 second'];
        yield 'a paused player that stopped signing days ago' => [SessionState::Paused, '-3 days'];
    }

    #[DataProvider('finishedPresentationsPastTheBound')]
    public function testAFinishedPresentationPastTheBoundEndsAndReleasesItsCompletedJob(SessionState $state, string $touched): void
    {
        $this->job->markCompleted();
        $session = $this->session($state, $touched);
        $this->runtime = $this->runtimeFor($session, 'complete', live: false);

        self::assertSame(1, $this->expiry->expire());

        self::assertSame([], $this->controls, 'A finished execution is left complete.');
        self::assertSame([], $this->presenceQuestions, 'The idle rule alone ends it.');
        self::assertSame(SessionState::Cancelled, $session->getSessionState());
        self::assertSame(0, $this->job->getReferenceCount());
        self::assertSame('completed', $this->job->getStatus()->value, 'The completed job stays for the cache sweep.');
        self::assertSame([1, 1], [$this->savedSessions, $this->savedJobs]);
    }

    public function testAFinishedPresentationWhoseClientSignedBeforeTheLockKeepsItsSession(): void
    {
        $listed = $this->session(SessionState::Paused, '-25 hours');
        // The same session, read again under the lock after its player renewed its stream URL.
        $this->current[$listed->getId()->toString()] = $this->reconstitute($listed, SessionState::Paused, '-1 second');
        $this->runtime = $this->runtimeFor($listed, 'complete', live: false);

        self::assertSame(0, $this->expiry->expire());

        self::assertSame(['admission', 'session'], $this->locks);
        self::assertSame([], $this->controls);
        self::assertSame([], $this->presenceQuestions);
        self::assertSame(1, $this->job->getReferenceCount());
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function executionsNoWorkerActsOn(): iterable
    {
        yield 'a refused execution' => ['refused', true];
        yield 'a failed execution' => ['failed', true];
        yield 'an execution another session took over' => ['ready', false];
        yield 'a finished execution another session took over' => ['complete', false];
        yield 'no execution at all' => [null, true];
    }

    #[DataProvider('executionsNoWorkerActsOn')]
    public function testAbandonedSessionWithoutARunnableExecutionOfItsOwnOnlyReleasesItsJob(?string $outcome, bool $owned): void
    {
        $session = $this->session(SessionState::Active, '-2 days');
        $other = TranscodeSession::create($session->getUserId(), $this->job->getId(), $session->getVideoId(), AudioProfile::streamingStereo());
        $this->runtime = $outcome === null ? null : $this->runtimeFor($owned ? $session : $other, $outcome, live: false);

        self::assertSame(1, $this->expiry->expire());

        self::assertSame([], $this->controls, 'Only an execution this session owns and a worker still acts on is cancelled.');
        self::assertSame(SessionState::Cancelled, $session->getSessionState());
        self::assertSame(0, $this->job->getReferenceCount());
    }

    public function testIdleSessionsStillExpireWhenTheClientsCannotBeRead(): void
    {
        $idle = $this->session(SessionState::Active, '-2 days');
        $recent = $this->session(SessionState::Active, '-3 minutes');
        $this->goneClients[] = $this->job->getRequestId();
        $this->presenceFails = true;

        self::assertSame(1, $this->expiry->expire());

        self::assertSame(SessionState::Cancelled, $idle->getSessionState());
        self::assertSame(SessionState::Active, $recent->getSessionState());
        self::assertCount(1, $this->errors);
    }

    public function testSessionThatCannotExpireDoesNotKeepTheOthersFromExpiring(): void
    {
        $broken = $this->session(SessionState::Active, '-3 days');
        $abandoned = $this->session(SessionState::Active, '-2 days');
        $this->failing[] = $broken->getId()->toString();

        self::assertSame(1, $this->expiry->expire());

        self::assertSame(SessionState::Cancelled, $abandoned->getSessionState());
        self::assertCount(1, $this->errors);
        self::assertSame($broken->getId()->toString(), $this->errors[0][1]['session']);
    }

    /** @return iterable<string, array{?SessionState}> */
    public static function sessionsGoneUnderTheLock(): iterable
    {
        yield 'a session another request already cancelled' => [SessionState::Cancelled];
        yield 'a session that completed' => [SessionState::Completed];
        yield 'a session that no longer exists' => [null];
    }

    #[DataProvider('sessionsGoneUnderTheLock')]
    public function testSessionThatEndedBeforeTheLockIsLeftAlone(?SessionState $state): void
    {
        $listed = $this->session(SessionState::Active, '-2 days');
        if ($state === null) {
            unset($this->current[$listed->getId()->toString()]);
        } else {
            $this->current[$listed->getId()->toString()] = $this->reconstitute($listed, $state, '-2 days');
        }
        $this->runtime = $this->runtimeFor($listed, 'ready', live: true);

        self::assertSame(0, $this->expiry->expire());

        self::assertSame([], $this->controls);
        self::assertSame(1, $this->job->getReferenceCount());
        self::assertSame([0, 0], [$this->savedSessions, $this->savedJobs]);
    }

    private function session(SessionState $state, string $touched): TranscodeSession
    {
        $template = TranscodeSession::create(Uuid::generate(), $this->job->getId(), $this->job->getVideoId(), AudioProfile::streamingStereo());
        $session = $this->reconstitute($template, $state, $touched);
        $this->listed[] = $session;
        $this->current[$session->getId()->toString()] = $session;

        return $session;
    }

    private function reconstitute(TranscodeSession $source, SessionState $state, string $touched): TranscodeSession
    {
        $at = new DateTimeImmutable(self::NOW)->modify($touched);

        return TranscodeSession::reconstitute(new TranscodeSessionState(
            id: $source->getId(),
            publicId: new PublicId(),
            userId: $source->getUserId(),
            jobId: $source->getJobId(),
            videoId: $source->getVideoId(),
            state: $state,
            priority: SessionPriority::Normal,
            audioProfile: AudioProfile::streamingStereo(),
            currentSegmentIndex: 0,
            wallClockOffset: 118.86,
            metrics: [],
            createdAt: $at,
            updatedAt: $at,
        ));
    }

    private function runtimeFor(TranscodeSession $session, string $outcome, bool $live): TranscodeRuntimeSnapshot
    {
        return new TranscodeRuntimeSnapshot($this->job->getId(), $session->getId(), $this->job->getRequestId(),
            new DesiredTranscodeState(AudioProfile::streamingStereo(), position: 118.86), 5, 5, 5, $outcome, '/fixture/video/job/generation-5', null, $live);
    }
}
