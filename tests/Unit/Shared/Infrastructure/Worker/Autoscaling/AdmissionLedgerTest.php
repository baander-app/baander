<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker\Autoscaling;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Infrastructure\Worker\Autoscaling\AdmissionLedger;
use App\Shared\Infrastructure\Worker\Autoscaling\AdmissionLockContended;
use App\Shared\Infrastructure\Worker\Autoscaling\ResourceChannel;
use App\Shared\Infrastructure\Worker\Autoscaling\ResourceObservation;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerLaunchIdentity;
use App\Shared\Infrastructure\Worker\WorkerPeerHandshake;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionLedgerTest extends TestCase
{
    private string $directory;
    private string $boot;
    private AdmissionLedger $ledger;
    /** IPC directory of a ledger a test builds for a profile of its own. */
    private ?string $isolated = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-admission-' . bin2hex(random_bytes(8));
        $this->boot = str_repeat('a', 32);
        $this->heartbeat(10);
        $this->ledger = new AdmissionLedger($this->directory, new DeploymentLease('worker.baander.app', $this->boot, 4), new WorkerAutoscalingProfile(maximumConcurrency: 4), new DeploymentProfile());
        $this->ledger->initialize(10);
        $this->ledger->publishDecision(4, 'demand', [], 10);
    }

    protected function tearDown(): void
    {
        if ($this->isolated !== null) {
            foreach (glob($this->isolated . '/' . $this->boot . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->isolated . '/' . $this->boot);
            rmdir($this->isolated);
        }
        foreach (glob($this->directory . '/' . $this->boot . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory . '/' . $this->boot);
        rmdir($this->directory);
    }

    public function testForeignDeploymentProfileHeartbeatCannotGrantAdmission(): void
    {
        (new WorkerPeerHandshake($this->directory, 'worker.baander.app', $this->boot, 'execution', 0,
            new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)))->publish(4, true, false, 10);
        $this->expectExceptionMessage('Foreign admission peer heartbeat');
        $this->ledger->acquire($this->identity(), 1, $this->request(), 10);
    }

    public function testRemuxProfileGrantsItsConfiguredOrdinarySlot(): void
    {
        $directory = $this->directory . '/remux';
        $profile = new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2);
        foreach (['control', 'execution'] as $unit) {
            (new WorkerPeerHandshake($directory, 'worker.baander.app', $this->boot, $unit, 0, $profile))->publish(4, true, false, 10);
        }
        try {
            $ledger = new AdmissionLedger($directory, new DeploymentLease('worker.baander.app', $this->boot, 4), new WorkerAutoscalingProfile(), $profile);
            $ledger->initialize(10);
            $ledger->publishDecision(1, 'demand', [], 10);
            self::assertTrue($ledger->acquire($this->identity(), 1, $this->request(), 10));
        } finally {
            foreach (glob($directory . '/' . $this->boot . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory . '/' . $this->boot);
            rmdir($directory);
        }
    }

    public function testDeploymentProfileIsPartOfTheLedgerFingerprint(): void
    {
        $foreign = new AdmissionLedger($this->directory, new DeploymentLease('worker.baander.app', $this->boot, 4),
            new WorkerAutoscalingProfile(maximumConcurrency: 4), new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2));
        $this->expectException(\RuntimeException::class);
        $foreign->snapshot(10);
    }

    public function testLedgerFingerprintIsSixteenHexDigitsAndCoversTheAutoscalingProfile(): void
    {
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/D', $this->ledger->snapshot(10)['profileHash']);
        $foreign = new AdmissionLedger($this->directory, new DeploymentLease('worker.baander.app', $this->boot, 4),
            new WorkerAutoscalingProfile(maximumConcurrency: 4, cpuCeilingPercent: 80), new DeploymentProfile());
        $this->expectExceptionMessage('Foreign or corrupt admission state.');
        $foreign->snapshot(10);
    }

    public function testUnseenSlotsRemainMissingAndEmptyCompletionReportsIdle(): void
    {
        $initial = $this->ledger->snapshot(10)['slots']['consumer-0'];
        self::assertSame('missing', $initial['state']);
        self::assertNull($initial['seenAt']);
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        $this->ledger->complete($this->identity(), $this->request(), 10.1);
        self::assertSame('idle', $this->ledger->snapshot(10.1)['slots']['consumer-0']['state']);
        $this->ledger->publishDecision(0, 'pressure', [], 10.2);
        self::assertFalse($this->ledger->acquire($this->identity(), 2, $this->request(1), 10.2));
        self::assertSame('parked', $this->ledger->snapshot(10.2)['slots']['consumer-0']['state']);
    }

    public function testShrinkRetainsAllFourPermitsAndForbidsReplacementUntilBelowTarget(): void
    {
        for ($slot = 0; $slot < 4; ++$slot) {
            self::assertTrue($this->ledger->acquire($this->identity($slot), 1, $this->request($slot), 10));
            $this->ledger->received($this->identity($slot), $this->request($slot), 10.1);
            $this->ledger->handled($this->identity($slot), $this->request($slot), 10.2);
        }
        $this->ledger->publishDecision(1, 'low-demand', [], 10.3);
        for ($slot = 0; $slot < 3; ++$slot) {
            $this->ledger->complete($this->identity($slot), $this->request($slot), 10.4);
            self::assertFalse($this->ledger->acquire($this->identity($slot), 2, $this->request($slot + 4), 10.5));
        }
        $this->ledger->complete($this->identity(3), $this->request(3), 10.6);
        self::assertTrue($this->ledger->acquire($this->identity(0), 3, $this->request(8), 10.7));
        self::assertSame(4, $this->ledger->snapshot(10.7)['completed']);
    }

    public function testInitializeDoesNotResetOwnedWorkOrDecision(): void
    {
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        $before = $this->ledger->snapshot(10);
        $this->ledger->initialize(11);
        self::assertSame($before, $this->ledger->snapshot(11));
    }

    public function testEmptyPollHasNoDurationAndReleaseCannotRepeat(): void
    {
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        $this->ledger->complete($this->identity(), $this->request(), 10.1);
        $state = $this->ledger->snapshot(10.1);
        self::assertSame(0, $state['completed']);
        self::assertNull($state['occupancyDurationEwmaMs']);
        $this->expectException(\RuntimeException::class);
        $this->ledger->complete($this->identity(), $this->request(), 10.2);
    }

    public function testJobDurationsSeparateReceiveAndAcknowledgementFromHandler(): void
    {
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        $this->ledger->received($this->identity(), $this->request(), 10.2);
        $this->ledger->handled($this->identity(), $this->request(), 10.7);
        $this->ledger->complete($this->identity(), $this->request(), 11);
        $state = $this->ledger->snapshot(11);
        self::assertEqualsWithDelta(1000, $state['occupancyDurationEwmaMs'], 0.001);
        self::assertEqualsWithDelta(500, $state['handlerDurationEwmaMs'], 0.001);
    }

    public function testRepeatedGrantAndOldSequenceAreRejected(): void
    {
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        try {
            $this->ledger->acquire($this->identity(), 2, $this->request(1), 10);
            self::fail('A held slot cannot receive a second permit.');
        } catch (\RuntimeException) {
            self::assertSame($this->request(), $this->ledger->snapshot(10)['slots']['consumer-0']['requestId']);
        }
        $this->ledger->complete($this->identity(), $this->request(), 10);
        $this->expectException(\RuntimeException::class);
        $this->ledger->acquire($this->identity(), 1, $this->request(1), 10);
    }

    public function testStaleControllerParksEvenWithLivePeers(): void
    {
        $this->heartbeat(13);
        self::assertFalse($this->ledger->acquire($this->identity(), 1, $this->request(), 13));
        self::assertSame('parked', $this->ledger->snapshot(13)['slots']['consumer-0']['state']);
    }

    public function testAFixedProfileStartsAtItsCountAndAdmitsWithNoDecisionPastTheSampleAge(): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        $state = $ledger->snapshot(10);
        self::assertSame(2, $state['target']);
        self::assertSame('fixed', $state['reason']);
        $later = 10 + $profile->maxSampleAgeMs / 1000 + 60;
        $this->heartbeat($later, $this->isolated);
        $this->resources($later, memory: 0.5, pids: 0.1);
        self::assertTrue($ledger->acquire($this->identity(), 1, $this->request(), $later));
        self::assertTrue($ledger->acquire($this->identity(1), 1, $this->request(1), $later));
        self::assertSame('fixed', $ledger->snapshot($later)['reason']);
    }

    /** @return iterable<string, array{float, float}> */
    public static function severePressure(): iterable
    {
        yield 'memory at its stop threshold' => [0.95, 0.1];
        yield 'PIDs at their stop threshold' => [0.5, 0.95];
    }

    #[DataProvider('severePressure')]
    public function testAFixedProfileAdmitsNothingOnAFreshSevereSampleAndRecoversWhenItDrops(float $memory, float $pids): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        $this->resources(10, $memory, $pids);
        self::assertFalse($ledger->acquire($this->identity(), 1, $this->request(), 10.5));
        $state = $ledger->snapshot(10.5);
        self::assertSame([0, 'severe_resource_pressure', 'parked'], [$state['target'], $state['reason'], $state['slots']['consumer-0']['state']]);
        self::assertSame(['resourceState' => 'unknown', 'memoryRatio' => $memory, 'pidsRatio' => $pids, 'resourceSampleAgeSeconds' => 0.5], $state['evidence']);

        // A sample one step below both thresholds reopens every slot at the next poll.
        $this->resources(11, memory: 0.94, pids: 0.94);
        self::assertTrue($ledger->acquire($this->identity(), 2, $this->request(), 11));
        self::assertTrue($ledger->acquire($this->identity(1), 1, $this->request(1), 11));
        self::assertSame([2, 'fixed'], [$ledger->snapshot(11)['target'], $ledger->snapshot(11)['reason']]);
    }

    public function testAFixedProfileCapsAnUnbrakedTargetAtOneConsumerWithoutAUsableSample(): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        // Nothing published yet.
        self::assertTrue($ledger->acquire($this->identity(), 1, $this->request(), 10));
        self::assertFalse($ledger->acquire($this->identity(1), 1, $this->request(1), 10));
        self::assertSame([1, 'measurements_unavailable'], [$ledger->snapshot(10)['target'], $ledger->snapshot(10)['reason']]);
        $ledger->complete($this->identity(), $this->request(), 10);

        // A severe sample first read past the sample age no longer describes the unit, so it brakes nothing.
        $this->resources(10, memory: 0.99, pids: 0.99);
        $stale = 10 + $profile->maxSampleAgeMs / 1000 + 0.001;
        $this->heartbeat($stale, $this->isolated);
        self::assertTrue($ledger->acquire($this->identity(), 2, $this->request(2), $stale));
        self::assertFalse($ledger->acquire($this->identity(1), 2, $this->request(3), $stale));
        self::assertSame([1, 'measurements_unavailable'], [$ledger->snapshot($stale)['target'], $ledger->snapshot($stale)['reason']]);
        $ledger->complete($this->identity(), $this->request(2), $stale);

        // Nor does a fresh sample from an unreadable cgroup.
        $this->resources($stale, state: 'unavailable');
        self::assertTrue($ledger->acquire($this->identity(), 3, $this->request(4), $stale));
        self::assertFalse($ledger->acquire($this->identity(1), 3, $this->request(5), $stale));
        $evidence = $ledger->snapshot($stale)['evidence'];
        self::assertSame(['unavailable', null, null], [$evidence['resourceState'], $evidence['memoryRatio'], $evidence['pidsRatio']]);
    }

    public function testAFixedProfileKeepsItsBrakeUntilAFreshSampleBelowBothThresholds(): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        $this->resources(10, memory: 0.99, pids: 0.1);
        self::assertFalse($ledger->acquire($this->identity(), 1, $this->request(), 10));
        self::assertSame([0, 'severe_resource_pressure'], [$ledger->snapshot(10)['target'], $ledger->snapshot(10)['reason']]);

        // The same sample past the sample age, an unreadable cgroup and a sample without its PID ratio all keep the brake.
        $stale = 10 + $profile->maxSampleAgeMs / 1000 + 0.001;
        $this->heartbeat($stale, $this->isolated);
        self::assertFalse($ledger->acquire($this->identity(), 2, $this->request(), $stale));
        self::assertSame([0, 'measurements_unavailable'], [$ledger->snapshot($stale)['target'], $ledger->snapshot($stale)['reason']]);
        $this->resources($stale, state: 'unavailable');
        self::assertFalse($ledger->acquire($this->identity(), 3, $this->request(), $stale));
        $this->resources($stale, memory: 0.1);
        self::assertFalse($ledger->acquire($this->identity(), 4, $this->request(), $stale));
        self::assertSame([0, 'measurements_unavailable'], [$ledger->snapshot($stale)['target'], $ledger->snapshot($stale)['reason']]);

        // A fresh sample below both thresholds releases every consumer.
        $this->resources($stale, memory: 0.1, pids: 0.1);
        self::assertTrue($ledger->acquire($this->identity(), 5, $this->request(), $stale));
        self::assertTrue($ledger->acquire($this->identity(1), 1, $this->request(1), $stale));
        self::assertSame([2, 'fixed'], [$ledger->snapshot($stale)['target'], $ledger->snapshot($stale)['reason']]);
    }

    public function testAFixedProfileReadsASampleExactlyItsSampleAgeOldAsFresh(): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        $edge = 10 + $profile->maxSampleAgeMs / 1000;
        $this->heartbeat($edge, $this->isolated);
        $this->resources(10, memory: 0.99, pids: 0.1);
        self::assertFalse($ledger->acquire($this->identity(), 1, $this->request(), $edge));
        $state = $ledger->snapshot($edge);
        self::assertSame([0, 'severe_resource_pressure'], [$state['target'], $state['reason']]);
        // The ledger file stores a whole-second age as a JSON integer.
        self::assertEqualsWithDelta($profile->maxSampleAgeMs / 1000, $state['evidence']['resourceSampleAgeSeconds'], 1e-9);

        $this->resources(10, memory: 0.5, pids: 0.1);
        self::assertTrue($ledger->acquire($this->identity(), 2, $this->request(), $edge));
        self::assertTrue($ledger->acquire($this->identity(1), 1, $this->request(1), $edge));
        self::assertSame([2, 'fixed'], [$ledger->snapshot($edge)['target'], $ledger->snapshot($edge)['reason']]);
    }

    public function testAFixedProfileReadsASampleDatedAheadOfItsClockOnlyWithinTheReadAllowance(): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        // A caller takes its time before the admission lock wait; a sample published since may be dated after it.
        $this->resources(10.3, memory: 0.99, pids: 0.1);
        self::assertTrue($ledger->acquire($this->identity(), 1, $this->request(), 10));
        $state = $ledger->snapshot(10);
        self::assertSame([1, 'measurements_unavailable', 'unavailable'], [$state['target'], $state['reason'], $state['evidence']['resourceState']]);
        $ledger->complete($this->identity(), $this->request(), 10);

        $this->resources(10.25, memory: 0.99, pids: 0.1);
        self::assertFalse($ledger->acquire($this->identity(), 2, $this->request(1), 10));
        $state = $ledger->snapshot(10);
        self::assertSame([0, 'severe_resource_pressure'], [$state['target'], $state['reason']]);
        self::assertEqualsWithDelta(0.0, $state['evidence']['resourceSampleAgeSeconds'], 1e-9);
    }

    /** @return iterable<string, array{DeploymentLease|null}> the lease a foreign sample was published under, or null for a corrupt file */
    public static function unreadableResourceFiles(): iterable
    {
        yield 'corrupt' => [null];
        yield 'another deployment' => [new DeploymentLease('other.baander.app', str_repeat('a', 32), 4)];
        yield 'an earlier lease epoch' => [new DeploymentLease('worker.baander.app', str_repeat('a', 32), 3)];
    }

    #[DataProvider('unreadableResourceFiles')]
    public function testAFixedProfileReadsAnUnreadableResourceFileAsUnavailable(?DeploymentLease $foreign): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        if ($foreign === null) {
            $path = $this->isolated . '/' . $this->boot . '/resource.json';
            file_put_contents($path, '{"namespace":');
            chmod($path, 0600);
        } else {
            // A severe sample, which would admit nothing if it were read.
            new ResourceChannel((string) $this->isolated, $foreign)->publish(new ResourceObservation('unknown', 10, memoryRatio: 0.99, pidsRatio: 0.99));
        }

        self::assertTrue($ledger->acquire($this->identity(), 1, $this->request(), 10));
        self::assertFalse($ledger->acquire($this->identity(1), 1, $this->request(1), 10));
        $state = $ledger->snapshot(10);
        self::assertSame([1, 'measurements_unavailable', 'unavailable'], [$state['target'], $state['reason'], $state['evidence']['resourceState']]);
    }

    public function testAScalingProfileLeavesTheBrakeToItsAutoscaler(): void
    {
        $profile = new WorkerAutoscalingProfile(1, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        $ledger->publishDecision(2, 'demand', ['source' => 'autoscaler'], 10);
        $this->resources(10, memory: 0.99, pids: 0.99);
        self::assertTrue($ledger->acquire($this->identity(), 1, $this->request(), 10));
        self::assertTrue($ledger->acquire($this->identity(1), 1, $this->request(1), 10));
        $state = $ledger->snapshot(10);
        self::assertSame([2, 'demand', ['source' => 'autoscaler']], [$state['target'], $state['reason'], $state['evidence']]);
    }

    public function testAFixedProfileStillParksOnAFaultAndOnStalePeers(): void
    {
        $profile = new WorkerAutoscalingProfile(2, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        $stale = 10 + WorkerPeerHandshake::STALE_AFTER_SECONDS;
        self::assertFalse($ledger->acquire($this->identity(), 1, $this->request(), $stale));
        $this->heartbeat($stale, $this->isolated);
        self::assertTrue($ledger->acquire($this->identity(), 2, $this->request(), $stale));
        $ledger->fault($this->identity(), $this->request(), 'ack-failed', $stale);
        self::assertFalse($ledger->acquire($this->identity(1), 1, $this->request(1), $stale));
        self::assertSame(0, $ledger->snapshot($stale)['target']);
    }

    public function testAScalingProfileWhoseLastDecisionIsOlderThanTheSampleAgeStillParks(): void
    {
        $profile = new WorkerAutoscalingProfile(1, 2);
        $ledger = $this->isolatedLedger($profile);
        $ledger->initialize(10);
        self::assertSame(0, $ledger->snapshot(10)['target']);
        self::assertSame('initializing', $ledger->snapshot(10)['reason']);
        $ledger->publishDecision(2, 'demand', [], 10);
        $stale = 10 + $profile->maxSampleAgeMs / 1000;
        $this->heartbeat($stale, $this->isolated);
        self::assertFalse($ledger->acquire($this->identity(), 1, $this->request(), $stale));
        self::assertSame('parked', $ledger->snapshot($stale)['slots']['consumer-0']['state']);
    }

    public function testConcurrentPublicationWithinPeerReadSkewDoesNotRevokeAdmission(): void
    {
        $this->heartbeat(10.01);
        $this->ledger->publishDecision(4, 'demand', [], 10.01);
        self::assertTrue($this->ledger->authorityValid(10));
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        $this->ledger->complete($this->identity(), $this->request(), 10.02);
        $this->heartbeat(10.3);
        self::assertFalse($this->ledger->authorityValid(10));
        self::assertFalse($this->ledger->acquire($this->identity(), 2, $this->request(1), 10.02));
    }

    public function testFutureControllerParks(): void
    {
        $this->ledger->publishDecision(4, 'demand', [], 11);
        self::assertFalse($this->ledger->acquire($this->identity(), 1, $this->request(), 10.1));
    }

    public function testStalePeersParkEvenWithFreshController(): void
    {
        $stale = 10 + WorkerPeerHandshake::STALE_AFTER_SECONDS;
        $this->ledger->publishDecision(4, 'demand', [], $stale);
        self::assertFalse($this->ledger->acquire($this->identity(), 1, $this->request(), $stale));
    }

    public function testPeersDelayedByAStallShorterThanTheBoundStillAdmit(): void
    {
        $this->ledger->publishDecision(4, 'demand', [], 13);
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 13));
    }

    public function testForeignGenerationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ledger->acquire(new WorkerLaunchIdentity('worker.baander.app', $this->boot, 'consumer-0', 2), 1, $this->request(), 10);
    }

    public function testForeignLeaseCannotReadState(): void
    {
        $foreign = new AdmissionLedger($this->directory, new DeploymentLease('worker.baander.app', $this->boot, 5), new WorkerAutoscalingProfile(maximumConcurrency: 4), new DeploymentProfile());
        $this->expectException(\RuntimeException::class);
        $foreign->snapshot(10);
    }

    public function testFaultRetainsPermitAndCannotBeOverriddenOrCompleted(): void
    {
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        $this->ledger->fault($this->identity(), $this->request(), 'ack-failed', 10.1);
        $this->ledger->publishDecision(4, 'demand', [], 10.2);
        $state = $this->ledger->snapshot(10.2);
        self::assertTrue($state['fatal']);
        self::assertSame(0, $state['target']);
        self::assertSame($this->request(), $state['slots']['consumer-0']['requestId']);
        self::assertFalse($this->ledger->acquire($this->identity(1), 1, $this->request(1), 10.2));
        $this->expectException(\RuntimeException::class);
        $this->ledger->complete($this->identity(), $this->request(), 10.3);
    }

    public function testLockContentionFailsWithinBound(): void
    {
        $lock = fopen($this->directory . '/' . $this->boot . '/admission.lock', 'r+');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $started = hrtime(true);
        try {
            $this->ledger->snapshot(10);
            self::fail('A held lock must time out.');
        } catch (\RuntimeException) {
            self::assertLessThan(200_000_000, hrtime(true) - $started);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testContendedLockDuringAcquireAdmitsNothingAndTheNextPollSucceeds(): void
    {
        $lock = fopen($this->directory . '/' . $this->boot . '/admission.lock', 'r+');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            self::assertFalse($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $slot = $this->ledger->snapshot(10)['slots']['consumer-0'];
        self::assertNull($slot['requestId']);
        self::assertSame(0, $slot['sequence']);
        self::assertTrue($this->ledger->acquire($this->identity(), 2, $this->request(), 10.1));
    }

    public function testContendedLockAfterAPermitIsHeldStillFails(): void
    {
        self::assertTrue($this->ledger->acquire($this->identity(), 1, $this->request(), 10));
        $lock = fopen($this->directory . '/' . $this->boot . '/admission.lock', 'r+');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            $this->expectException(AdmissionLockContended::class);
            $this->ledger->received($this->identity(), $this->request(), 10.1);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testCorruptFileCannotBeResetByInitialize(): void
    {
        file_put_contents($this->directory . '/' . $this->boot . '/admission.json', '{}');
        $this->expectException(\RuntimeException::class);
        $this->ledger->initialize(11);
    }

    public function testOversizedEvidenceIsRejectedBeforeStateChanges(): void
    {
        $before = $this->ledger->snapshot(10);
        try {
            $this->ledger->publishDecision(4, 'demand', ['payload' => str_repeat('a', 2049)], 10);
            self::fail('Oversized evidence must fail.');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $this->ledger->snapshot(10));
        }
    }

    /** A ledger for the profile in an IPC directory of its own: setUp's ledger state names another profile. */
    private function isolatedLedger(WorkerAutoscalingProfile $profile): AdmissionLedger
    {
        $this->isolated = $this->directory . '/isolated';
        $this->heartbeat(10, $this->isolated);
        return new AdmissionLedger($this->isolated, new DeploymentLease('worker.baander.app', $this->boot, 4), $profile, new DeploymentProfile());
    }

    /** Publishes the execution unit's resource sample into the isolated ledger's boot directory. */
    private function resources(float $at, ?float $memory = null, ?float $pids = null, string $state = 'unknown'): void
    {
        $observation = $state === 'unavailable'
            ? new ResourceObservation('unavailable', $at, fault: 'cgroup_unavailable')
            : new ResourceObservation($state, $at, memoryRatio: $memory, pidsRatio: $pids);
        (new ResourceChannel((string) $this->isolated, new DeploymentLease('worker.baander.app', $this->boot, 4)))->publish($observation);
    }

    private function identity(int $slot = 0): WorkerLaunchIdentity
    {
        return new WorkerLaunchIdentity('worker.baander.app', $this->boot, 'consumer-' . $slot, 1);
    }

    private function request(int $number = 0): string
    {
        return str_pad(dechex($number), 32, '0', STR_PAD_LEFT);
    }

    private function heartbeat(float $now, ?string $directory = null): void
    {
        foreach (['control', 'execution'] as $unit) {
            (new WorkerPeerHandshake($directory ?? $this->directory, 'worker.baander.app', $this->boot, $unit, 0, new DeploymentProfile()))->publish(4, true, false, $now);
        }
    }
}
