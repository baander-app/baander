<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Application\DTO\WorkerRuntimeConfiguration;
use App\Shared\Infrastructure\Messaging\AsyncWorkloadCatalog;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\LeaseAgentProcess;
use App\Shared\Infrastructure\Worker\LeaseAuthority;
use App\Shared\Infrastructure\Worker\LeasedWorkerRuntime;
use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use App\Shared\Infrastructure\Worker\WorkerDefinition;
use App\Shared\Infrastructure\Worker\WorkerLaunchIdentity;
use App\Shared\Infrastructure\Worker\WorkerSupervisorRunner;
use App\Tests\Fixtures\Messaging\MessengerConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerSupervisorRunnerTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previousServer;

    /** @var list<resource> */
    private array $outputs = [];

    /** @var array<int, WorkerDefinition> */
    private array $relayDefinitions = [];

    protected function setUp(): void
    {
        $this->previousServer = $_SERVER;
        $_SERVER['REDIS_URL'] = 'redis://redis.baander.app';
        $_SERVER['MESSENGER_TRANSPORT_DSN'] = 'redis://redis.baander.app/messages';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->previousServer;
        array_map(fclose(...), $this->outputs);
    }

    public function testReceiversTheRunnerChecksAreTheReceiversTheMessengerConfigurationDefines(): void
    {
        $runner = new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $receivers = (new \ReflectionMethod($runner, 'receivers'))->invoke($runner);
        $container = MessengerConfiguration::container();
        $catalog = new AsyncWorkloadCatalog($container->getParameter('app.messenger.workloads'), $container->getParameter('app.messenger.transport_policies'));
        self::assertSame(['async', 'scheduler'], $receivers);
        self::assertSame($catalog->receivers(), $receivers);
        $transports = array_keys(MessengerConfiguration::messenger()['transports']);
        self::assertSame($receivers, array_diff($transports, ['failed']) |> array_values(...));
    }

    #[DataProvider('profileCeilings')]
    public function testSupervisorAdmitsEveryRoleUpToTheProfileDerivedCeiling(string $unit, DeploymentProfile $profile, int $concurrency, int $consoleMiB, int $ceiling): void
    {
        $project = dirname(__DIR__, 5);
        $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $autoscaling = new WorkerAutoscalingProfile(maximumConcurrency: $concurrency);
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), $unit,
            $consoleMiB * 1024 * 1024, '/tmp/baander-worker-locks', '/run/baander-worker', $profile, $autoscaling);
        $definitions = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration);
        $processes = 1;
        foreach ($definitions as $definition) {
            $processes += 1 + $definition->descendantProcessReservation;
            self::assertContains('memory_limit=' . $profile->phpHeapMiB() . 'M', $definition->argv);
        }
        self::assertSame($ceiling, $configuration->childProcessCeiling);
        self::assertSame($ceiling, $processes, 'The fixed roles and their descendants fill the ceiling exactly.');
        $launcher = static fn (): WorkerChildProcess => throw new \LogicException('Admission only.');
        $authority = new LeaseAuthority($configuration->namespace, $configuration->bootId, 30, 10, 1);
        new LeasedWorkerRuntime($definitions, $configuration->childProcessCeiling, $authority, $launcher,
            static fn (): LeaseAgentProcess => throw new \LogicException('Admission only.'));
        try {
            new LeasedWorkerRuntime($definitions, $configuration->childProcessCeiling - 1, $authority, $launcher,
                static fn (): LeaseAgentProcess => throw new \LogicException('Admission only.'));
            self::fail('A ceiling below the fixed roles and their descendants was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('process', $error->getMessage());
        }
    }

    /** @return iterable<string,array{string,DeploymentProfile,int,int,int}> */
    public static function profileCeilings(): iterable
    {
        yield 'transcode control at eight and twelve' => ['control', new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12), 1, 0, 4 + 20 + 1];
        yield 'transcode execution with four consumers and a console' => ['execution', new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12), 4, 320, 5 * 2 + 1 + 1];
        yield 'remux control' => ['control', new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), 1, 0, 4 + 2 + 1];
        yield 'remux execution' => ['execution', new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), 1, 0, 2 * 2 + 1];
    }

    public function testRemuxMediaReservesItsTwoChildSlots(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control',
            0, '/tmp/baander-worker-locks', '/run/baander-worker', deploymentProfile: new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2));
        $definitions = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration);
        $media = array_values(array_filter($definitions, static fn ($definition): bool => $definition->id === 'media'))[0];
        self::assertSame(2, $media->descendantProcessReservation);
    }

    public function testResolvedEnvironmentRejectsConsumerOverrideWithoutExposingCredentials(): void
    {
        $previous = $_SERVER;
        try {
            $_SERVER['REDIS_URL'] = 'redis://redis.baander.app';
            $_SERVER['MESSENGER_TRANSPORT_DSN'] = 'redis://default:private-password@redis.baander.app/messages/baander/fixed';
            $runner = new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
            try {
                (new \ReflectionMethod($runner, 'environment'))->invoke($runner);
                self::fail('Resolved transport identity override was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('MESSENGER_TRANSPORT_DSN', $error->getMessage());
                self::assertStringNotContainsString('private-password', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        } finally {
            $_SERVER = $previous;
        }
    }

    public function testFreshDotenvCannotOverwriteExplicitChildIdentityFromInheritedParentMarker(): void
    {
        $project = dirname(__DIR__, 5);
        $path = tempnam(sys_get_temp_dir(), 'baander-worker-dotenv-');
        self::assertIsString($path);
        file_put_contents($path, "MESSENGER_CONSUMER_NAME=dotenv-default.baander.app\nBAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES=999999999\n");
        $previousEnv = $_ENV;
        $previousServer = $_SERVER;
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        $child = null;
        try {
            $_ENV['SYMFONY_DOTENV_VARS'] = 'MESSENGER_CONSUMER_NAME,BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES';
            $_SERVER['SYMFONY_DOTENV_VARS'] = 'MESSENGER_CONSUMER_NAME,BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES';
            $_ENV['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES'] = '999999999';
            $_SERVER['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES'] = '999999999';
            $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
            $environment = (new \ReflectionMethod($runner, 'environment'))->invoke($runner);
            $expected = 'worker-namespace-boot-consumer-1';
            $environment['MESSENGER_CONSUMER_NAME'] = $expected;
            $code = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
(new \Symfony\Component\Dotenv\Dotenv())->usePutenv()->load($argv[2]);
echo $_ENV['MESSENGER_CONSUMER_NAME'];
echo ':' . $_ENV['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES'];
PHP;
            $child = WorkerChildProcess::start([PHP_BINARY, '-r', $code, '--', $project, $path], $project, $stdout, $stderr, $environment);
            $deadline = hrtime(true) / 1e9 + 5;
            while ($child->poll(hrtime(true) / 1e9)) {
                if (hrtime(true) / 1e9 >= $deadline) {
                    $child->requestStop(hrtime(true) / 1e9, 0);
                    self::fail('Fresh Dotenv subprocess did not exit within five seconds.');
                }
                usleep(1000);
            }
            $diagnostic = file_get_contents(stream_get_meta_data($stderr)['uri'], false, null, 0, 4096);
            self::assertSame(0, $child->exitCode(), $diagnostic === false ? 'Cannot read Dotenv diagnostics.' : $diagnostic);
            self::assertSame($expected . ':0', file_get_contents(stream_get_meta_data($stdout)['uri'], false, null, 0, 4096));
        } finally {
            unset($child);
            $_ENV = $previousEnv;
            $_SERVER = $previousServer;
            fclose($stdout);
            fclose($stderr);
            unlink($path);
        }
    }

    public function testConsoleReservationIsGrantedOnlyToScheduledConsumerAndDisabledByDefault(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $environment = ['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES' => '999999999'];
        $method = new \ReflectionMethod($runner, 'roleEnvironment');
        foreach ([0, 320 * 1024 * 1024] as $reservation) {
            $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', $reservation, '/tmp/baander-worker-locks', '/run/baander-worker', new DeploymentProfile());
            foreach (['consumer', 'scheduled-consumer', 'relay', 'scheduler', 'media'] as $role) {
                $definition = new WorkerDefinition($role, [PHP_BINARY, '-r', 'exit(0);'], $project);
                $granted = $method->invoke($runner, $environment, $definition, $configuration);
                self::assertSame((string) ($role === 'scheduled-consumer' ? $reservation : 0), $granted['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES']);
            }
        }
    }

    public function testResolvedBooleanDebugOverridesInheritedTextWithCanonicalValue(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $previous = $_SERVER;
        try {
            foreach ([false => '0', true => '1'] as $debug => $expected) {
                $_SERVER['APP_DEBUG'] = (bool) $debug;
                $environment = (new \ReflectionMethod($runner, 'environment'))->invoke($runner);
                self::assertSame($expected, $environment['APP_DEBUG']);
            }
        } finally {
            $_SERVER = $previous;
        }
    }

    public function testPrivateSchedulerEntryPointPreservesInheritedConfigurationAndRedactsFailures(): void
    {
        $project = dirname(__DIR__, 5);
        $directory = sys_get_temp_dir() . '/baander-scheduler-entry-' . bin2hex(random_bytes(8));
        mkdir($directory . '/bin', 0700, true);
        mkdir($directory . '/vendor', 0700);
        copy($project . '/bin/worker-scheduler.php', $directory . '/bin/worker-scheduler.php');
        file_put_contents($directory . '/.env', "APP_ENV=dotenv-baander-app\nAPP_DEBUG=1\nBAANDER_WORKER_ID=consumer\n");
        $stub = <<<'PHP'
<?php
namespace App {
    class Kernel {
        public function __construct(public string $environment, public bool $debug) { $GLOBALS['testKernel'] = $this; }
        public function boot(): void {}
        public function shutdown(): void {}
        public function getContainer(): object {
            return new class {
                public function get(string $alias): object {
                    if ($alias !== 'scheduler.worker_runner') { throw new \RuntimeException('Unexpected alias.'); }
                    return new \App\Scheduler\Infrastructure\Process\SchedulerWorkerRunner();
                }
            };
        }
    }
}
namespace App\Scheduler\Infrastructure\Process {
    class SchedulerWorkerRunner {
        public function runUntilSignalled(): void {
            if (getenv('BAANDER_TEST_FAIL') === '1') { throw new \RuntimeException('private-database-password'); }
            echo json_encode([$GLOBALS['testKernel']->environment, $GLOBALS['testKernel']->debug,
                getenv('BAANDER_WORKER_ID'), getenv('BAANDER_WORKER_GENERATION'), getenv('BAANDER_WORKER_LEASE_EPOCH')], JSON_THROW_ON_ERROR);
        }
    }
}
namespace { require __AUTOLOAD__; }
PHP;
        $autoloadLiteral = var_export($project . '/vendor/autoload.php', true);
        file_put_contents($directory . '/vendor/autoload.php', str_replace('__AUTOLOAD__', $autoloadLiteral, $stub));
        try {
            foreach (['success', 'runner failure', 'wrong role'] as $scenario) {
                $stdout = tmpfile();
                $stderr = tmpfile();
                self::assertIsResource($stdout);
                self::assertIsResource($stderr);
                $child = null;
                try {
                    $environment = ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'DATABASE_URL' => 'private-database-password',
                        'BAANDER_WORKER_NAMESPACE' => 'worker.baander.app', 'BAANDER_WORKER_BOOT_ID' => str_repeat('a', 32),
                        'BAANDER_WORKER_ID' => $scenario === 'wrong role' ? 'consumer' : 'scheduler',
                        'BAANDER_WORKER_GENERATION' => '7', 'BAANDER_WORKER_LEASE_EPOCH' => '42',
                        'BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES' => '0', 'BAANDER_TEST_FAIL' => $scenario === 'runner failure' ? '1' : '0'];
                    $child = WorkerChildProcess::start([PHP_BINARY, $directory . '/bin/worker-scheduler.php'], $directory, $stdout, $stderr, $environment);
                    $deadline = hrtime(true) / 1e9 + 5;
                    while ($child->poll(hrtime(true) / 1e9)) {
                        if (hrtime(true) / 1e9 >= $deadline) {
                            $child->requestStop(hrtime(true) / 1e9, 0);
                            self::fail('Private scheduler subprocess did not exit within five seconds.');
                        }
                        usleep(1000);
                    }
                    $output = file_get_contents(stream_get_meta_data($stdout)['uri']);
                    $diagnostic = file_get_contents(stream_get_meta_data($stderr)['uri']);
                    self::assertIsString($output);
                    self::assertIsString($diagnostic);
                    self::assertStringNotContainsString('private-database-password', $output . $diagnostic);
                    if ($scenario === 'success') {
                        self::assertSame(0, $child->exitCode(), $diagnostic);
                        self::assertSame(['prod', false, 'scheduler', '7', '42'], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
                        self::assertSame('', $diagnostic);
                    } else {
                        self::assertSame(1, $child->exitCode());
                        self::assertSame('', $output);
                        self::assertSame("Scheduler worker failed; supervisor reconciliation is required.\n", $diagnostic);
                    }
                } finally {
                    unset($child);
                    fclose($stdout);
                    fclose($stderr);
                }
            }
        } finally {
            unlink($directory . '/bin/worker-scheduler.php');
            unlink($directory . '/vendor/autoload.php');
            unlink($directory . '/.env');
            rmdir($directory . '/bin');
            rmdir($directory . '/vendor');
            rmdir($directory);
        }
    }

    public function testSchedulerLaunchEnvironmentUsesCurrentCommittedEpochAndGeneration(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control', 0, '/tmp/baander-worker-locks', '/run/baander-worker', new DeploymentProfile());
        $definition = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration)[1];
        $identity = new WorkerLaunchIdentity($configuration->namespace, $configuration->bootId, 'scheduler', 7);
        $authority = new LeaseAuthority($configuration->namespace, $configuration->bootId, 30, 10, 1);
        $method = new \ReflectionMethod($runner, 'childEnvironment');
        try {
            $method->invoke($runner, [], $definition, $configuration, $identity, $authority, 10.0);
            self::fail('An uncommitted lease must not grant scheduler admission.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('committed', $error->getMessage());
        }
        $request = $authority->request(10.0);
        self::assertNotNull($request);
        self::assertTrue($authority->accept($request['sequence'], new DeploymentLease($configuration->namespace, $configuration->bootId, 42), 11.0));
        $environment = $method->invoke($runner, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'BAANDER_WORKER_LEASE_EPOCH' => '999',
            'BAANDER_WORKER_GENERATION' => '999', 'BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES' => '999'], $definition, $configuration, $identity, $authority, 12.0);
        self::assertSame($configuration->namespace, $environment['BAANDER_WORKER_NAMESPACE']);
        self::assertSame($configuration->bootId, $environment['BAANDER_WORKER_BOOT_ID']);
        self::assertSame('scheduler', $environment['BAANDER_WORKER_ID']);
        self::assertSame('scheduler', $environment['BAANDER_WORKER_ROLES']);
        self::assertSame('7', $environment['BAANDER_WORKER_GENERATION']);
        self::assertSame('42', $environment['BAANDER_WORKER_LEASE_EPOCH']);
        self::assertSame('0', $environment['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES']);
        self::assertSame('prod', $environment['APP_ENV']);
        self::assertSame('0', $environment['APP_DEBUG']);
        $authority->revoke(13.0);
        $this->expectException(\RuntimeException::class);
        $method->invoke($runner, [], $definition, $configuration, $identity, $authority, 14.0);
    }

    public function testConsumerIdentityIsDistinctAcrossDeploymentsBootsAndGenerations(): void
    {
        $runner = new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $names = [];
        foreach ([['one.baander.app', 'a', 1], ['two.baander.app', 'a', 1], ['one.baander.app', 'b', 1], ['one.baander.app', 'a', 2]] as [$namespace, $boot, $generation]) {
            $configuration = new WorkerRuntimeConfiguration($namespace, str_repeat($boot, 32), 'execution', 0, '/tmp/baander-worker-locks', '/run/baander-worker', new DeploymentProfile());
            $definition = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration)[0];
            $identity = new WorkerLaunchIdentity($namespace, $configuration->bootId, 'consumer-0', $generation);
            $authority = new LeaseAuthority($namespace, $configuration->bootId, 30, 10, 1);
            $request = $authority->request(10.0);
            self::assertNotNull($request);
            self::assertTrue($authority->accept($request['sequence'], new DeploymentLease($namespace, $configuration->bootId, 42), 11.0));
            $environment = (new \ReflectionMethod($runner, 'childEnvironment'))->invoke($runner, [], $definition, $configuration, $identity, $authority, 12.0);
            $names[] = $environment['MESSENGER_CONSUMER_NAME'];
            self::assertSame($namespace, $environment['BAANDER_WORKER_NAMESPACE']);
            self::assertSame($configuration->bootId, $environment['BAANDER_WORKER_BOOT_ID']);
            self::assertSame((string) $generation, $environment['BAANDER_WORKER_GENERATION']);
            self::assertSame('consumer', $environment['BAANDER_WORKER_ROLES']);
        }
        self::assertCount(4, array_unique($names));
    }

    public function testRolesAndReceiversAreSeparatedAcrossUnits(): void
    {
        $runner = new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $definitions = new \ReflectionMethod($runner, 'definitions');
        $control = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control', 0, '/tmp/locks', '/run/baander-worker', new DeploymentProfile());
        self::assertSame(['relay', 'scheduler', 'media', 'autoscaler'], array_column($definitions->invoke($runner, $control), 'id'));
        $controlRoles = $definitions->invoke($runner, $control);
        self::assertSame([PHP_BINARY, '-d', 'memory_limit=256M', dirname(__DIR__, 5) . '/bin/worker-scheduler.php'], $controlRoles[1]->argv);
        self::assertSame([0, 0, 20, 0], array_column($controlRoles, 'descendantProcessReservation'));
        self::assertSame([['relay'], ['scheduler'], ['media'], ['autoscaler']], array_column($controlRoles, 'roles'));
        $execution = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', 320 * 1024 * 1024, '/tmp/locks', '/run/baander-worker', new DeploymentProfile());
        $roles = $definitions->invoke($runner, $execution);
        self::assertSame([1, 2], array_column($roles, 'descendantProcessReservation'));
        self::assertSame(['consumer-0', 'scheduled-consumer'], array_column($roles, 'id'));
        self::assertSame([['consumer'], ['scheduled-consumer']], array_column($roles, 'roles'));
        self::assertContains('async', $roles[0]->argv);
        self::assertNotContains('scheduler', $roles[0]->argv);
        self::assertContains('scheduler', $roles[1]->argv);
        self::assertNotContains('async', $roles[1]->argv);
        $environment = new \ReflectionMethod($runner, 'roleEnvironment');
        self::assertSame('0', $environment->invoke($runner, [], $roles[0], $execution)['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES']);
        self::assertSame((string) (320 * 1024 * 1024), $environment->invoke($runner, [], $roles[1], $execution)['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES']);
    }

    public function testEveryResidentSlotIsAnOrdinaryConsumer(): void
    {
        $runner = new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $profile = new WorkerAutoscalingProfile(maximumConcurrency: 4);
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution',
            320 * 1024 * 1024, '/tmp/locks', '/run/baander-worker', new DeploymentProfile(), $profile);
        $roles = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration);
        self::assertSame(['consumer-0', 'consumer-1', 'consumer-2', 'consumer-3', 'scheduled-consumer'], array_column($roles, 'id'));
        foreach (array_slice($roles, 0, 4) as $role) {
            self::assertSame(1, $role->descendantProcessReservation);
            self::assertContains('async', $role->argv);
        }
    }

    public function testRelayExitingCleanlyAtItsTimeLimitRestartsAndKeepsTheUnitUp(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->relayRuntime('exit(0);', $now, $launches);
        $runtime->tick();
        $this->awaitExit($runtime, $now);
        self::assertSame([], $this->failures($runner, $runtime));
        self::assertSame('backoff', $runtime->snapshot()['relay']['state']);
        $now = $runtime->snapshot()['relay']['restartAt'];
        $runtime->tick();
        self::assertSame(2, $launches);
        self::assertSame(2, $runtime->snapshot()['relay']['identity']['generation'] ?? null);
        self::assertSame([], $this->failures($runner, $runtime));
        self::assertNull($runtime->failureCode());
    }

    public function testRelayCrashStillDrainsTheUnit(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->relayRuntime('exit(3);', $now, $launches);
        $runtime->tick();
        $this->awaitExit($runtime, $now);
        self::assertSame([['id' => 'relay', 'state' => 'awaiting_containment', 'exitCode' => 3, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime));
        $runtime->tick();
        self::assertSame(1, $launches);
    }

    public function testCleanExitsBeyondTheRestartBudgetDrainTheUnit(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->relayRuntime('exit(0);', $now, $launches);
        $runtime->tick();
        // The default policy allows five restarts in sixty seconds; the sixth clean exit exhausts it.
        for ($restart = 1; $restart <= 5; ++$restart) {
            $this->awaitExit($runtime, $now);
            self::assertSame([], $this->failures($runner, $runtime), 'Clean exit ' . $restart . ' is within the budget.');
            $now = $runtime->snapshot()['relay']['restartAt'];
            $runtime->tick();
            self::assertSame($restart + 1, $launches);
        }
        self::assertLessThan(10.0 + 60.0, $now);
        $this->awaitExit($runtime, $now);
        self::assertSame([['id' => 'relay', 'state' => 'exhausted', 'exitCode' => 0, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime));
    }

    public function testCleanExitOfARoleWithDescendantsStillDrainsTheUnit(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->relayRuntime('exit(0);', $now, $launches, descendants: 1);
        $runtime->tick();
        $this->awaitExit($runtime, $now);
        self::assertSame([['id' => 'relay', 'state' => 'awaiting_containment', 'exitCode' => 0, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime));
    }

    private function failureRunner(): WorkerSupervisorRunner
    {
        return new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
    }

    /**
     * The supervisor loop's failure pass for one tick.
     *
     * @return mixed The roles whose state drains the unit.
     */
    private function failures(WorkerSupervisorRunner $runner, LeasedWorkerRuntime $runtime): mixed
    {
        $definitions = ['relay' => $this->relayDefinitions[spl_object_id($runtime)]];
        (new \ReflectionMethod($runner, 'confirmCleanExits'))->invoke($runner, $runtime, $definitions);
        return (new \ReflectionMethod($runner, 'failedWorkers'))->invoke($runner, $runtime);
    }

    /** A control runtime holding authority with only a relay whose child runs $code. */
    private function relayRuntime(string $code, float &$now, int &$launches, int $descendants = 0): LeasedWorkerRuntime
    {
        $relay = new WorkerDefinition('relay', [PHP_BINARY, '-r', $code], dirname(__DIR__, 5), descendantProcessReservation: $descendants);
        $authority = new LeaseAuthority('worker.baander.app', str_repeat('a', 32), 600, 10, 1);
        $request = $authority->request($now);
        self::assertNotNull($request);
        self::assertTrue($authority->accept($request['sequence'], new DeploymentLease('worker.baander.app', str_repeat('a', 32), 42), $now));
        $output = $this->childOutput();
        $runtime = new LeasedWorkerRuntime(
            [$relay],
            2 + $descendants,
            $authority,
            static function (WorkerDefinition $definition) use (&$launches, $output): WorkerChildProcess {
                ++$launches;
                return WorkerChildProcess::start($definition->argv, $definition->directory, $output, $output);
            },
            static fn (): LeaseAgentProcess => throw new \LogicException('No lease renewal is due.'),
            static function () use (&$now): float {
                return $now;
            },
        );
        $this->relayDefinitions[spl_object_id($runtime)] = $relay;
        return $runtime;
    }

    /** Ticks until the relay's current child has been reaped. */
    private function awaitExit(LeasedWorkerRuntime $runtime, float &$now): void
    {
        $deadline = microtime(true) + 5;
        do {
            usleep(2000);
            $now += 0.001;
            $runtime->tick();
            if (microtime(true) >= $deadline) {
                self::fail('The relay child did not exit within five seconds.');
            }
        } while ($runtime->snapshot()['relay']['pid'] !== null);
    }

    /** @return resource */
    private function childOutput(): mixed
    {
        $output = tmpfile();
        self::assertIsResource($output);
        $this->outputs[] = $output;
        return $output;
    }

    public function testNonPidOneInvocationIsRejectedBeforeCreatingLockOrLaunching(): void
    {
        $directory = sys_get_temp_dir() . '/baander-runner-rejected-' . bin2hex(random_bytes(8));
        $project = dirname(__DIR__, 5);
        $code = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$configuration = new \App\Shared\Application\DTO\WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control', 0, $argv[2], '/run/baander-worker', new \App\Shared\Application\DTO\DeploymentProfile());
$runner = new \App\Shared\Infrastructure\Worker\WorkerSupervisorRunner($argv[1], 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
try {
    $runner->run($configuration);
    fwrite(STDERR, 'Uncontained invocation was not rejected.');
    exit(2);
} catch (\RuntimeException $error) {
    echo json_encode(['pid' => getmypid(), 'message' => $error->getMessage(), 'lockAbsent' => !file_exists($argv[2])], JSON_THROW_ON_ERROR);
}
PHP;
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        $child = null;
        try {
            // PHPUnit itself can be deployment PID 1 in the canonical container.
            // The tested invocation is always a fresh, uncontained direct child.
            $child = WorkerChildProcess::start([PHP_BINARY, '-r', $code, '--', $project, $directory], $project, $stdout, $stderr);
            $deadline = hrtime(true) / 1e9 + 5;
            while ($child->poll(hrtime(true) / 1e9)) {
                if (hrtime(true) / 1e9 >= $deadline) {
                    $child->requestStop(hrtime(true) / 1e9, 0);
                    self::fail('Guard subprocess did not exit within five seconds.');
                }
                usleep(1000);
            }
            $diagnostic = file_get_contents(stream_get_meta_data($stderr)['uri'], false, null, 0, 4096);
            self::assertSame(0, $child->exitCode(), $diagnostic === false ? 'Cannot read guard diagnostics.' : $diagnostic);
            $raw = file_get_contents(stream_get_meta_data($stdout)['uri'], false, null, 0, 4096);
            self::assertIsString($raw);
            $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertNotSame(1, $result['pid']);
            self::assertStringContainsString('PID 1', $result['message']);
            self::assertStringNotContainsString('private', $result['message']);
            self::assertTrue($result['lockAbsent']);
            self::assertDirectoryDoesNotExist($directory);
        } finally {
            unset($child);
            fclose($stdout);
            fclose($stderr);
        }
    }
}
