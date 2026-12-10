<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker\Autoscaling;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Infrastructure\Worker\Autoscaling\AdmissionLedger;
use App\Shared\Infrastructure\Worker\Autoscaling\AutoscalingPolicy;
use App\Shared\Infrastructure\Worker\Autoscaling\AutoscalingRunner;
use App\Shared\Infrastructure\Worker\Autoscaling\QueueObservation;
use App\Shared\Infrastructure\Worker\Autoscaling\RedisQueueSampler;
use App\Shared\Infrastructure\Worker\Autoscaling\ResourceChannel;
use App\Shared\Infrastructure\Worker\Autoscaling\ResourceObservation;
use App\Shared\Infrastructure\Worker\Autoscaling\ScalingDecision;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use App\Shared\Infrastructure\Worker\WorkerLaunchIdentity;
use App\Shared\Infrastructure\Worker\WorkerPeerHandshake;
use PHPUnit\Framework\TestCase;

final class AutoscalingRunnerTest extends TestCase
{
    private string $directory;
    private string $boot;
    private WorkerAutoscalingProfile $profile;
    private AdmissionLedger $ledger;
    private ResourceChannel $channel;
    private AutoscalingPolicy $policy;
    private AutoscalingRunner $runner;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-controller-' . bin2hex(random_bytes(8));
        $this->boot = str_repeat('a', 32);
        $this->heartbeat(10);
        $lease = new DeploymentLease('worker.baander.app', $this->boot, 4);
        $this->profile = new WorkerAutoscalingProfile(maximumConcurrency: 2);
        $this->ledger = new AdmissionLedger($this->directory, $lease, $this->profile, new DeploymentProfile());
        $this->ledger->initialize(10);
        $this->channel = new ResourceChannel($this->directory, $lease);
        $this->policy = new AutoscalingPolicy($this->profile);
        $this->runner = new AutoscalingRunner(new RedisQueueSampler('redis://127.0.0.1:1'));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/' . $this->boot . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory . '/' . $this->boot);
        rmdir($this->directory);
    }

    public function testHeldBusySurvivesMissingSlotHeartbeatWhileParkedSlotsAreKnown(): void
    {
        $identity = new WorkerLaunchIdentity('worker.baander.app', $this->boot, 'consumer-0', 1);
        $request = str_repeat('b', 32);
        $this->ledger->publishDecision(1, 'startup', [], 10);
        self::assertTrue($this->ledger->acquire($identity, 1, $request, 10));
        $this->ledger->received($identity, $request, 10);
        $this->ledger->publishDecision(0, 'park', [], 14);
        $this->heartbeat(14);
        $this->ledger->acquire(new WorkerLaunchIdentity('worker.baander.app', $this->boot, 'consumer-1', 1), 1, str_repeat('c', 32), 14) |> self::assertFalse(...);
        $this->channel->publish(new ResourceObservation('known', 14, 0.2, 0.01, 0.3, 0.4));
        $decision = $this->tick(14);
        self::assertSame(1, $decision->evidence['occupied']);
        self::assertSame(1, $decision->evidence['busy']);
        self::assertSame(1, $decision->evidence['parked']);
        self::assertSame(2, $decision->evidence['knownSlotCount']);
        self::assertSame(4.0, $decision->evidence['durationSeconds']);
        $evidence = $this->ledger->snapshot(14)['evidence'];
        self::assertArrayHasKey('confidence', $evidence);
        self::assertArrayHasKey('cooldownRemainingSeconds', $evidence);
        $evidenceJson = json_encode($evidence, JSON_THROW_ON_ERROR);
        self::assertLessThanOrEqual(2048, strlen($evidenceJson));
    }

    public function testAuthorityLossPublishesZeroWithoutReleasingHeldWork(): void
    {
        $this->ledger->publishDecision(1, 'startup', [], 10);
        $this->ledger->acquire(new WorkerLaunchIdentity('worker.baander.app', $this->boot, 'consumer-0', 1), 1, str_repeat('b', 32), 10) |> self::assertTrue(...);
        $stale = 10 + WorkerPeerHandshake::STALE_AFTER_SECONDS;
        $decision = $this->tick($stale);
        self::assertSame(0, $decision->target);
        self::assertSame('authority_unavailable', $decision->reason);
        self::assertSame(str_repeat('b', 32), $this->ledger->snapshot($stale)['slots']['consumer-0']['requestId']);
    }

    public function testFatalOwnershipThrowsAndLeavesLedgerUntouched(): void
    {
        $identity = new WorkerLaunchIdentity('worker.baander.app', $this->boot, 'consumer-0', 1);
        $this->ledger->publishDecision(1, 'startup', [], 10);
        $this->ledger->acquire($identity, 1, str_repeat('b', 32), 10);
        $this->ledger->fault($identity, str_repeat('b', 32), 'ack-failed', 10);
        $before = $this->ledger->snapshot(10);
        try {
            $this->tick(10);
            self::fail('Fatal ownership must stop the controller.');
        } catch (\RuntimeException) {
            self::assertSame($before, $this->ledger->snapshot(10));
        }
    }

    public function testContendedLockSkipsTheTickAndTheNextTickPublishes(): void
    {
        $this->ledger->publishDecision(1, 'startup', [], 10);
        $before = $this->ledger->snapshot(10);
        $lock = fopen($this->directory . '/' . $this->boot . '/admission.lock', 'r+');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            self::assertNull($this->tryTick(10.5));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        self::assertSame($before, $this->ledger->snapshot(10.5));
        self::assertNotNull($this->tryTick(10.6));
    }

    public function testMissingLedgerIsNeverReinitialized(): void
    {
        $path = $this->directory . '/' . $this->boot . '/admission.json';
        unlink($path);
        try {
            $this->tick(10);
            self::fail('Missing state must stop the controller.');
        } catch (\RuntimeException) {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testKernelFreeEntryPointSamplesTheQueueAndAdmitsOnlyTheFirstAutoscaler(): void
    {
        $project = dirname(__DIR__, 6);
        $environment = ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'BAANDER_WORKER_UNIT' => 'control', 'BAANDER_WORKER_ID' => 'autoscaler',
            'BAANDER_WORKER_NAMESPACE' => 'worker.baander.app', 'BAANDER_WORKER_BOOT_ID' => $this->boot, 'BAANDER_WORKER_GENERATION' => '1',
            'BAANDER_WORKER_LEASE_EPOCH' => '4', 'BAANDER_WORKER_AUTOSCALING_PROFILE' => $this->profile->toJson(),
            'BAANDER_WORKER_IPC_DIRECTORY' => $this->directory, 'MESSENGER_TRANSPORT_DSN' => 'redis://127.0.0.1:1/messages'];
        foreach (['second generation' => ['BAANDER_WORKER_GENERATION' => '2'], 'another role' => ['BAANDER_WORKER_ID' => 'scheduler']] as $case => $change) {
            [$code, , $errors] = $this->autoscaler($project, array_replace($environment, $change), static fn (): bool => false);
            self::assertSame(1, $code, $case);
            self::assertStringContainsString('Autoscaler worker failed', $errors, $case);
        }
        $started = hrtime(true) / 1e9;
        $sampled = function () use ($started): bool {
            $state = $this->ledger->snapshot(max($started, hrtime(true) / 1e9));
            return ($state['evidence']['queueState'] ?? null) === 'unavailable';
        };
        [$code, $output, $errors] = $this->autoscaler($project, $environment, $sampled);
        self::assertSame(0, $code, $errors);
        self::assertSame('', $output . $errors);
    }

    /**
     * Runs bin/worker-autoscaler.php until it exits, or until the condition holds and it is asked to stop.
     *
     * @param array<string, string> $environment
     * @param \Closure(): bool $condition
     * @return array{?int, string, string}
     */
    private function autoscaler(string $project, array $environment, \Closure $condition): array
    {
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        $child = null;
        try {
            $child = WorkerChildProcess::start([PHP_BINARY, $project . '/bin/worker-autoscaler.php'], $project, $stdout, $stderr, $environment);
            $deadline = hrtime(true) / 1e9 + 10;
            $stopping = false;
            while ($child->poll(hrtime(true) / 1e9)) {
                if (!$stopping && $condition()) {
                    $child->requestStop(hrtime(true) / 1e9, 5);
                    $stopping = true;
                }
                if (hrtime(true) / 1e9 >= $deadline) {
                    $child->requestStop(hrtime(true) / 1e9, 0);
                    self::fail('The autoscaler did not reach the expected state within ten seconds.');
                }
                usleep(5000);
            }
            return [$child->exitCode(), (string) file_get_contents(stream_get_meta_data($stdout)['uri']), (string) file_get_contents(stream_get_meta_data($stderr)['uri'])];
        } finally {
            unset($child);
            fclose($stdout);
            fclose($stderr);
        }
    }

    private function tick(float $now): ScalingDecision
    {
        $decision = $this->tryTick($now);
        self::assertNotNull($decision);

        return $decision;
    }

    private function tryTick(float $now): ?ScalingDecision
    {
        return $this->runner->tick($this->ledger, $this->policy, $this->channel, $this->profile,
            new QueueObservation('known', $now, 0, 0, 0, 0), $now);
    }

    private function heartbeat(float $now): void
    {
        foreach (['control', 'execution'] as $unit) {
            (new WorkerPeerHandshake($this->directory, 'worker.baander.app', $this->boot, $unit, $now, new DeploymentProfile()))->publish(4, true, false, $now);
        }
    }
}
