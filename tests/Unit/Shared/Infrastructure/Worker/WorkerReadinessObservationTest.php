<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerReadinessObservation;
use App\Tests\Support\StalledRedisServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RedisException;
use RuntimeException;

final class WorkerReadinessObservationTest extends TestCase
{
    private const string HOME = '/var/www/html';
    private const array RELAY = ['app:outbox:consume'];
    private const array SCHEDULER = [self::HOME . '/bin/worker-scheduler.php'];
    private const array MEDIA = [self::HOME . '/bin/worker-media.php'];
    private const array CONTROL_LOOPS = [self::HOME . '/bin/worker-control-loops.php'];
    private const array AUTOSCALER = [self::HOME . '/bin/worker-autoscaler.php'];
    private const array NATIVE = [self::HOME . '/bin/worker-native.php'];
    private const array ASYNC = ['messenger:consume', 'async', '--memory-limit=256M', '--keepalive=30'];
    private const array SCHEDULED = ['messenger:consume', 'scheduler', '--memory-limit=256M', '--keepalive=30'];
    private const array BOTH_QUEUES = ['messenger:consume', 'scheduler', 'async', '--memory-limit=256M', '--keepalive=30'];

    public function testReadinessRecognizesChildrenFromObservedImageHome(): void
    {
        $processes = self::processes('control', self::splitControl(), self::fixed());
        foreach ($processes as &$process) {
            $process['command'] = array_map(static fn (string $argument): string => str_replace(self::HOME, '/opt/baander', $argument), $process['command']);
        }
        unset($process);
        self::assertSame(['relay' => 2, 'scheduler' => 2, 'media' => 2], self::verify('control', $processes, self::fixed(), home: '/opt/baander'));
    }

    public function testChildrenFromAnotherApplicationHomeDoNotConfirmReadiness(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('incomplete; missing scheduler, media.');
        self::verify('control', self::processes('control', self::splitControl(), self::fixed()), self::fixed(), home: '/opt/baander');
    }

    /** @return iterable<string,array{string,array<string,array{list<string>,list<string>}>,WorkerAutoscalingProfile,DeploymentProfile,list<string>}> */
    public static function completeUnits(): iterable
    {
        yield 'split control at a fixed count' => ['control', self::splitControl(), self::fixed(), self::split(), ['relay', 'scheduler', 'media']];
        yield 'split control that scales' => ['control', self::splitControl() + self::autoscaler(), self::scaling(), self::split(), ['relay', 'scheduler', 'media', 'autoscaler']];
        yield 'compact control at a fixed count' => ['control', self::compactControl(), self::fixed(), self::compact(), ['control-loops']];
        yield 'compact control that scales' => ['control', self::compactControl() + self::autoscaler(), self::scaling(), self::compact(), ['control-loops', 'autoscaler']];
        yield 'split execution at a fixed count' => ['execution', self::splitExecution(1), self::fixed(), self::split(), ['consumer-0', 'scheduled-consumer', 'native']];
        yield 'split execution that scales' => ['execution', self::splitExecution(2), self::scaling(), self::split(), ['consumer-0', 'consumer-1', 'scheduled-consumer', 'native']];
        yield 'compact execution at a fixed count' => ['execution', self::compactExecution(1), self::fixed(), self::compact(), ['consumer-0', 'native']];
        yield 'compact execution that scales' => ['execution', self::compactExecution(2), self::scaling(), self::compact(), ['consumer-0', 'consumer-1', 'native']];
    }

    /**
     * @param array<string,array{list<string>,list<string>}> $workers
     * @param list<string> $ids
     */
    #[DataProvider('completeUnits')]
    public function testEveryLayoutPassesWithTheRoleSetItImplies(string $unit, array $workers, WorkerAutoscalingProfile $profile, DeploymentProfile $deployment, array $ids): void
    {
        $generations = self::verify($unit, self::processes($unit, $workers, $profile, $deployment), $profile, $deployment);
        self::assertSame(array_fill_keys($ids, 2), $generations);
    }

    public function testRunnableChildrenAreReady(): void
    {
        foreach (['control' => self::splitControl(), 'execution' => self::splitExecution(1)] as $unit => $workers) {
            $processes = self::processes($unit, $workers, self::fixed());
            foreach ($processes as &$process) {
                $process['status'] = "PPid:\t1\nState:\tR (running)\n";
            }
            unset($process);
            self::assertCount(3, self::verify($unit, $processes, self::fixed()));
        }
    }

    /** @return iterable<string,array{string,array<string,array{list<string>,list<string>}>,WorkerAutoscalingProfile,DeploymentProfile,string}> */
    public static function rejectedRoleSets(): iterable
    {
        yield 'compact control without control-loops' => ['control', self::autoscaler(), self::scaling(), self::compact(), 'incomplete; missing relay, scheduler, media.'];
        yield 'split loops in a compact control unit' => ['control', self::splitControl(), self::fixed(), self::compact(), 'Unexpected worker process for roles relay.'];
        yield 'control-loops in a split control unit' => ['control', self::compactControl(), self::fixed(), self::split(), 'Unexpected worker process for roles relay, scheduler, media.'];
        yield 'split control missing its scheduler' => ['control', array_diff_key(self::splitControl(), ['scheduler' => true]) + self::autoscaler(), self::scaling(), self::split(), 'incomplete; missing scheduler.'];
        yield 'autoscaler at a fixed count' => ['control', self::compactControl() + self::autoscaler(), self::fixed(), self::compact(), 'Unexpected worker process for roles autoscaler.'];
        yield 'no autoscaler for a scaling profile' => ['control', self::splitControl(), self::scaling(), self::split(), 'incomplete; missing autoscaler.'];
        yield 'loops claimed by control-loops and by their own processes' => ['control', self::compactControl() + self::splitControl(), self::fixed(), self::compact(), 'claimed twice: relay, scheduler, media.'];
        yield 'stray outbox relay beside control-loops' => ['control', self::compactControl() + ['relay' => [self::RELAY, ['relay']]], self::fixed(), self::compact(), 'claimed twice: relay.'];
        yield 'scheduled consumer beside the compact consumer' => ['execution', self::compactExecution(1) + ['scheduled-consumer' => [self::SCHEDULED, ['scheduled-consumer']]], self::fixed(), self::compact(), 'claimed twice: scheduled-consumer.'];
        yield 'compact consumer missing' => ['execution', ['native' => [self::NATIVE, ['native']]], self::fixed(), self::compact(), 'incomplete; missing consumer-0, scheduled-consumer.'];
        yield 'second compact consumer missing' => ['execution', array_diff_key(self::compactExecution(2), ['consumer-1' => true]), self::scaling(), self::compact(), 'incomplete; missing consumer-1.'];
        yield 'split consumer taking both queues' => ['execution', ['consumer-0' => [self::BOTH_QUEUES, ['consumer', 'scheduled-consumer']], 'native' => [self::NATIVE, ['native']]], self::fixed(), self::split(), 'Worker consumer-0 runs consumer, scheduled-consumer; the layout assigns consumer.'];
        yield 'compact consumer on async alone' => ['execution', ['consumer-0' => [self::ASYNC, ['consumer']], 'native' => [self::NATIVE, ['native']]], self::fixed(), self::compact(), 'Worker consumer-0 runs consumer; the layout assigns consumer, scheduled-consumer.'];
        yield 'second compact consumer taking the scheduler queue' => ['execution', self::compactExecution(1) + ['consumer-1' => [self::BOTH_QUEUES, ['consumer', 'scheduled-consumer']]], self::scaling(), self::compact(), 'claimed twice: scheduled-consumer.'];
        yield 'compact consumer naming async first' => ['execution', ['consumer-0' => [['messenger:consume', 'async', 'scheduler'], ['consumer', 'scheduled-consumer']], 'native' => [self::NATIVE, ['native']]], self::fixed(), self::compact(), 'unexpected transports.'];
        yield 'control-loops claiming fewer roles than it runs' => ['control', ['control-loops' => [self::CONTROL_LOOPS, ['relay', 'scheduler']]], self::fixed(), self::compact(), 'roles differ from its program.'];
        yield 'process claiming one role twice' => ['control', ['relay' => [self::RELAY, ['relay', 'relay']]] + self::splitControl(), self::fixed(), self::split(), 'roles differ from its program.'];
        yield 'process without roles' => ['control', ['relay' => [self::RELAY, []]] + self::splitControl(), self::fixed(), self::split(), 'roles differ from its program.'];
    }

    /** @param array<string,array{list<string>,list<string>}> $workers */
    #[DataProvider('rejectedRoleSets')]
    public function testRoleSetsOutsideTheLayoutFailReadiness(string $unit, array $workers, WorkerAutoscalingProfile $profile, DeploymentProfile $deployment, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        self::verify($unit, self::processes($unit, $workers, $profile, $deployment), $profile, $deployment);
    }

    public function testMissingDuplicateForeignStaleAndReparentedChildrenAreRejected(): void
    {
        foreach (['missing', 'duplicate', 'foreign', 'epoch', 'unit', 'profile', 'deployment-profile', 'deployment-settings', 'transport', 'reparented', 'zombie', 'dead', 'legacy-dead', 'stopped', 'tracing-stop', 'consumer-name'] as $kind) {
            $processes = self::processes('execution', self::splitExecution(1), self::fixed());
            match ($kind) {
                'missing' => array_pop($processes),
                'duplicate' => $processes[] = $processes[0],
                'foreign' => $processes[0]['environment'] = str_replace('readiness.baander.app', 'foreign.baander.app', $processes[0]['environment']),
                'epoch' => $processes[0]['environment'] = str_replace('LEASE_EPOCH=3', 'LEASE_EPOCH=2', $processes[0]['environment']),
                'unit' => $processes[0]['environment'] = str_replace('UNIT=execution', 'UNIT=control', $processes[0]['environment']),
                'profile' => $processes[0]['environment'] = str_replace('AUTOSCALING_PROFILE=', 'UNRECOGNIZED_PROFILE=', $processes[0]['environment']),
                'deployment-profile' => $processes[0]['environment'] = str_replace('BAANDER_DEPLOYMENT_PROFILE=', 'MISSING_DEPLOYMENT_PROFILE=', $processes[0]['environment']),
                'deployment-settings' => $processes[0]['environment'] = str_replace(
                    'BAANDER_DEPLOYMENT_PROFILE=' . self::split()->toJson(),
                    'BAANDER_DEPLOYMENT_PROFILE=' . new DeploymentProfile(webWorkers: 8)->toJson(),
                    $processes[0]['environment'],
                ),
                'transport' => $processes[0]['command'][] = 'scheduler',
                'reparented' => $processes[0]['status'] = "PPid:\t22\nState:\tS (sleeping)\n",
                'zombie' => $processes[0]['status'] = "PPid:\t1\nState:\tZ (zombie)\n",
                'dead' => $processes[0]['status'] = "PPid:\t1\nState:\tX (dead)\n",
                'legacy-dead' => $processes[0]['status'] = "PPid:\t1\nState:\tx (dead)\n",
                'stopped' => $processes[0]['status'] = "PPid:\t1\nState:\tT (stopped)\n",
                'tracing-stop' => $processes[0]['status'] = "PPid:\t1\nState:\tt (tracing stop)\n",
                'consumer-name' => $processes[0]['environment'] = str_replace('MESSENGER_CONSUMER_NAME=worker-', 'MESSENGER_CONSUMER_NAME=foreign-', $processes[0]['environment']),
            };
            $rejected = false;
            try {
                self::verify('execution', $processes, self::fixed());
            } catch (RuntimeException) {
                $rejected = true;
            }
            self::assertTrue($rejected, $kind . ' readiness accepted');
        }
    }

    public function testEachWorkerCarriesTheObservedPidAndItsLaunchIdentity(): void
    {
        $processes = self::processes('execution', self::compactExecution(1), self::fixed(), self::compact());
        $lease = self::lease();
        self::assertSame([
            'consumer-0' => ['pid' => 4100, 'identity' => ['deploymentId' => $lease->namespace, 'supervisorBootId' => $lease->bootId, 'workerId' => 'consumer-0', 'generation' => 2]],
            'native' => ['pid' => 4101, 'identity' => ['deploymentId' => $lease->namespace, 'supervisorBootId' => $lease->bootId, 'workerId' => 'native', 'generation' => 2]],
        ], WorkerReadinessObservation::verifyProcesses($processes, $lease, 'execution', self::fixed(), self::HOME, self::compact()));
    }

    /** @return iterable<string,array{float,string}> */
    public static function stalledEndpoints(): iterable
    {
        yield 'control endpoint that never answers' => [-1.0, 'control'];
        yield 'execution endpoint that never answers' => [-1.0, 'execution'];
        yield 'control endpoint answering each call just inside its old one-second timeout' => [0.9, 'control'];
        yield 'execution endpoint answering each call just inside its old one-second timeout' => [0.9, 'execution'];
    }

    /** The connect and every call share the observation's deadline, so a stalled endpoint ends it there. */
    #[DataProvider('stalledEndpoints')]
    public function testAStalledRedisEndpointEndsTheObservationAtItsDeadline(float $replyDelay, string $unit): void
    {
        $server = new StalledRedisServer($replyDelay);
        $started = hrtime(true) / 1e9;
        try {
            self::probeDependencies($server->url, $unit, $started + WorkerReadinessObservation::DEADLINE_SECONDS);
            self::fail('A stalled endpoint passed the observation.');
        } catch (RedisException|RuntimeException) {
        }
        $elapsed = hrtime(true) / 1e9 - $started;
        self::assertLessThan(WorkerReadinessObservation::DEADLINE_SECONDS + 0.25, $elapsed);
        self::assertGreaterThan(WorkerReadinessObservation::DEADLINE_SECONDS - 0.25, $elapsed);
    }

    public function testAnswersInsideTheDeadlinePassTheDependencyCheck(): void
    {
        $server = new StalledRedisServer(0.0);
        self::probeDependencies($server->url, 'control', hrtime(true) / 1e9 + WorkerReadinessObservation::DEADLINE_SECONDS);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exceeded its deadline');
        self::probeDependencies($server->url, 'control', hrtime(true) / 1e9);
    }

    public function testDescendantsCarryingInheritedRolesAreNotWorkerProcesses(): void
    {
        $processes = self::processes('control', self::compactControl(), self::fixed(), self::compact());
        $child = $processes[0];
        $child['command'] = ['/usr/local/bin/php', self::HOME . '/bin/worker-media-job.php'];
        $child['status'] = "PPid:\t40\nState:\tS (sleeping)\n";
        self::assertSame(['control-loops' => 2], self::verify('control', [...$processes, $child], self::fixed(), self::compact()));
    }

    /**
     * @param list<array{pid:int,command:list<string>,status:string,environment:string}> $processes
     * @return array<string,int> Worker ID to generation.
     */
    private static function verify(string $unit, array $processes, WorkerAutoscalingProfile $profile, ?DeploymentProfile $deployment = null, string $home = self::HOME): array
    {
        return array_map(static fn (array $worker): int => $worker['identity']['generation'],
            WorkerReadinessObservation::verifyProcesses($processes, self::lease(), $unit, $profile, $home, $deployment ?? self::split()));
    }

    /** The observation's Redis step for a complete fixed split unit whose endpoints are both the given URL. */
    private static function probeDependencies(string $url, string $unit, float $deadline): void
    {
        $layout = WorkerReadinessObservation::layout($unit, self::fixed(), self::split());
        $lease = self::lease();
        $workers = [];
        foreach (array_keys($layout) as $id) {
            $workers[$id] = ['pid' => 4100, 'identity' => ['deploymentId' => $lease->namespace, 'supervisorBootId' => $lease->bootId, 'workerId' => $id, 'generation' => 1]];
        }
        (new \ReflectionMethod(WorkerReadinessObservation::class, 'dependencies'))
            ->invoke(null, ['REDIS_URL' => $url, 'MESSENGER_TRANSPORT_DSN' => $url . '/messages'], $unit, $layout, $lease, $workers, $deadline);
    }

    /**
     * Each worker ID maps to its program arguments after the PHP binary and the roles its launch
     * carries.
     *
     * @param array<string,array{list<string>,list<string>}> $workers
     * @return list<array{pid:int,command:list<string>,status:string,environment:string}>
     */
    private static function processes(string $unit, array $workers, WorkerAutoscalingProfile $profile, ?DeploymentProfile $deployment = null): array
    {
        $lease = self::lease();
        $processes = [];
        foreach ($workers as $id => [$command, $roles]) {
            $environment = ['BAANDER_WORKER_NAMESPACE=' . $lease->namespace, 'BAANDER_WORKER_BOOT_ID=' . $lease->bootId,
                'BAANDER_WORKER_LEASE_EPOCH=3', 'BAANDER_WORKER_UNIT=' . $unit, 'BAANDER_WORKER_ID=' . $id,
                'BAANDER_WORKER_ROLES=' . implode(',', $roles),
                'BAANDER_DEPLOYMENT_PROFILE=' . ($deployment ?? self::split())->toJson(),
                'BAANDER_WORKER_GENERATION=2', 'BAANDER_WORKER_AUTOSCALING_PROFILE=' . $profile->toJson()];
            if ($roles !== ['native']) {
                $environment[] = 'MESSENGER_CONSUMER_NAME=worker-' . substr(hash('xxh128', $lease->namespace), 0, 16) . '-' . $lease->bootId . '-' . $id . '-2';
            }
            $processes[] = ['pid' => 4100 + count($processes), 'command' => ['/usr/local/bin/php', ...$command], 'status' => "PPid:\t1\nState:\tS (sleeping)\n", 'environment' => implode("\0", $environment) . "\0"];
        }
        return $processes;
    }

    /** @return array<string,array{list<string>,list<string>}> */
    private static function splitControl(): array
    {
        return ['relay' => [self::RELAY, ['relay']], 'scheduler' => [self::SCHEDULER, ['scheduler']], 'media' => [self::MEDIA, ['media']]];
    }

    /** @return array<string,array{list<string>,list<string>}> */
    private static function compactControl(): array
    {
        return ['control-loops' => [self::CONTROL_LOOPS, ['relay', 'scheduler', 'media']]];
    }

    /** @return array<string,array{list<string>,list<string>}> */
    private static function autoscaler(): array
    {
        return ['autoscaler' => [self::AUTOSCALER, ['autoscaler']]];
    }

    /** @return array<string,array{list<string>,list<string>}> */
    private static function splitExecution(int $consumers): array
    {
        $workers = [];
        for ($slot = 0; $slot < $consumers; ++$slot) {
            $workers['consumer-' . $slot] = [self::ASYNC, ['consumer']];
        }
        return $workers + ['scheduled-consumer' => [self::SCHEDULED, ['scheduled-consumer']], 'native' => [self::NATIVE, ['native']]];
    }

    /** @return array<string,array{list<string>,list<string>}> */
    private static function compactExecution(int $consumers): array
    {
        $workers = ['consumer-0' => [self::BOTH_QUEUES, ['consumer', 'scheduled-consumer']]];
        for ($slot = 1; $slot < $consumers; ++$slot) {
            $workers['consumer-' . $slot] = [self::ASYNC, ['consumer']];
        }
        return $workers + ['native' => [self::NATIVE, ['native']]];
    }

    private static function fixed(): WorkerAutoscalingProfile
    {
        return new WorkerAutoscalingProfile();
    }

    private static function scaling(): WorkerAutoscalingProfile
    {
        return new WorkerAutoscalingProfile(maximumConcurrency: 2);
    }

    private static function split(): DeploymentProfile
    {
        return new DeploymentProfile();
    }

    private static function compact(): DeploymentProfile
    {
        return new DeploymentProfile(workerLayout: 'compact');
    }

    private static function lease(): DeploymentLease
    {
        return new DeploymentLease('readiness.baander.app', str_repeat('a', 32), 3);
    }
}
