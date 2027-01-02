<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\LeaseAgentProcess;
use App\Shared\Infrastructure\Worker\LeaseAuthority;
use App\Shared\Infrastructure\Worker\LeasedWorkerRuntime;
use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use App\Shared\Infrastructure\Worker\WorkerDefinition;
use App\Shared\Infrastructure\Worker\WorkerLaunchIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Real process coordination; helper replies are controlled here, real PostgreSQL is covered separately. */
final class LeasedWorkerRuntimeTest extends TestCase
{
    private string $directory;
    /** @var resource */
    private mixed $output;
    private float $now = 0;
    private ?LeasedWorkerRuntime $runtime = null;
    private int $launches = 0;
    /** @var list<WorkerLaunchIdentity> */
    private array $identities = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-runtime-' . bin2hex(random_bytes(10));
        mkdir($this->directory . '/bin', 0700, true);
        $this->output = tmpfile();
        file_put_contents($this->directory . '/bin/worker-lease-agent.php', <<<'PHP'
<?php
$r = json_decode(base64_decode($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$mode = getenv('LEASE_FIXTURE_MODE');
if ($r['action'] === 'renew' && $mode === 'hang') {
    file_put_contents(__DIR__.'/renew.ready', 'ready');
    while (true) { usleep(10000); }
}
// The first renewal gets no confirmed answer; later ones succeed.
$first = $r['action'] === 'renew' && in_array($mode, ['database-error-once', 'hang-once'], true) && !is_file(__DIR__.'/renew.unconfirmed');
if ($first) {
    file_put_contents(__DIR__.'/renew.unconfirmed', 'unconfirmed');
    if ($mode === 'hang-once') {
        while (true) { usleep(10000); }
    }
    echo json_encode(['action'=>$r['action'], 'sequence'=>$r['sequence'], 'success'=>false,
        'category'=>'database_error', 'lease'=>null], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($r['action'] === 'renew') {
    file_put_contents(__DIR__.'/renew.answered', 'answered');
}
$ok = $mode !== 'deny' && !(in_array($mode, ['deny-renewal', 'retire-renewal'], true) && $r['action'] === 'renew');
echo json_encode(['action'=>$r['action'], 'sequence'=>$r['sequence'], 'success'=>$ok,
    'category'=>$ok ? ($r['action']==='acquire' ? 'acquired' : 'renewed') : ($mode === 'retire-renewal' ? 'retiring' : 'denied'),
    'lease'=>$ok ? ['namespace'=>$r['namespace'], 'bootId'=>$r['bootId'], 'epoch'=>$r['epoch'] ?? 1] : null], JSON_THROW_ON_ERROR);
PHP);
    }

    public function testInitialPendingDoesNotDrainAndCommittedReplyAllowsLaunch(): void
    {
        $runtime = $this->createRuntime();
        $runtime->tick();
        self::assertSame(0, $this->launches);
        self::assertFalse($runtime->isStopped());
        self::assertFalse($runtime->isReady([]));
        $this->await($this->hasLaunchedWorker(...));
        $runtime->tick();
        $row = $runtime->snapshot()['first'];
        self::assertTrue($runtime->isReady(['first' => ['pid' => $row['pid'], 'identity' => $row['identity']]]));
        self::assertNull($runtime->failureCode());
    }

    public function testPeerGatePreventsBusinessAdmissionAfterLeaseAcquisition(): void
    {
        $ready = false;
        $runtime = $this->createRuntime(gate: static function () use (&$ready): bool { return $ready; });
        for ($tick = 0; $tick < 50; ++$tick) {
            $runtime->tick();
            usleep(1000);
        }
        self::assertSame(0, $this->launches);
        self::assertNull($runtime->failureCode());
        $ready = true;
        $this->await($this->hasLaunchedWorker(...));
        self::assertSame(1, $this->launches);
    }

    public function testDeniedAcquisitionNeverStartsWorkers(): void
    {
        $runtime = $this->createRuntime('deny');
        $this->await($runtime->isStopped(...));
        self::assertSame(0, $this->launches);
        self::assertSame('lease_reply_rejected', $runtime->failureCode());
        $this->now = 100;
        $runtime->tick();
        self::assertSame(0, $this->launches);
    }

    public function testHungRenewalDoesNotBlockDrainAtTheOldAuthorityDeadline(): void
    {
        $runtime = $this->createRuntime('hang');
        $this->await($this->hasLaunchedWorker(...));
        $this->now = 3.0; // Past renewal threshold 2.9, before effective deadline 4.9.
        $runtime->tick();
        $this->await(fn (): bool => is_file($this->directory . '/bin/renew.ready'));
        self::assertSame(1, $this->launches);
        $this->now = 4.9;
        $started = hrtime(true);
        $runtime->tick();
        self::assertLessThan(500_000_000, hrtime(true) - $started, 'Hung database helper must not block process management.');
        self::assertFalse($runtime->isReady([]));
        $this->now = 5.1;
        $this->await($runtime->areDirectChildrenReaped(...));
        self::assertFalse($runtime->isStopped(), 'Direct-child cleanup does not acknowledge containment.');
        self::assertTrue($runtime->acknowledgeContainment($this->identities[0]));
        self::assertTrue($runtime->isStopped());
        self::assertSame(1, $this->launches);
    }

    /**
     * A renewal helper that answers with a database error, or that a stall keeps from answering
     * before its deadline, costs a retry: the confirmed grant still holds and the next renewal
     * extends it.
     */
    #[DataProvider('unconfirmedRenewals')]
    public function testUnconfirmedRenewalIsRetriedWithinTheConfirmedDeadline(string $mode): void
    {
        $runtime = $this->createRuntime($mode, helperTimeout: 0.5);
        $this->await($this->hasLaunchedWorker(...));
        $this->now = 3.0; // Past renewal threshold 2.9, before effective deadline 4.9.
        $this->await(fn (): bool => is_file($this->directory . '/bin/renew.unconfirmed'));
        $this->now = 3.6; // Past the helper's own deadline of 3.5.
        $worker = $runtime->snapshot()['first']['pid'];
        // The runtime settles a reply in the tick that reaps its helper.
        $this->await(fn (): bool => $this->children() === [$worker]);
        $this->now = 4.2; // Past the retry gap, before the first grant's deadline 4.9.
        $this->await(fn (): bool => is_file($this->directory . '/bin/renew.answered') && $this->children() === [$worker]);
        self::assertNull($runtime->failureCode());
        $this->now = 7.5; // Past the first grant's deadline 4.9, within the renewed one (7.9 or later).
        $runtime->tick();
        self::assertNull($runtime->failureCode());
        $row = $runtime->snapshot()['first'];
        self::assertTrue($runtime->isReady(['first' => ['pid' => $row['pid'], 'identity' => $row['identity']]]));
        self::assertSame(1, $this->launches);
    }

    /** @return iterable<string,array{string}> */
    public static function unconfirmedRenewals(): iterable
    {
        yield 'database error' => ['database-error-once'];
        yield 'helper timeout' => ['hang-once'];
    }

    /**
     * A stall in the supervisor's loop, such as a readiness observation waiting on Redis, can
     * delay the tick that reaps a renewal helper past the helper's own deadline. A helper that
     * had already answered still renews: the next tick, past the first grant's deadline, keeps
     * authority with no retry in between.
     */
    public function testARenewalAnsweredBeforeTheHelperDeadlineCountsWhenTheTickThatReapsItIsLate(): void
    {
        $runtime = $this->createRuntime(helperTimeout: 0.5);
        $this->await($this->hasLaunchedWorker(...));
        $worker = $runtime->snapshot()['first']['pid'];
        $this->now = 3.0; // Past renewal threshold 2.9, before effective deadline 4.9.
        $runtime->tick();
        $helpers = array_values(array_diff($this->children(), [$worker]));
        self::assertCount(1, $helpers, 'The tick started one renewal helper.');
        $deadline = microtime(true) + 5;
        while (!$this->hasProcessExited($helpers[0])) {
            if (microtime(true) > $deadline) {
                self::fail('The renewal helper did not answer within five seconds.');
            }
            usleep(1000);
        }
        self::assertFileExists($this->directory . '/bin/renew.answered');
        $this->now = 3.6; // The first tick after the helper's deadline of 3.5.
        $runtime->tick();
        self::assertSame([$worker], $this->children(), 'That tick reaped the helper.');
        self::assertNull($runtime->failureCode());
        $this->now = 5.0; // Past the first grant's deadline 4.9, with no tick in between that could have retried.
        $runtime->tick();
        self::assertNull($runtime->failureCode());
        $row = $runtime->snapshot()['first'];
        self::assertTrue($runtime->isReady(['first' => ['pid' => $row['pid'], 'identity' => $row['identity']]]));
    }

    /** What the lease had left bounds the unit, and its reason says how the checks stood. */
    public function testAnObservingUnitLastsAsLongAsTheObservedLeaseAndNamesItsLastChecks(): void
    {
        file_put_contents($this->directory . '/bin/worker-lease-agent.php', <<<'PHP'
<?php
$r = json_decode(base64_decode($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$first = $r['sequence'] === 1;
file_put_contents(__DIR__ . '/checks', '.', FILE_APPEND);
echo json_encode(['action' => 'observe', 'sequence' => $r['sequence'], 'success' => $first, 'category' => $first ? 'observed' : 'database_error',
    'lease' => $first ? ['namespace' => $r['namespace'], 'bootId' => $r['bootId'], 'epoch' => 1, 'remainingSeconds' => 12.5] : null], JSON_THROW_ON_ERROR);
PHP);
        $authority = LeaseAuthority::observer('baander.app', str_repeat('a', 32));
        $runtime = $this->createRuntime(authority: $authority);
        $this->await($this->hasLaunchedWorker(...));
        $this->now = 2.0;
        // The third check starts only after the second has answered; this clock runs no faster than the real one.
        $this->await(function (): bool {
            $this->now += .001;
            return strlen((string) file_get_contents($this->directory . '/bin/checks')) >= 3;
        });
        $this->now = 12.3;
        $runtime->tick();
        self::assertSame([null, null], [$runtime->failureCode(), $runtime->leaseEvidence()]);
        $this->now = 12.4;
        $runtime->tick();
        self::assertSame('authority_lost', $runtime->failureCode());
        $evidence = $runtime->leaseEvidence();
        self::assertSame([12.4, 'database_error'], [$evidence['confirmedSecondsAgo'] ?? null, $evidence['lastAnswer'] ?? null]);
        self::assertGreaterThan(0, $evidence['unansweredChecks']);
        $this->now = 12.6;
        $this->await($runtime->areDirectChildrenReaped(...));
    }

    public function testDeniedRenewalStillDrainsAtOnce(): void
    {
        $runtime = $this->createRuntime('deny-renewal');
        $this->await($this->hasLaunchedWorker(...));
        $this->now = 3.0;
        $this->await(static fn (): bool => $runtime->failureCode() !== null);
        self::assertSame('lease_reply_rejected', $runtime->failureCode());
        self::assertFalse($runtime->isReady([]));
        $this->await($runtime->areDirectChildrenReaped(...));
        self::assertSame(1, $this->launches);
    }

    public function testRetiringRenewalDrainsAtOnceLikeADenial(): void
    {
        $runtime = $this->createRuntime('retire-renewal');
        $this->await($this->hasLaunchedWorker(...));
        $this->now = 3.0;
        $this->await(static fn (): bool => $runtime->failureCode() !== null);
        self::assertSame('lease_reply_rejected', $runtime->failureCode());
        self::assertFalse($runtime->isReady([]));
        $this->await($runtime->areDirectChildrenReaped(...));
        self::assertSame(1, $this->launches);
    }

    public function testAuthorityIsRecheckedBetweenSiblingLaunches(): void
    {
        $runtime = $this->createRuntime(advanceDuringLaunch: true, workers: 2);
        $this->await(fn (): bool => $this->launches > 0);
        self::assertSame(1, $this->launches, 'The first launcher advanced beyond the deadline; the second must not execute.');
        self::assertSame('authority_lost', $runtime->failureCode());
        $this->now = 6;
        $this->await($runtime->areDirectChildrenReaped(...));
        self::assertSame(1, $this->launches);
    }

    public function testExplicitStopBeforeAcquisitionNeverRequestsAuthority(): void
    {
        $runtime = $this->createRuntime();
        $runtime->requestDrain();
        $runtime->tick();
        self::assertTrue($runtime->isStopped());
        self::assertSame(0, $this->launches);
        self::assertNull($runtime->failureCode());
    }

    public function testInvalidClockStillSignalsLiveWorkerBeforeReportingFailure(): void
    {
        $runtime = $this->createRuntime();
        $this->await($this->hasLaunchedWorker(...));
        $pid = $runtime->snapshot()['first']['pid'];
        self::assertIsInt($pid);
        $this->now = NAN;
        try {
            $runtime->requestDrain();
            self::fail('Clock failure must reach the containment owner.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('clock', $error->getMessage());
        }
        // The worker has the default TERM action. Verify it stopped without any
        // further runtime polling that could send a replacement stop signal.
        $deadline = microtime(true) + 5;
        do {
            if ($this->hasProcessExited($pid)) {
                break;
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        self::assertTrue($this->hasProcessExited($pid), 'Initial TERM must be attempted despite invalid clock.');
        $this->now = 1;
        $this->await($runtime->areDirectChildrenReaped(...));
        self::assertSame(1, $this->launches);
    }

    public function testProcessCeilingReservesCapacityForLeaseHelper(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LeasedWorkerRuntime([$this->definition('first')], 1,
            new LeaseAuthority('baander.app', str_repeat('a', 32), 5, 2),
            static fn (): never => throw new \LogicException('No worker should launch.'),
            static fn (): never => throw new \LogicException('No helper should launch.'));
    }

    private function createRuntime(string $mode = 'success', bool $advanceDuringLaunch = false, int $workers = 1, ?\Closure $gate = null, float $helperTimeout = 10, ?LeaseAuthority $authority = null): LeasedWorkerRuntime
    {
        $definitions = [$this->definition('first')];
        if ($workers === 2) {
            $definitions[] = $this->definition('second');
        }
        return $this->runtime = new LeasedWorkerRuntime($definitions, 3,
            $authority ?? new LeaseAuthority('baander.app', str_repeat('a', 32), 5, 2),
            function (WorkerDefinition $definition, WorkerLaunchIdentity $identity) use ($advanceDuringLaunch): WorkerChildProcess {
                ++$this->launches;
                $this->identities[] = $identity;
                $child = WorkerChildProcess::start($definition->argv, $definition->directory, $this->output, $this->output);
                if ($advanceDuringLaunch) {
                    $this->now = 5;
                }
                return $child;
            },
            fn (array $request, float $now): LeaseAgentProcess => $this->startHelper($request, $now, $helperTimeout, $mode),
            fn (): float => $this->now, $gate);
    }

    /**
     * The helper's role ini loads no pcntl, so a hung helper ignores SIGTERM the way a child can
     * without it: the disposition is ignored when it starts, and exec keeps an ignored signal.
     *
     * @param array<string, mixed> $request
     */
    private function startHelper(array $request, float $now, float $timeout, string $mode): LeaseAgentProcess
    {
        $start = fn (): LeaseAgentProcess => LeaseAgentProcess::start($request, $this->directory, $now, $timeout, ['LEASE_FIXTURE_MODE' => $mode]);
        if ($mode !== 'hang') {
            return $start();
        }
        $previous = pcntl_signal_get_handler(SIGTERM);
        pcntl_signal(SIGTERM, SIG_IGN);
        try {
            return $start();
        } finally {
            pcntl_signal(SIGTERM, $previous);
        }
    }

    private function definition(string $id): WorkerDefinition
    {
        return new WorkerDefinition($id, [PHP_BINARY, '-r', 'while (true) { usleep(10000); }'], $this->directory, 0.1);
    }

    /** @param callable(): bool $condition */
    private function await(callable $condition): void
    {
        $deadline = microtime(true) + 5;
        do {
            $this->runtime?->tick();
            if ($condition()) {
                return;
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        self::fail('Runtime did not reach the expected state within five seconds.');
    }

    protected function tearDown(): void
    {
        if ($this->runtime !== null) {
            $this->now = 1000;
            $this->runtime->requestDrain();
            $this->now = 1001;
            $this->await($this->runtime->areDirectChildrenReaped(...));
            $this->runtime = null;
        }
        fclose($this->output);
        foreach (glob($this->directory . '/bin/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/bin');
        rmdir($this->directory);
    }

    private function hasLaunchedWorker(): bool
    {
        return $this->launches === 1;
    }

    /**
     * Direct children of this process, unreaped ones included.
     *
     * @return list<int>
     */
    private function children(): array
    {
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
            $stat = @file_get_contents($file);
            // The parent PID is the second field after the parenthesised command name.
            if (is_string($stat) && preg_match('/\) \S (\d+) /', $stat, $match) === 1 && (int) $match[1] === getmypid()) {
                $children[] = (int) basename(dirname($file));
            }
        }
        sort($children);

        return $children;
    }

    private function hasProcessExited(int $pid): bool
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');

        return $stat === false || preg_match('/\) [ZX] /', $stat) === 1;
    }

}
