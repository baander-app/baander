<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Scheduler\Application\DTO\SchedulerOccurrenceDispatchClaim;
use App\Scheduler\Application\Port\SchedulerOccurrenceDispatchStoreInterface;
use App\Scheduler\Application\Port\SchedulerOccurrenceMaterializerInterface;
use App\Scheduler\Application\Port\SchedulerOccurrencePublisherInterface;
use App\Scheduler\Application\Port\SchedulerRecoveryScheduleStoreInterface;
use App\Scheduler\Application\Port\SchedulerWorkerAuthorityInterface;
use App\Scheduler\Application\Service\SchedulerOccurrenceRelay;
use App\Scheduler\Application\Service\SchedulerRecoveryPoller;
use App\Scheduler\Infrastructure\Process\SchedulerWorkerRunner;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Event\OutboxRelayLoop;
use App\Shared\Infrastructure\Worker\CooperativeLoop;
use App\Shared\Infrastructure\Worker\CooperativeLoopHost;
use App\Shared\Infrastructure\Worker\DescendantOwningLoop;
use App\Tests\Fixtures\Shared\OutboxRelayPassFixture;
use App\Tests\Unit\Transcode\Infrastructure\Worker\InMemoryMediaSlotRecord;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Infrastructure\Worker\MediaWorkerAuthorityInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The control-loops host over the real outbox relay, scheduler and media loops, with stubbed
 * storage and real media child processes. Durations are wall-clock seconds unless a test drives
 * a virtual clock.
 */
final class CooperativeLoopHostTest extends TestCase
{
    use OutboxRelayPassFixture;

    /**
     * Slack over the 50 ms reaping cadence for process scheduling on a shared test host: a
     * child's last write and its exit, the parent's wake-up, and timer granularity. The median
     * of a run's measurements stays within the cadence and this slack.
     */
    private const float SCHEDULING_SLACK_SECONDS = 0.025;

    /**
     * Bound on any single wall-clock measurement. Preemption on a loaded runner, or coverage
     * instrumentation, can stretch one step or one wake-up well past the cadence; a loop that held
     * the process instead of stepping would starve media far longer, since the outbox relay
     * always has a backlog here.
     */
    private const float STALL_SECONDS = 0.5;

    private string $directory;

    /** @var list<float> when media asked for pending jobs after its readiness check */
    private array $pendingAt = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-loop-host-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testTheHostReapsAFinishedMediaChildWithinItsCadenceWhileTheOutboxRelayAndSchedulerHaveWork(): void
    {
        $children = 6;
        $timings = $this->runBusyHost($children);

        // A freed slot makes media's next pending query immediate, so the query that follows a
        // child's exit runs in the step that reaped it.
        $latencies = [];
        foreach ($this->exitTimes() as $index => $exitedAt) {
            if (isset($this->pendingAt[$index + 1])) {
                $latencies[] = $this->pendingAt[$index + 1] - $exitedAt;
            }
        }
        self::assertGreaterThanOrEqual($children, count($latencies));
        $bound = MediaWorkerRunner::REAP_INTERVAL_SECONDS + self::SCHEDULING_SLACK_SECONDS;
        $reported = 'Reap latencies in seconds: ' . json_encode($latencies);
        self::assertLessThanOrEqual($bound, self::median($latencies), $reported);
        self::assertLessThan(self::STALL_SECONDS, max($latencies), $reported);
        $gaps = self::gaps(array_column($timings['media'], 0));
        self::assertLessThanOrEqual($bound, self::median($gaps), 'Media steps keep their cadence while the other loops are busy.');
        self::assertLessThan(self::STALL_SECONDS, max($gaps), 'No loop starves media.');
        self::assertGreaterThan(count($timings['media']), count($timings['outbox-relay']), 'The outbox relay had a backlog throughout.');
        self::assertGreaterThanOrEqual(2, count($timings['scheduler']));
    }

    public function testEveryLoopsStepReturnsWithinTheMediaCadenceOnTheFixtures(): void
    {
        $timings = $this->runBusyHost(3);

        foreach ($timings as $name => $steps) {
            $durations = array_map(static fn (array $step): float => $step[1] - $step[0], $steps);
            self::assertNotEmpty($durations);
            $reported = sprintf('The %s steps took %.1f ms at the median and %.1f ms at the longest over %d steps.',
                $name, self::median($durations) * 1000, max($durations) * 1000, count($durations));
            self::assertLessThan(MediaWorkerRunner::REAP_INTERVAL_SECONDS, self::median($durations), $reported);
            self::assertLessThan(self::STALL_SECONDS, max($durations), $reported);
        }
    }

    public function testTheHostStepsTheSchedulerAtItsOneSecondCadenceWhileTheOutboxRelayHasABacklog(): void
    {
        $now = 0.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        // Each statement of an outbox relay pass takes 4 ms: four per pass, 16 ms a pass.
        $relay = new OutboxRelayLoop($this->outboxRelayPass(static fn (): bool => true, static function () use (&$now): void {
            $now += 0.004;
        }), $clock);
        $recoveries = [];
        $schedules = $this->createStub(SchedulerRecoveryScheduleStoreInterface::class);
        $schedules->method('claimPendingJobs')->willReturnCallback(static function () use (&$now, &$recoveries): array {
            $recoveries[] = $now;
            $now += 0.002;
            return [];
        });
        $scheduler = $this->scheduler($schedules, $this->createStub(SchedulerOccurrenceDispatchStoreInterface::class), clock: $clock);
        $media = new class ($clock) implements CooperativeLoop {
            /** @var list<float> */
            public array $steps = [];

            public function __construct(private readonly Closure $clock)
            {
            }

            public function step(Closure $stopRequested): float
            {
                $this->steps[] = ($this->clock)();

                return ($this->clock)() + MediaWorkerRunner::REAP_INTERVAL_SECONDS;
            }
        };
        $host = new CooperativeLoopHost(
            ['media' => $media, 'scheduler' => $scheduler, 'outbox-relay' => $relay],
            PHP_INT_MAX,
            clock: $clock,
            wait: static function (float $seconds) use (&$now): void {
                $now += $seconds;
            },
            heapBytes: static fn (): int => 0,
        );

        $host->run(static function () use (&$now): bool {
            return $now >= 3.5;
        });

        self::assertCount(4, $recoveries);
        foreach (self::gaps($recoveries) as $gap) {
            // One second after the previous pass completed, plus at most one outbox relay pass in progress.
            self::assertGreaterThanOrEqual(1.002 - 1e-9, $gap);
            self::assertLessThanOrEqual(1.002 + 0.016 + 1e-9, $gap);
        }
        self::assertLessThanOrEqual(MediaWorkerRunner::REAP_INTERVAL_SECONDS + 0.016 + 0.002 + 1e-9, max(self::gaps($media->steps)));
    }

    public function testAStopSignalDuringAnOutboxRelayPassEndsTheHostAfterThatPassAndDrainsMedia(): void
    {
        $media = $this->media("sleep(30);\n");
        $signalled = false;
        $afterSignal = [];
        $deliveryFetchesAfterSignal = 0;
        $relay = new OutboxRelayLoop($this->outboxRelayPass(
            fn (): bool => is_file($this->directory . '/launches'),
            function (string $sql) use (&$signalled, &$afterSignal, &$deliveryFetchesAfterSignal): void {
                $deliveryFetch = str_contains($sql, 'domain_event_outbox_delivery AS delivery');
                if ($signalled) {
                    $afterSignal[] = $sql;
                    $deliveryFetchesAfterSignal += $deliveryFetch ? 1 : 0;
                } elseif ($deliveryFetch && is_file($this->directory . '/launches')) {
                    $signalled = true;
                    self::signalSelf(SIGTERM);
                }
            },
        ));
        $startedAt = hrtime(true) / 1e9;

        new CooperativeLoopHost(['media' => $media, 'outbox-relay' => $relay], PHP_INT_MAX)->runUntilSignalled();

        self::assertTrue($signalled);
        self::assertLessThan(35.0, hrtime(true) / 1e9 - $startedAt, 'The process ends within the supervisor drain deadline.');
        self::assertSame(0, $deliveryFetchesAfterSignal, 'No outbox relay pass starts after the stop signal.');
        self::assertNotEmpty(array_filter($afterSignal, static fn (string $sql): bool => str_contains($sql, 'SET relayed_at')), 'The pass in progress finished.');
        self::assertFalse($media->holdsDescendants(), 'Stopping drains the running media child.');
        self::assertDirectoryDoesNotExist('/proc/' . $this->childPid());
    }

    public function testAHeapRecycleClosesMediaAdmissionWaitsForTheRunningJobAndReturns(): void
    {
        $media = $this->media(<<<'PHP'
            while (!is_file(__DIR__ . '/release')) {
                usleep(10000);
            }
            file_put_contents(__DIR__ . '/finished', 'finished');
            PHP);
        $launched = fn (): bool => is_file($this->directory . '/launches');
        $recycle = new class {
            /** @var list<string> */
            public array $reasons = [];
            public ?float $since = null;
            public int $outboxPassesWhileWaiting = 0;
            public ?int $pendingQueries = null;
        };
        $relay = $this->observed(
            new OutboxRelayLoop($this->outboxRelayPass(static fn (): bool => true)),
            function () use ($recycle): void {
                if ($recycle->since === null) {
                    return;
                }
                ++$recycle->outboxPassesWhileWaiting;
                if (hrtime(true) / 1e9 - $recycle->since >= 0.3) {
                    touch($this->directory . '/release');
                }
            },
        );
        $host = new CooperativeLoopHost(
            ['media' => $media, 'outbox-relay' => $relay],
            1024,
            onRecycle: static function (string $reason) use ($recycle): void {
                $recycle->reasons[] = $reason;
                $recycle->since = hrtime(true) / 1e9;
            },
            heapBytes: static fn (): int => $launched() ? 1024 : 0,
        );
        $deadline = hrtime(true) / 1e9 + 10;

        $host->run(function () use ($deadline, $recycle): bool {
            if ($recycle->since !== null) {
                $recycle->pendingQueries ??= count($this->pendingAt);
            }
            return hrtime(true) / 1e9 >= $deadline;
        });

        self::assertSame(['heap'], $recycle->reasons);
        self::assertLessThan($deadline, hrtime(true) / 1e9, 'The host returned on its own, not at the test deadline.');
        self::assertFileExists($this->directory . '/finished', 'The running job finished instead of being stopped.');
        self::assertCount(1, file($this->directory . '/launches') ?: [], 'No media job is admitted after the recycle began.');
        self::assertSame($recycle->pendingQueries, count($this->pendingAt), 'Media asks for no pending job after the recycle began.');
        self::assertGreaterThan(0, $recycle->outboxPassesWhileWaiting, 'The other loops keep stepping while media drains.');
        self::assertFalse($media->holdsDescendants());
        self::assertDirectoryDoesNotExist('/proc/' . $this->childPid(), 'The child was reaped before the host returned.');
    }

    public function testAStopDuringAHeapRecyclesWaitDrainsTheRemainingMediaChildren(): void
    {
        $media = $this->media("sleep(30);\n");
        $recycle = new class {
            /** @var list<string> */
            public array $reasons = [];
            public ?float $since = null;
        };
        $host = new CooperativeLoopHost(
            ['media' => $media],
            1024,
            onRecycle: static function (string $reason) use ($recycle): void {
                $recycle->reasons[] = $reason;
                $recycle->since = hrtime(true) / 1e9;
            },
            heapBytes: fn (): int => is_file($this->directory . '/launches') ? 1024 : 0,
        );
        $startedAt = hrtime(true) / 1e9;

        $host->run(static fn (): bool => $recycle->since !== null && hrtime(true) / 1e9 - $recycle->since >= 0.2);

        self::assertSame(['heap'], $recycle->reasons);
        self::assertLessThan(10.0, hrtime(true) / 1e9 - $startedAt, 'The stop ended the wait instead of the child finishing.');
        self::assertFalse($media->holdsDescendants());
        self::assertDirectoryDoesNotExist('/proc/' . $this->childPid(), 'Stopping drained the child the recycle was waiting for.');
    }

    public function testALifetimeRecycleKeepsAdmittingMediaJobsAndReturnsOnceMediaFallsIdle(): void
    {
        $recycle = new class {
            /** @var list<string> */
            public array $reasons = [];
            public ?bool $childRunning = null;
        };
        $offered = 0;
        // Two audio slots: one job at the start, a second only once the lifetime recycle has begun.
        $media = $this->media(<<<'PHP'
            while (!is_file(__DIR__ . '/release')) {
                usleep(10000);
            }
            file_put_contents(__DIR__ . '/finished', getmypid() . "\n", FILE_APPEND | LOCK_EX);
            PHP, audioSlots: 2, offers: static function () use (&$offered, $recycle): bool {
            if ($offered >= 2 || ($offered === 1 && $recycle->reasons === [])) {
                return false;
            }
            ++$offered;

            return true;
        });
        // The children run until both have launched.
        $release = $this->ticker(function (): void {
            if (count($this->launches()) >= 2) {
                touch($this->directory . '/release');
            }
        });
        $host = new CooperativeLoopHost(
            ['media' => $media, 'release' => $release],
            PHP_INT_MAX,
            lifetimeSeconds: 0.2,
            onRecycle: static function (string $reason) use ($recycle, $media): void {
                $recycle->reasons[] = $reason;
                $recycle->childRunning = $media->holdsDescendants();
            },
        );
        $deadline = hrtime(true) / 1e9 + 10;

        $host->run(static fn (): bool => hrtime(true) / 1e9 >= $deadline);

        self::assertSame(['lifetime'], $recycle->reasons);
        self::assertTrue($recycle->childRunning, 'The recycle began while a media child ran.');
        self::assertLessThan($deadline, hrtime(true) / 1e9, 'The host returned on its own once media fell idle.');
        $launches = $this->launches();
        self::assertCount(2, $launches, 'Media admitted a job after the lifetime recycle began.');
        self::assertCount(2, file($this->directory . '/finished') ?: [], 'Both jobs ran to completion.');
        self::assertFalse($media->holdsDescendants());
        foreach ($launches as $pid) {
            self::assertDirectoryDoesNotExist('/proc/' . $pid);
        }
    }

    public function testALifetimeRecycleThatReachesTheHeapThresholdClosesAdmissionThen(): void
    {
        $process = new class {
            public float $now = 0.0;
            public int $heap = 0;
            public bool $holding = true;
            /** @var list<float> */
            public array $closedAt = [];
            /** @var list<array{string, float}> */
            public array $reasons = [];
        };
        $media = self::owner(
            static function () use ($process): float {
                // In hour 25 the heap reaches its threshold; in hour 26 the last child exits.
                if ($process->now >= 25 * 3600.0) {
                    $process->heap = 1024;
                }
                if ($process->now >= 26 * 3600.0) {
                    $process->holding = false;
                }

                return $process->now + 3600.0;
            },
            holds: static fn (): bool => $process->holding,
            closeAdmission: static function () use ($process): void {
                $process->closedAt[] = $process->now;
            },
        );
        $host = new CooperativeLoopHost(
            ['media' => $media],
            1024,
            onRecycle: static function (string $reason) use ($process): void {
                $process->reasons[] = [$reason, $process->now];
            },
            clock: static fn (): float => $process->now,
            wait: static function (float $seconds) use ($process): void {
                $process->now += $seconds;
            },
            heapBytes: static fn (): int => $process->heap,
        );

        $host->run(static fn (): bool => false);

        self::assertSame([[CooperativeLoopHost::LIFETIME, 24 * 3600.0], [CooperativeLoopHost::HEAP, 26 * 3600.0]], $process->reasons);
        self::assertSame([26 * 3600.0], $process->closedAt, 'Admission stayed open through the lifetime wait and closed at the heap threshold.');
        self::assertSame(27 * 3600.0, $process->now, 'The host returned at the first point after the last child exited.');
    }

    public function testTheReadyCallbackRunsOnceBeforeTheFirstStep(): void
    {
        $calls = [];
        $loop = self::owner(static function () use (&$calls): float {
            $calls[] = 'step';

            return 0.0;
        });

        new CooperativeLoopHost(['media' => $loop], PHP_INT_MAX, heapBytes: static fn (): int => 0)->run(
            static function () use (&$calls): bool {
                return count($calls) >= 4;
            },
            static function () use (&$calls): void {
                $calls[] = 'ready';
            },
        );

        self::assertSame(['ready', 'step', 'step', 'step'], $calls);
    }

    public function testAStopBeforeReadinessSkipsTheReadyCallbackAndEveryStep(): void
    {
        $steps = 0;
        $drains = 0;
        $loop = self::owner(
            static function () use (&$steps): float {
                ++$steps;

                return 0.0;
            },
            drain: static function () use (&$drains): void {
                ++$drains;
            },
        );

        new CooperativeLoopHost(['media' => $loop], PHP_INT_MAX)->run(static fn (): bool => true, static function (): void {
            self::fail('A process asked to stop before readiness never reports ready.');
        });

        self::assertSame(0, $steps);
        self::assertSame(1, $drains, 'The host drains on every way out.');
    }

    public function testAFailingDrainStillDrainsTheOtherOwnersAndRethrowsTheFirstError(): void
    {
        $first = new \RuntimeException('Media children outlived the drain deadline.');
        $drained = [];
        $owner = static function (string $name, ?\Throwable $error) use (&$drained): DescendantOwningLoop {
            return self::owner(static fn (): float => 0.0, drain: static function () use ($name, $error, &$drained): void {
                $drained[] = $name;
                if ($error !== null) {
                    throw $error;
                }
            });
        };
        $host = new CooperativeLoopHost([
            'media' => $owner('media', $first),
            'second' => $owner('second', new \RuntimeException('A later drain failure.')),
            'third' => $owner('third', null),
        ], PHP_INT_MAX);

        try {
            $host->run(static fn (): bool => true);
            self::fail('A failed drain must end the host with an error.');
        } catch (\RuntimeException $actual) {
            self::assertSame($first, $actual);
        }
        self::assertSame(['media', 'second', 'third'], $drained);
    }

    public function testAFailingStepStaysTheCauseWhenTheDrainAlsoFails(): void
    {
        $error = new \RuntimeException('Scheduler authority lost.');
        $drains = 0;
        $media = self::owner(static fn (): float => 0.0, drain: static function () use (&$drains): void {
            ++$drains;
            throw new \RuntimeException('Media children outlived the drain deadline.');
        });
        $scheduler = new class ($error) implements CooperativeLoop {
            public function __construct(private readonly \RuntimeException $error)
            {
            }

            public function step(Closure $stopRequested): float
            {
                throw $this->error;
            }
        };

        try {
            new CooperativeLoopHost(['media' => $media, 'scheduler' => $scheduler], PHP_INT_MAX)->run(static fn (): bool => false);
            self::fail('A failing step must end the host.');
        } catch (\RuntimeException $actual) {
            self::assertSame($error, $actual);
        }
        self::assertSame(1, $drains);
    }

    public function testTheLifetimeRecycleReturnsAtOnceWhenNoLoopHoldsAChild(): void
    {
        $recycles = [];
        $loop = new class implements CooperativeLoop {
            public int $steps = 0;

            public function step(Closure $stopRequested): float
            {
                ++$this->steps;

                return 0.0;
            }
        };
        $host = new CooperativeLoopHost(
            ['outbox-relay' => $loop],
            PHP_INT_MAX,
            onRecycle: static function (string $reason) use (&$recycles): void {
                $recycles[] = $reason;
            },
            // Each step advances the clock by an hour.
            clock: static fn (): float => $loop->steps * 3600.0,
            heapBytes: static fn (): int => 0,
        );

        $host->run(static fn (): bool => false);

        self::assertSame(['lifetime'], $recycles);
        self::assertSame(24, $loop->steps);
    }

    public function testAFailingStepDrainsTheMediaChildrenAndRethrows(): void
    {
        $media = $this->media("sleep(30);\n");
        $error = new \RuntimeException('Scheduler authority lost.');
        $authority = $this->createStub(SchedulerWorkerAuthorityInterface::class);
        $authority->method('assertActive')->willReturnCallback(function () use ($error): void {
            if (is_file($this->directory . '/launches')) {
                throw $error;
            }
        });
        $scheduler = $this->scheduler(
            $this->createStub(SchedulerRecoveryScheduleStoreInterface::class),
            $this->createStub(SchedulerOccurrenceDispatchStoreInterface::class),
            $authority,
            clock: static fn (): float => hrtime(true) / 1e9,
        );

        try {
            new CooperativeLoopHost(['media' => $media, 'scheduler' => $scheduler], PHP_INT_MAX)->run(static fn (): bool => false);
            self::fail('A failing step must end the host.');
        } catch (\RuntimeException $actual) {
            self::assertSame($error, $actual);
        }
        self::assertFalse($media->holdsDescendants());
        self::assertDirectoryDoesNotExist('/proc/' . $this->childPid());
    }

    public function testASoftHeapThresholdIsThreeQuartersOfThePhpHeap(): void
    {
        self::assertSame(96 * 1024 * 1024, CooperativeLoopHost::softHeapBytes(128));
        self::assertSame(384 * 1024 * 1024, CooperativeLoopHost::softHeapBytes(512));
    }

    /**
     * Runs media, the scheduler and the outbox relay together, each with work waiting, until
     * media has run the given number of short children one after another.
     *
     * @return array<string, list<array{float, float}>> each loop's steps as start and end times
     */
    private function runBusyHost(int $children): array
    {
        // Each child works for 30 to 80 ms, records when it finished and exits.
        $media = $this->media(<<<'PHP'
            usleep(random_int(30000, 80000));
            file_put_contents(__DIR__ . '/exits', hrtime(true) . "\n", FILE_APPEND | LOCK_EX);
            PHP);
        $job = Uuid::v7();
        $schedules = $this->createStub(SchedulerRecoveryScheduleStoreInterface::class);
        $schedules->method('claimPendingJobs')->willReturn([$job]);
        $dispatches = $this->createStub(SchedulerOccurrenceDispatchStoreInterface::class);
        $dispatches->method('claimPending')->willReturn([new SchedulerOccurrenceDispatchClaim(Uuid::v7(), $job)]);
        $dispatches->method('markPublished')->willReturn(true);
        $timings = ['media' => [], 'scheduler' => [], 'outbox-relay' => []];
        $loops = [
            'media' => $this->timed($media, $timings['media']),
            'scheduler' => $this->timed($this->scheduler($schedules, $dispatches, clock: static fn (): float => hrtime(true) / 1e9), $timings['scheduler']),
            'outbox-relay' => $this->timed(new OutboxRelayLoop($this->outboxRelayPass(static fn (): bool => true)), $timings['outbox-relay']),
        ];
        $deadline = hrtime(true) / 1e9 + 20;

        // The scheduler's next pass is due one second after its previous pass ended, so a slow
        // first pass on a loaded host moves the second past any fixed run time; run until it comes.
        new CooperativeLoopHost($loops, PHP_INT_MAX)->run(function () use ($children, $deadline, &$timings): bool {
            $done = count($this->exitTimes()) >= $children && count($this->pendingAt) > $children && count($timings['scheduler']) >= 2;

            return $done || hrtime(true) / 1e9 >= $deadline;
        });

        self::assertLessThan($deadline, hrtime(true) / 1e9, 'The media children or the second scheduler pass did not finish in time.');

        return $timings;
    }

    /**
     * Media over the given audio slots, with a new audio job pending whenever it asks and
     * `$offers` agrees; each child runs the given PHP body after recording its launch and its
     * process ID. Children run PHP without its configuration and extensions, so their start-up
     * and shutdown stay out of the timings.
     *
     * @param Closure():bool|null $offers
     */
    private function media(string $childBody, int $audioSlots = 1, ?Closure $offers = null): MediaWorkerRunner
    {
        $script = $this->directory . '/child.php';
        file_put_contents($script, "<?php\nfile_put_contents(__DIR__ . '/launches', getmypid() . \"\\n\", FILE_APPEND | LOCK_EX);\n" . $childBody);
        $php = $this->directory . '/php';
        file_put_contents($php, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " -n \"\$@\"\n");
        chmod($php, 0700);
        $queries = 0;
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturnCallback(function (int $limit) use (&$queries, $offers): array {
            if ($limit === 1) {
                return [];
            }
            $this->pendingAt[] = hrtime(true) / 1e9;
            if ($offers !== null && !$offers()) {
                return [];
            }
            $input = new AudioRenditionInput('track-' . ++$queries, 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');

            return [new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 0, null, null, null)];
        });
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn([]);
        $media = new MediaWorkerRunner(
            $video,
            $audio,
            $this->createStub(DiscMenuSessionStoreInterface::class), $this->createStub(DownloadWorkSourceInterface::class),
            $this->createStub(PagePictureBatchesInterface::class),
            $this->createStub(MediaWorkerAuthorityInterface::class),
            new InMemoryMediaSlotRecord(),
            new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: $audioSlots),
            $script,
            $php,
        );
        $media->prepare();

        return $media;
    }

    /** @param Closure():float|null $clock */
    private function scheduler(
        SchedulerRecoveryScheduleStoreInterface $schedules,
        SchedulerOccurrenceDispatchStoreInterface $dispatches,
        ?SchedulerWorkerAuthorityInterface $authority = null,
        ?Closure $clock = null,
    ): SchedulerWorkerRunner {
        $materializer = $this->createStub(SchedulerOccurrenceMaterializerInterface::class);
        $materializer->method('materialize')->willReturn(1);

        return new SchedulerWorkerRunner(
            new SchedulerRecoveryPoller($schedules, $materializer),
            new SchedulerOccurrenceRelay($dispatches, $this->createStub(SchedulerOccurrencePublisherInterface::class)),
            $authority ?? $this->createStub(SchedulerWorkerAuthorityInterface::class),
            new NullLogger(),
            $clock,
            static function (): void {
                self::fail('A hosted scheduler never waits; the host sleeps for it.');
            },
        );
    }

    /**
     * The loop, recording each step's start and end.
     *
     * @param list<array{float, float}> $steps
     */
    private function timed(CooperativeLoop $loop, array &$steps): CooperativeLoop
    {
        $record = static function (Closure $step) use (&$steps): float {
            $startedAt = hrtime(true) / 1e9;
            $next = $step();
            $steps[] = [$startedAt, hrtime(true) / 1e9];

            return $next;
        };

        return $loop instanceof DescendantOwningLoop
            ? new class ($loop, $record) implements DescendantOwningLoop {
                public function __construct(private readonly DescendantOwningLoop $loop, private readonly Closure $record)
                {
                }

                public function step(Closure $stopRequested): float
                {
                    return ($this->record)(fn (): float => $this->loop->step($stopRequested));
                }

                public function closeAdmission(): void
                {
                    $this->loop->closeAdmission();
                }

                public function holdsDescendants(): bool
                {
                    return $this->loop->holdsDescendants();
                }

                public function drain(): void
                {
                    $this->loop->drain();
                }
            }
            : $this->observed($loop, static function (): void {}, $record);
    }

    /**
     * @param Closure():void $afterStep
     * @param Closure(Closure():float):float|null $around
     */
    private function observed(CooperativeLoop $loop, Closure $afterStep, ?Closure $around = null): CooperativeLoop
    {
        return new class ($loop, $afterStep, $around) implements CooperativeLoop {
            public function __construct(private readonly CooperativeLoop $loop, private readonly Closure $afterStep, private readonly ?Closure $around)
            {
            }

            public function step(Closure $stopRequested): float
            {
                $step = fn (): float => $this->loop->step($stopRequested);
                $next = $this->around === null ? $step() : ($this->around)($step);
                ($this->afterStep)();

                return $next;
            }
        };
    }

    /**
     * A loop that owns children without launching any: it holds them while `$holds` says so.
     *
     * @param Closure():float $step returns the next due time
     * @param Closure():bool|null $holds
     * @param Closure():void|null $drain
     * @param Closure():void|null $closeAdmission
     */
    private static function owner(Closure $step, ?Closure $holds = null, ?Closure $drain = null, ?Closure $closeAdmission = null): DescendantOwningLoop
    {
        return new class ($step, $holds ?? static fn (): bool => false, $drain ?? static function (): void {}, $closeAdmission ?? static function (): void {}) implements DescendantOwningLoop {
            public function __construct(
                private readonly Closure $step,
                private readonly Closure $holds,
                private readonly Closure $drain,
                private readonly Closure $closeAdmission,
            ) {
            }

            public function step(Closure $stopRequested): float
            {
                return ($this->step)();
            }

            public function closeAdmission(): void
            {
                ($this->closeAdmission)();
            }

            public function holdsDescendants(): bool
            {
                return ($this->holds)();
            }

            public function drain(): void
            {
                ($this->drain)();
            }
        };
    }

    /**
     * A loop that runs the callback every 10 ms of wall-clock time.
     *
     * @param Closure():void $tick
     */
    private function ticker(Closure $tick): CooperativeLoop
    {
        return new class ($tick) implements CooperativeLoop {
            public function __construct(private readonly Closure $tick)
            {
            }

            public function step(Closure $stopRequested): float
            {
                ($this->tick)();

                return hrtime(true) / 1e9 + 0.01;
            }
        };
    }

    /** @return list<string> each media child's process ID, in launch order */
    private function launches(): array
    {
        $path = $this->directory . '/launches';
        $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : false;

        return $lines ?: [];
    }

    /** @return list<float> each child's last moment, in launch order */
    private function exitTimes(): array
    {
        $path = $this->directory . '/exits';
        $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : false;

        return array_map(static fn (string $line): float => (int) $line / 1e9, $lines ?: []);
    }

    private function childPid(): string
    {
        $launches = $this->launches();
        self::assertCount(1, $launches);

        return $launches[0];
    }

    /** @param list<float> $values */
    private static function median(array $values): float
    {
        self::assertNotEmpty($values);
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * @param list<float> $times
     *
     * @return list<float>
     */
    private static function gaps(array $times): array
    {
        $gaps = [];
        for ($index = 1; $index < count($times); ++$index) {
            $gaps[] = $times[$index] - $times[$index - 1];
        }

        return $gaps;
    }

    /** Sends a signal to this process; the host image has posix, a bare PHP CLI may not. */
    private static function signalSelf(int $signal): void
    {
        if (function_exists('posix_kill')) {
            self::assertTrue(posix_kill(getmypid(), $signal));

            return;
        }
        $process = proc_open(['kill', '-' . $signal, (string) getmypid()], [], $pipes);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
    }
}
