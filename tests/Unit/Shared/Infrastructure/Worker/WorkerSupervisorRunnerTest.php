<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Application\DTO\WorkerRuntimeConfiguration;
use App\Scheduler\Infrastructure\Process\BoundedScheduledConsoleExecutor;
use App\Shared\Infrastructure\Messaging\AsyncWorkloadCatalog;
use App\Shared\Infrastructure\Worker\Autoscaling\AdmissionLedger;
use App\Shared\Infrastructure\Worker\Autoscaling\WorkerAdmissionContext;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\LeaseAgentProcess;
use App\Shared\Infrastructure\Worker\LeaseAuthority;
use App\Shared\Infrastructure\Worker\LeasedWorkerRuntime;
use App\Shared\Infrastructure\Worker\PidNamespaceScan;
use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use App\Shared\Infrastructure\Worker\WorkerDefinition;
use App\Shared\Infrastructure\Worker\WorkerLaunchIdentity;
use App\Shared\Infrastructure\Worker\WorkerPeerHandshake;
use App\Shared\Infrastructure\Worker\WorkerReadinessObservation;
use App\Shared\Infrastructure\Worker\WorkerReadinessRecord;
use App\Shared\Infrastructure\Worker\WorkerReadinessReporter;
use App\Shared\Infrastructure\Worker\WorkerRoles;
use App\Shared\Infrastructure\Worker\WorkerSupervisorRunner;
use App\Tests\Fixtures\Messaging\MessengerConfiguration;
use App\Tests\Support\StalledRedisServer;
use Baander\Core\WorkerReadinessFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Filesystem\Filesystem;

final class WorkerSupervisorRunnerTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previousServer;

    /** @var list<resource> */
    private array $outputs = [];

    /** @var array<int, array<string, WorkerDefinition>> Each test runtime's definitions by worker ID. */
    private array $runtimeDefinitions = [];

    /** @var list<string> IPC directories the readiness tests publish into. */
    private array $ipcDirectories = [];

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
        foreach ($this->ipcDirectories as $directory) {
            array_map(unlink(...), glob($directory . '/' . str_repeat('a', 32) . '/*') ?: []);
            rmdir($directory . '/' . str_repeat('a', 32));
            rmdir($directory);
        }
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
        // One to the given concurrency: an autoscaler runs whenever that is more than one.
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
        // Control: the roles, a child per slot of the size, the page child and the lease helper.
        $transcode = new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12);
        $remux = new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2);
        $compactTranscode = new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12, workerLayout: 'compact');
        $compactRemux = new DeploymentProfile('remux', 1, 2, 1, sharedCopySlots: 1, phpHeapMiB: 128, workerLayout: 'compact');
        yield 'transcode control at one consumer' => ['control', $transcode, 1, 0, 3 + 20 + 1 + 1];
        yield 'transcode control scaling to four consumers' => ['control', $transcode, 4, 0, 4 + 20 + 1 + 1];
        yield 'transcode execution with four consumers and a console' => ['execution', $transcode, 4, 320, 5 * 2 + 1 + 1];
        yield 'remux control' => ['control', $remux, 1, 0, 3 + 2 + 1 + 1];
        yield 'remux execution' => ['execution', $remux, 1, 0, 2 * 2 + 1];
        yield 'compact transcode control at one consumer' => ['control', $compactTranscode, 1, 0, 1 + 20 + 1 + 1];
        yield 'compact transcode control scaling to four consumers' => ['control', $compactTranscode, 4, 0, 2 + 20 + 1 + 1];
        yield 'compact transcode execution with four consumers and a console' => ['execution', $compactTranscode, 4, 320, 4 * 2 + 1 + 1];
        yield 'compact remux control' => ['control', $compactRemux, 1, 0, 1 + 1 + 1 + 1];
        yield 'compact remux execution with a console' => ['execution', $compactRemux, 1, 192, 1 * 2 + 1 + 1];
        yield 'compact remux execution' => ['execution', $compactRemux, 1, 0, 1 * 2 + 1];
    }

    public function testRemuxMediaReservesItsTwoCopySlotsAndThePageSlot(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control',
            0, '/tmp/baander-worker-locks', '/run/baander-worker', deploymentProfile: new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2));
        $definitions = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration);
        $media = array_values(array_filter($definitions, static fn ($definition): bool => $definition->id === 'media'))[0];
        self::assertSame(2 + 1, $media->descendantProcessReservation);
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

    public function testConsoleReservationIsGrantedOnlyToTheScheduledConsumerRoleAndDisabledByDefault(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = new WorkerSupervisorRunner($project, 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $environment = ['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES' => '999999999'];
        $method = new \ReflectionMethod($runner, 'roleEnvironment');
        $scheduled = [
            'scheduled-consumer' => true,
            'consumer-0' => true,
            'consumer-1' => false,
            'relay' => false,
            'scheduler' => false,
            'media' => false,
            'control-loops' => false,
        ];
        $roles = [
            'consumer-0' => [WorkerRoles::CONSUMER, WorkerRoles::SCHEDULED_CONSUMER],
            'consumer-1' => [WorkerRoles::CONSUMER],
            'control-loops' => [WorkerRoles::RELAY, WorkerRoles::SCHEDULER, WorkerRoles::MEDIA],
        ];
        foreach ([0, 320 * 1024 * 1024] as $reservation) {
            $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', $reservation, '/tmp/baander-worker-locks', '/run/baander-worker', new DeploymentProfile());
            foreach ($scheduled as $id => $granted) {
                $definition = new WorkerDefinition($id, [PHP_BINARY, '-r', 'exit(0);'], $project, roles: $roles[$id] ?? null);
                $roleEnvironment = $method->invoke($runner, $environment, $definition, $configuration);
                self::assertSame((string) ($granted ? $reservation : 0), $roleEnvironment['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES'], $id);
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
                        'BAANDER_WORKER_ROLES' => $scenario === 'wrong role' ? 'consumer' : 'scheduler',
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

    /**
     * Readiness derives each consumer's name from the lease on its own; a supervisor that derives
     * it otherwise leaves the execution unit never ready.
     */
    public function testReadinessAcceptsTheConsumerNamesTheSupervisorLaunches(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = $this->failureRunner();
        $deploymentProfile = new DeploymentProfile();
        $autoscaling = new WorkerAutoscalingProfile(maximumConcurrency: 2);
        $configuration = new WorkerRuntimeConfiguration('readiness.baander.app', str_repeat('a', 32), 'execution', 0, '/tmp/baander-worker-locks', '/run/baander-worker',
            $deploymentProfile, $autoscaling);
        $lease = new DeploymentLease($configuration->namespace, $configuration->bootId, 42);
        $authority = new LeaseAuthority($configuration->namespace, $configuration->bootId, 30, 10, 1);
        $request = $authority->request(10.0);
        self::assertNotNull($request);
        self::assertTrue($authority->accept($request['sequence'], $lease, 11.0));
        $supervisor = ['BAANDER_WORKER_NAMESPACE' => $configuration->namespace, 'BAANDER_WORKER_BOOT_ID' => $configuration->bootId, 'BAANDER_WORKER_UNIT' => 'execution',
            'BAANDER_DEPLOYMENT_PROFILE' => $deploymentProfile->toJson(), 'BAANDER_WORKER_AUTOSCALING_PROFILE' => $autoscaling->toJson()];
        $processes = [];
        foreach ((new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration) as $definition) {
            self::assertInstanceOf(WorkerDefinition::class, $definition);
            $identity = new WorkerLaunchIdentity($configuration->namespace, $configuration->bootId, $definition->id, 1);
            $processes[] = self::liveChild($definition->argv, (new \ReflectionMethod($runner, 'childEnvironment'))->invoke($runner, $supervisor, $definition, $configuration, $identity, $authority, 12.0));
        }
        $processes[] = self::liveChild((new \ReflectionMethod($runner, 'nativeCommand'))->invoke($runner, $configuration),
            $supervisor + ['BAANDER_WORKER_LEASE_EPOCH' => '42', 'BAANDER_WORKER_ID' => 'native', 'BAANDER_WORKER_ROLES' => 'native', 'BAANDER_WORKER_GENERATION' => '1']);

        $workers = WorkerReadinessObservation::verifyProcesses($processes, $lease, 'execution', $autoscaling, $project, $deploymentProfile);

        self::assertEqualsCanonicalizing(['consumer-0', 'consumer-1', 'scheduled-consumer', 'native'], array_keys($workers));
    }

    public function testRolesAndReceiversAreSeparatedAcrossUnits(): void
    {
        $runner = new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $definitions = new \ReflectionMethod($runner, 'definitions');
        $control = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control', 0, '/tmp/locks', '/run/baander-worker', new DeploymentProfile(),
            new WorkerAutoscalingProfile(maximumConcurrency: 2));
        self::assertSame(['relay', 'scheduler', 'media', 'autoscaler'], array_column($definitions->invoke($runner, $control), 'id'));
        $controlRoles = $definitions->invoke($runner, $control);
        self::assertSame([PHP_BINARY, '-d', 'memory_limit=256M', dirname(__DIR__, 5) . '/bin/worker-scheduler.php'], $controlRoles[1]->argv);
        self::assertSame([0, 0, 20 + 1, 0], array_column($controlRoles, 'descendantProcessReservation'));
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

    public function testAFixedConsumerCountRunsNoAutoscalerAndAScalingOneRunsIt(): void
    {
        $runner = $this->failureRunner();
        $definitions = new \ReflectionMethod($runner, 'definitions');
        foreach (['split' => ['relay', 'scheduler', 'media'], 'compact' => [WorkerSupervisorRunner::CONTROL_LOOPS]] as $layout => $roles) {
            $profile = new DeploymentProfile(workerLayout: $layout);
            foreach ([[1, 1, false], [2, 2, false], [1, 2, true], [2, 4, true]] as [$minimum, $maximum, $scales]) {
                $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control', 0, '/tmp/locks', '/run/baander-worker', $profile,
                    new WorkerAutoscalingProfile($minimum, $maximum));
                $expected = $scales ? [...$roles, 'autoscaler'] : $roles;
                self::assertSame($expected, array_column($definitions->invoke($runner, $configuration), 'id'), $layout . ' ' . $minimum . '-' . $maximum);
            }
        }
    }

    /**
     * The autoscaler and the native execution daemon run without the kernel and read their role
     * inis; every child that boots the kernel reads the default configuration.
     */
    public function testOnlyTheKernelFreeChildrenStartFromTheirRoleInis(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = $this->failureRunner();
        $definitions = new \ReflectionMethod($runner, 'definitions');
        foreach (['split', 'compact'] as $layout) {
            $profile = new DeploymentProfile(workerLayout: $layout);
            foreach (['control', 'execution'] as $unit) {
                $console = $unit === 'execution' ? 320 * 1024 * 1024 : 0;
                $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), $unit, $console, '/tmp/locks', '/run/baander-worker', $profile,
                    new WorkerAutoscalingProfile(1, 4));
                foreach ($definitions->invoke($runner, $configuration) as $definition) {
                    self::assertInstanceOf(WorkerDefinition::class, $definition);
                    $case = $layout . ' ' . $definition->id;
                    if ($definition->id === 'autoscaler') {
                        self::assertSame([PHP_BINARY, '-n', '-c', '/usr/local/etc/php/roles/autoscaler.ini', '-d', 'memory_limit=256M', $project . '/bin/worker-autoscaler.php'],
                            $definition->argv, $case);
                    } else {
                        self::assertSame([PHP_BINARY, '-d', 'memory_limit=256M'], array_slice($definition->argv, 0, 3), $case);
                        self::assertNotContains('-n', $definition->argv, $case);
                        self::assertNotContains('-c', $definition->argv, $case);
                    }
                }
            }
        }
        $execution = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', 0, '/tmp/locks', '/run/baander-worker', new DeploymentProfile());
        self::assertSame([PHP_BINARY, '-n', '-c', '/usr/local/etc/php/roles/native-manager.ini', '-d', 'memory_limit=128M', $project . '/bin/worker-native.php'],
            (new \ReflectionMethod($runner, 'nativeCommand'))->invoke($runner, $execution));
    }

    /**
     * Readiness checks the processes a unit runs against its layout; a definition that drifts
     * from it would only show as a unit that never becomes ready.
     */
    public function testEveryUnitsDefinitionsRunTheRolesItsReadinessLayoutExpects(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = $this->failureRunner();
        $definitions = new \ReflectionMethod($runner, 'definitions');
        foreach (['split', 'compact'] as $layout) {
            $deploymentProfile = new DeploymentProfile(workerLayout: $layout);
            foreach ([[1, 1], [2, 2], [1, 2], [2, 4]] as [$minimum, $maximum]) {
                $autoscaling = new WorkerAutoscalingProfile($minimum, $maximum);
                foreach (['control', 'execution'] as $unit) {
                    $case = sprintf('%s %s unit, %d-%d consumers', $layout, $unit, $minimum, $maximum);
                    $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), $unit, 0, '/tmp/locks', '/run/baander-worker',
                        $deploymentProfile, $autoscaling);
                    $launched = [];
                    foreach ($definitions->invoke($runner, $configuration) as $definition) {
                        self::assertInstanceOf(WorkerDefinition::class, $definition);
                        $launched[$definition->id] = $definition->roles;
                        self::assertEqualsCanonicalizing($definition->roles, WorkerReadinessObservation::programRoles($definition->argv, $project),
                            $case . ': ' . $definition->id . ' runs the roles its program claims.');
                    }
                    if ($unit === 'execution') {
                        // The supervisor starts the native execution manager itself, outside the restartable definitions.
                        $launched[WorkerRoles::NATIVE] = [WorkerRoles::NATIVE];
                    }
                    $expected = WorkerReadinessObservation::layout($unit, $autoscaling, $deploymentProfile);
                    self::assertEqualsCanonicalizing(array_keys($expected), array_keys($launched), $case);
                    foreach ($expected as $id => $roles) {
                        self::assertEqualsCanonicalizing($roles, $launched[$id], $case . ': ' . $id);
                    }
                }
            }
        }
    }

    public function testCompactControlRunsTheRelaySchedulerAndMediaInControlLoops(): void
    {
        $project = dirname(__DIR__, 5);
        $runner = $this->failureRunner();
        $profile = new DeploymentProfile('remux', 1, 2, 1, sharedCopySlots: 1, phpHeapMiB: 128, workerLayout: 'compact');
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'control', 0, '/tmp/locks', '/run/baander-worker', $profile);
        $definitions = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration);
        self::assertCount(1, $definitions);
        $controlLoops = $definitions[0];
        self::assertSame(WorkerSupervisorRunner::CONTROL_LOOPS, $controlLoops->id);
        self::assertSame([PHP_BINARY, '-d', 'memory_limit=128M', $project . '/bin/worker-control-loops.php'], $controlLoops->argv);
        self::assertSame([WorkerRoles::RELAY, WorkerRoles::SCHEDULER, WorkerRoles::MEDIA], $controlLoops->roles);
        self::assertSame($profile->mediaChildSlots(), $controlLoops->descendantProcessReservation);
    }

    public function testCompactExecutionRunsOneConsumerForBothQueuesWithBothReservations(): void
    {
        $runner = $this->failureRunner();
        $definitions = new \ReflectionMethod($runner, 'definitions');
        $console = 320 * 1024 * 1024;
        $split = $definitions->invoke($runner, new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', $console, '/tmp/locks', '/run/baander-worker',
            new DeploymentProfile()));
        $compactConfiguration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', $console, '/tmp/locks', '/run/baander-worker',
            new DeploymentProfile(workerLayout: 'compact'));
        $compact = $definitions->invoke($runner, $compactConfiguration);
        self::assertSame(['consumer-0'], array_column($compact, 'id'));
        $consumer = $compact[0];
        self::assertSame(['scheduler', 'async'], $this->receivers($consumer));
        self::assertSame([WorkerRoles::CONSUMER, WorkerRoles::SCHEDULED_CONSUMER], $consumer->roles);
        // One process handles one message at a time, so it needs the larger of the two reservations.
        $larger = array_column($split, 'descendantProcessReservation') |> max(...);
        self::assertSame($larger, $consumer->descendantProcessReservation);
        $granted = (new \ReflectionMethod($runner, 'roleEnvironment'))->invoke($runner, [], $consumer, $compactConfiguration);
        self::assertSame((string) $console, $granted['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES']);
    }

    public function testCompactExecutionKeepsFurtherConsumersOnTheAsyncQueueAlone(): void
    {
        $runner = $this->failureRunner();
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', 320 * 1024 * 1024, '/tmp/locks', '/run/baander-worker',
            new DeploymentProfile(workerLayout: 'compact'), new WorkerAutoscalingProfile(maximumConcurrency: 3));
        $definitions = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration);
        self::assertSame(['consumer-0', 'consumer-1', 'consumer-2'], array_column($definitions, 'id'));
        self::assertSame([['scheduler', 'async'], ['async'], ['async']], array_map($this->receivers(...), $definitions));
        self::assertSame([[WorkerRoles::CONSUMER, WorkerRoles::SCHEDULED_CONSUMER], [WorkerRoles::CONSUMER], [WorkerRoles::CONSUMER]], array_column($definitions, 'roles'));
        self::assertSame([2, 1, 1], array_column($definitions, 'descendantProcessReservation'));
        $environment = new \ReflectionMethod($runner, 'roleEnvironment');
        self::assertSame('0', $environment->invoke($runner, [], $definitions[1], $configuration)['BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES']);
    }

    public function testCompactConsumerHandlesDueScheduledWorkBeforeOlderAsyncWork(): void
    {
        $runner = $this->failureRunner();
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', 0, '/tmp/locks', '/run/baander-worker',
            new DeploymentProfile(workerLayout: 'compact'));
        $consumer = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration)[0];
        $transports = ['async' => new InMemoryTransport(), 'scheduler' => new InMemoryTransport()];
        $transports['async']->send(new Envelope((object) ['queued' => 1]));
        $transports['async']->send(new Envelope((object) ['queued' => 2]));
        $transports['scheduler']->send(new Envelope((object) ['due' => 1]));
        // messenger:consume builds its receivers in the order its arguments name them.
        $receivers = [];
        foreach ($this->receivers($consumer) as $name) {
            $receivers[$name] = $transports[$name];
        }
        /** @var \ArrayObject<int, string> $handled */
        $handled = new \ArrayObject();
        $bus = new MessageBus([new readonly class ($handled) implements MiddlewareInterface {
            /** @param \ArrayObject<int, string> $handled */
            public function __construct(private \ArrayObject $handled)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->handled->append($envelope->last(ReceivedStamp::class)?->getTransportName() ?? 'unreceived');
                return $envelope;
            }
        }]);
        $events = new EventDispatcher();
        $events->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        new Worker($receivers, $bus, $events)->run(['sleep' => 0]);
        self::assertSame(['scheduler', 'async', 'async'], $handled->getArrayCopy());
    }

    public function testCompactConsumerRunsScheduledConsoleAndIsAdmittedAtItsFixedCountWithoutAnAutoscaler(): void
    {
        $runner = $this->failureRunner();
        $ipc = sys_get_temp_dir() . '/baander-compact-consumer-' . bin2hex(random_bytes(8));
        $project = $ipc . '/project';
        mkdir($project . '/bin', 0700, true);
        copy(dirname(__DIR__, 4) . '/Fixtures/Scheduler/console.php', $project . '/bin/console');
        $profile = new DeploymentProfile('remux', 1, 2, 1, sharedCopySlots: 1, phpHeapMiB: 128, workerLayout: 'compact');
        $autoscaling = new WorkerAutoscalingProfile();
        $configuration = new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), 'execution', 192 * 1024 * 1024, '/tmp/locks', $ipc, $profile, $autoscaling);
        $consumer = (new \ReflectionMethod($runner, 'definitions'))->invoke($runner, $configuration)[0];
        $authority = new LeaseAuthority($configuration->namespace, $configuration->bootId, 30, 10, 1);
        $request = $authority->request(10.0);
        self::assertNotNull($request);
        $lease = new DeploymentLease($configuration->namespace, $configuration->bootId, 42);
        self::assertTrue($authority->accept($request['sequence'], $lease, 11.0));
        // The variables the supervisor sets for every child before it adds the launch identity.
        $unitEnvironment = [
            'BAANDER_WORKER_UNIT' => 'execution',
            'BAANDER_DEPLOYMENT_PROFILE' => $profile->toJson(),
            'BAANDER_WORKER_AUTOSCALING_PROFILE' => $autoscaling->toJson(),
            'BAANDER_WORKER_IPC_DIRECTORY' => $ipc,
        ];
        $identity = new WorkerLaunchIdentity($configuration->namespace, $configuration->bootId, 'consumer-0', 1);
        $environment = (new \ReflectionMethod($runner, 'childEnvironment'))->invoke($runner, $unitEnvironment, $consumer, $configuration, $identity, $authority, 12.0);
        $previous = [];
        foreach ($environment as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        // The deployment profile is read from the superglobals first; tearDown restores them.
        $_SERVER['BAANDER_DEPLOYMENT_PROFILE'] = $environment['BAANDER_DEPLOYMENT_PROFILE'];
        try {
            // The control unit's supervisor creates the ledger; with no autoscaler nobody publishes a decision.
            $now = 100.0;
            foreach (['control', 'execution'] as $unit) {
                new WorkerPeerHandshake($ipc, $configuration->namespace, $configuration->bootId, $unit, 0, $profile)->publish(42, true, false, $now);
            }
            new AdmissionLedger($ipc, $lease, $autoscaling, $profile)->initialize(10.0);
            $admission = WorkerAdmissionContext::fromEnvironment();
            self::assertNotNull($admission);
            self::assertSame('consumer-0', $admission->identity->workerId);
            self::assertGreaterThan($autoscaling->maxSampleAgeMs / 1000, $now - 10.0);
            $request = str_repeat('1', 32);
            self::assertTrue($admission->ledger->acquire($admission->identity, 1, $request, $now));

            $output = BoundedScheduledConsoleExecutor::fromWorkerEnvironment($project)->execute('app:fixture-budget', []);
            self::assertSame(['budget' => '0', 'dotenv' => false], json_decode($output, true, 32, JSON_THROW_ON_ERROR));
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            $boot = $ipc . '/' . $configuration->bootId;
            foreach (array_diff(scandir($boot) ?: [], ['.', '..']) as $name) {
                unlink($boot . '/' . $name);
            }
            unlink($project . '/bin/console');
            foreach ([$boot, $project . '/bin', $project, $ipc] as $directory) {
                rmdir($directory);
            }
        }
    }

    public function testControlLoopsCleanExitWithNothingLeftRestartsWhileTheAutoscalerKeepsItsFirstGeneration(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->controlLoopsRuntime('exit(0);', $now, $launches);
        $runtime->tick();
        $this->awaitExit($runtime, $now, WorkerSupervisorRunner::CONTROL_LOOPS);
        $autoscaler = $runtime->snapshot()['autoscaler']['pid'];
        self::assertIsInt($autoscaler);
        $project = dirname(__DIR__, 5);
        // A lease helper in flight, one not yet past its exec, one that exited and awaits its reap,
        // and a readiness probe entered through docker exec with a child of its own are not the
        // exit's leftovers.
        $scan = $this->namespace([
            1 => [0, 'S', [PHP_BINARY, $project . '/bin/worker-supervisor.php']],
            $autoscaler => [1, 'S', [PHP_BINARY, '-d', 'memory_limit=128M', $project . '/bin/worker-autoscaler.php']],
            4100001 => [1, 'R', [PHP_BINARY, '-d', 'memory_limit=64M', $project . '/bin/worker-lease-agent.php', 'e30=']],
            4100005 => [1, 'R', [PHP_BINARY, $project . '/bin/worker-supervisor.php']],
            4100002 => [1, 'Z', []],
            4100003 => [0, 'S', ['/bin/sh', '-c', 'php /var/www/html/bin/worker-readiness.php']],
            4100004 => [4100003, 'R', [PHP_BINARY, '/var/www/html/bin/worker-readiness.php']],
        ]);
        self::assertSame([], $this->confirmCleanExits($runner, $runtime, $scan));
        self::assertSame([], $this->failures($runner, $runtime, $scan));
        self::assertSame('backoff', $runtime->snapshot()[WorkerSupervisorRunner::CONTROL_LOOPS]['state']);
        $now = $runtime->snapshot()[WorkerSupervisorRunner::CONTROL_LOOPS]['restartAt'];
        $runtime->tick();
        self::assertSame(2, $runtime->snapshot()[WorkerSupervisorRunner::CONTROL_LOOPS]['identity']['generation'] ?? null);
        self::assertSame(1, $runtime->snapshot()['autoscaler']['identity']['generation'] ?? null);
        self::assertSame($autoscaler, $runtime->snapshot()['autoscaler']['pid']);
        self::assertNull($runtime->failureCode());
    }

    public function testControlLoopsExitThatLeavesAMediaChildBehindDrainsTheUnit(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->controlLoopsRuntime('exit(0);', $now, $launches);
        $runtime->tick();
        $this->awaitExit($runtime, $now, WorkerSupervisorRunner::CONTROL_LOOPS);
        $autoscaler = $runtime->snapshot()['autoscaler']['pid'];
        self::assertIsInt($autoscaler);
        $project = dirname(__DIR__, 5);
        $scan = $this->namespace([
            1 => [0, 'S', [PHP_BINARY, $project . '/bin/worker-supervisor.php']],
            $autoscaler => [1, 'S', [PHP_BINARY, $project . '/bin/worker-autoscaler.php']],
            4100001 => [1, 'S', [PHP_BINARY, $project . '/bin/worker-media-job.php']],
        ]);
        self::assertSame([4100001], $this->confirmCleanExits($runner, $runtime, $scan));
        self::assertSame([['id' => WorkerSupervisorRunner::CONTROL_LOOPS, 'state' => 'awaiting_containment', 'exitCode' => 0, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime, $scan));
        $now += 60.0;
        $runtime->tick();
        self::assertSame(1, $runtime->snapshot()[WorkerSupervisorRunner::CONTROL_LOOPS]['identity']['generation'] ?? null);
    }

    public function testControlLoopsExitIsUnconfirmedWhenTheNamespaceCannotBeRead(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->controlLoopsRuntime('exit(0);', $now, $launches);
        $runtime->tick();
        $this->awaitExit($runtime, $now, WorkerSupervisorRunner::CONTROL_LOOPS);
        $scan = new PidNamespaceScan(static fn (): array => throw new \RuntimeException('Cannot list the processes of the worker namespace.'), dirname(__DIR__, 5) . '/bin/worker-lease-agent.php');
        self::assertSame([['id' => WorkerSupervisorRunner::CONTROL_LOOPS, 'state' => 'awaiting_containment', 'exitCode' => 0, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime, $scan));
    }

    public function testControlLoopsFailureDrainsTheUnitWithoutAScan(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->controlLoopsRuntime('exit(255);', $now, $launches);
        $runtime->tick();
        $this->awaitExit($runtime, $now, WorkerSupervisorRunner::CONTROL_LOOPS);
        $scanned = false;
        $scan = new PidNamespaceScan(static function () use (&$scanned): array {
            $scanned = true;
            return [];
        }, dirname(__DIR__, 5) . '/bin/worker-lease-agent.php');
        self::assertSame([['id' => WorkerSupervisorRunner::CONTROL_LOOPS, 'state' => 'awaiting_containment', 'exitCode' => 255, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime, $scan));
        self::assertFalse($scanned);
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
        // Only control-loops is confirmed by the namespace scan, even when it finds nothing left.
        self::assertSame([['id' => 'relay', 'state' => 'awaiting_containment', 'exitCode' => 0, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime));
    }

    public function testCleanExitOfTheSplitMediaManagerStillDrainsTheUnit(): void
    {
        $runner = $this->failureRunner();
        $now = 10.0;
        $launches = 0;
        $runtime = $this->runtime([new WorkerDefinition('media', [PHP_BINARY, '-r', 'exit(0);'], dirname(__DIR__, 5), descendantProcessReservation: 2)], $now, $launches);
        $runtime->tick();
        $this->awaitExit($runtime, $now, 'media');
        self::assertSame([['id' => 'media', 'state' => 'awaiting_containment', 'exitCode' => 0, 'terminationSignal' => null, 'errorCode' => null]],
            $this->failures($runner, $runtime));
    }

    public function testAnObservationThatMatchesTheLaunchRecordsPublishesAReadyRecord(): void
    {
        $now = 10.0;
        [$reporter, $runtime, $record] = $this->readiness(static fn (array $evidence): array => $evidence, $now);
        $this->launch($runtime);
        $reporter->tick($runtime, null, 42);
        self::assertSame([false, [], ['reason' => 'awaiting_observation'], 10.0], [$record()['ready'], $record()['workers'], $record()['cause'], $record()['time']]);
        $now += WorkerReadinessReporter::INTERVAL_SECONDS / 2;
        $reporter->tick($runtime, null, 42);
        self::assertSame(10.0, $record()['time'], 'An observation ran before its interval.');
        $now += WorkerReadinessReporter::INTERVAL_SECONDS / 2;
        $reporter->tick($runtime, null, 42);
        self::assertSame(['namespace' => 'worker.baander.app', 'bootId' => str_repeat('a', 32), 'unit' => 'control', 'epoch' => 42,
            'autoscalingProfile' => (new WorkerAutoscalingProfile())->toJson(), 'deploymentProfile' => (new DeploymentProfile())->toJson(),
            'workers' => ['relay' => 1], 'ready' => true, 'cause' => null, 'time' => 12.0], $record());
    }

    /** @return iterable<string, array{\Closure(array<string, array{pid: int, identity: array<string, mixed>}>): array<string, mixed>}> */
    public static function evidenceOtherThanTheLaunchRecords(): iterable
    {
        yield 'another PID' => [static fn (array $evidence): array => ['relay' => ['pid' => $evidence['relay']['pid'] + 1] + $evidence['relay']]];
        yield 'another generation' => [static fn (array $evidence): array => ['relay' => ['identity' => ['generation' => 2] + $evidence['relay']['identity']] + $evidence['relay']]];
        yield 'another boot' => [static fn (array $evidence): array => ['relay' => ['identity' => ['supervisorBootId' => str_repeat('b', 32)] + $evidence['relay']['identity']] + $evidence['relay']]];
        yield 'no relay' => [static fn (): array => []];
    }

    /** @param \Closure(array<string, array{pid: int, identity: array<string, mixed>}>): array<string, mixed> $observe */
    #[DataProvider('evidenceOtherThanTheLaunchRecords')]
    public function testAnObservedPidOrIdentityOtherThanTheLaunchRecordIsNotReady(\Closure $observe): void
    {
        $now = 10.0;
        [$reporter, $runtime, $record] = $this->readiness($observe, $now);
        $this->launch($runtime);
        $reporter->tick($runtime, null, 42);
        $now += WorkerReadinessReporter::INTERVAL_SECONDS;
        $reporter->tick($runtime, null, 42);
        self::assertFalse($record()['ready']);
        self::assertSame([], $record()['workers']);
        self::assertSame(['reason', 'error', 'source'], array_keys($record()['cause']));
        self::assertSame(['observation_failed', \RuntimeException::class], [$record()['cause']['reason'], $record()['cause']['error']]);
        self::assertMatchesRegularExpression('/\AWorkerReadinessReporter\.php:\d+\z/D', $record()['cause']['source']);
    }

    public function testAMissingOrTwiceClaimedRoleRecordsOnlyTheObservationsClassAndSourceLine(): void
    {
        $layout = WorkerReadinessObservation::layout('control', new WorkerAutoscalingProfile(), new DeploymentProfile());
        foreach ([['relay' => ['relay'], 'scheduler' => ['scheduler']], ['relay' => ['relay'], 'scheduler' => ['scheduler'], 'media' => ['media', 'relay']]] as $claims) {
            $now = 10.0;
            [$reporter, $runtime, $record] = $this->readiness(static function () use ($layout, $claims): array {
                WorkerReadinessObservation::verifyLayout($layout, $claims);
                return [];
            }, $now);
            $this->launch($runtime);
            $reporter->tick($runtime, null, 42);
            $now += WorkerReadinessReporter::INTERVAL_SECONDS;
            $reporter->tick($runtime, null, 42);
            $cause = $record()['cause'];
            self::assertSame(['observation_failed', \RuntimeException::class], [$cause['reason'], $cause['error']]);
            self::assertMatchesRegularExpression('/\AWorkerReadinessObservation\.php:\d+\z/D', $cause['source']);
            self::assertStringNotContainsString('relay', json_encode($cause, JSON_THROW_ON_ERROR));
        }
    }

    public function testAChildExitOrRelaunchWithdrawsReadinessUntilTheNewGenerationIsObserved(): void
    {
        $now = 10.0;
        [$reporter, $runtime, $record] = $this->readiness(static fn (array $evidence): array => $evidence, $now, 'usleep(300000); exit(0);');
        $this->launch($runtime);
        $reporter->tick($runtime, null, 42);
        $now += WorkerReadinessReporter::INTERVAL_SECONDS;
        $reporter->tick($runtime, null, 42);
        self::assertSame(['relay' => 1], $record()['workers']);
        $this->awaitExit($runtime, $now);
        // The failure pass's namespace scan confirms the exited child's containment.
        self::assertSame([], $this->failures($this->failureRunner(), $runtime));
        $reporter->tick($runtime, null, 42);
        self::assertSame([false, ['reason' => 'awaiting_observation']], [$record()['ready'], $record()['cause']]);
        $now = $runtime->snapshot()['relay']['restartAt'];
        $this->launch($runtime);
        self::assertSame(2, $runtime->snapshot()['relay']['identity']['generation'] ?? null);
        $reporter->tick($runtime, null, 42);
        self::assertFalse($record()['ready']);
        $now += WorkerReadinessReporter::INTERVAL_SECONDS / 2;
        $reporter->tick($runtime, null, 42);
        self::assertFalse($record()['ready'], 'The new generation was ready before its first observation.');
        $now += WorkerReadinessReporter::INTERVAL_SECONDS / 2;
        $reporter->tick($runtime, null, 42);
        self::assertSame([true, ['relay' => 2]], [$record()['ready'], $record()['workers']]);
    }

    public function testADrainWithdrawsReadinessBeforeTheUnitExits(): void
    {
        $now = 10.0;
        [$reporter, $runtime, $record] = $this->readiness(static fn (array $evidence): array => $evidence, $now);
        $this->launch($runtime);
        $reporter->tick($runtime, null, 42);
        $now += WorkerReadinessReporter::INTERVAL_SECONDS;
        $reporter->tick($runtime, null, 42);
        self::assertTrue($record()['ready']);
        $runtime->requestDrain();
        $now += 0.5;
        $reporter->withdraw(42);
        self::assertSame([false, [], ['reason' => 'draining'], 12.5], [$record()['ready'], $record()['workers'], $record()['cause'], $record()['time']]);
        $now += WorkerReadinessReporter::INTERVAL_SECONDS;
        $reporter->tick($runtime, null, 42);
        self::assertSame(['reason' => 'draining'], $record()['cause']);
    }

    /**
     * An endpoint that never answers holds the loop for one observation deadline at most, which
     * leaves the peer heartbeat and the execution unit's lease renewal inside their bounds.
     */
    public function testAStalledRedisEndpointEndsTheObservationWithinItsDeadlineAndRecordsNotReady(): void
    {
        self::assertLessThan(WorkerPeerHandshake::STALE_AFTER_SECONDS - WorkerPeerHandshake::HEARTBEAT_INTERVAL_SECONDS, WorkerReadinessObservation::DEADLINE_SECONDS);
        self::assertLessThan(LeaseAuthority::CONTROL_RENEW_AHEAD_SECONDS, WorkerReadinessObservation::DEADLINE_SECONDS);
        $server = new StalledRedisServer(-1.0);
        $dependencies = new \ReflectionMethod(WorkerReadinessObservation::class, 'dependencies');
        $now = 10.0;
        [$reporter, $runtime, $record] = $this->readiness(static function (array $evidence) use ($dependencies, $server): array {
            $dependencies->invoke(null, ['REDIS_URL' => $server->url, 'MESSENGER_TRANSPORT_DSN' => $server->url . '/messages'], 'control',
                WorkerReadinessObservation::layout('control', new WorkerAutoscalingProfile(), new DeploymentProfile()),
                new DeploymentLease('worker.baander.app', str_repeat('a', 32), 42), $evidence, hrtime(true) / 1e9 + WorkerReadinessObservation::DEADLINE_SECONDS);
            return $evidence;
        }, $now);
        $this->launch($runtime);
        $reporter->tick($runtime, null, 42);
        $now += WorkerReadinessReporter::INTERVAL_SECONDS;
        $started = hrtime(true) / 1e9;
        $reporter->tick($runtime, null, 42);
        self::assertLessThan(WorkerReadinessObservation::DEADLINE_SECONDS + 0.25, hrtime(true) / 1e9 - $started);
        self::assertFalse($record()['ready']);
        self::assertSame(['observation_failed', \RedisException::class], [$record()['cause']['reason'], $record()['cause']['error']]);
    }

    /** The container's own output goes with the container; the boot's directory on the log volume stays. */
    public function testAUnitThatEndsOnItsOwnLeavesItsReasonInTheLogThatSurvivesIt(): void
    {
        $directory = sys_get_temp_dir() . '/baander-unit-log-' . bin2hex(random_bytes(8));
        $previous = [getenv('BAANDER_LOG_DIR'), getenv('BAANDER_WORKER_UNIT')];
        putenv('BAANDER_LOG_DIR=' . $directory . '/execution/boot');
        putenv('BAANDER_WORKER_UNIT=execution');
        $summary = new \ReflectionMethod(WorkerSupervisorRunner::class, 'stoppedSummary');
        try {
            $summary->invoke($this->failureRunner(), 2, 0, ['reason' => 'stop_requested']);
            self::assertDirectoryDoesNotExist($directory, 'An end that was asked for is no error.');
            $cause = ['reason' => 'role_failed', 'failure' => 'authority_lost', 'workers' => [], 'lease' => ['confirmedSecondsAgo' => 29.9, 'unansweredChecks' => 4, 'lastAnswer' => 'timeout']];
            new \ReflectionMethod(WorkerSupervisorRunner::class, 'draining')->invoke($this->failureRunner(), 2, $cause);
            $summary->invoke($this->failureRunner(), 2, 1, $cause);
            $summary->invoke($this->failureRunner(), 2, 0, ['reason' => 'retirement_requested', 'trigger' => $cause]);
            $records = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($directory . '/execution/boot/error.log') ?: []);
            self::assertSame(
                [['WARNING', 300, 'worker_supervisor_draining'], ['ERROR', 400, 'worker_supervisor_stopped'], ['INFO', 200, 'worker_supervisor_stopped']],
                array_map(static fn (array $record): array => [$record['level_name'], $record['level'], $record['context']['event']], $records),
            );
            self::assertSame(['execution', $cause, 'worker'], [$records[0]['context']['unit'], $records[0]['context']['cause'], $records[0]['channel']]);
            self::assertEqualsWithDelta(time(), strtotime($records[0]['datetime']), 5);
        } finally {
            putenv($previous[0] === false ? 'BAANDER_LOG_DIR' : 'BAANDER_LOG_DIR=' . $previous[0]);
            putenv($previous[1] === false ? 'BAANDER_WORKER_UNIT' : 'BAANDER_WORKER_UNIT=' . $previous[1]);
            (new Filesystem())->remove($directory);
        }
    }

    /** Launches the due children and lets the next pass see them running, as the supervisor loop does. */
    private function launch(LeasedWorkerRuntime $runtime): void
    {
        $runtime->tick();
        $runtime->tick();
    }

    /**
     * A control runtime whose relay runs $code, observed by a reporter that publishes into a fresh
     * IPC directory. $observe turns the evidence the launch records imply into what the
     * observation reports.
     *
     * @param \Closure(array<string, array{pid: int, identity: array<string, mixed>}>): array<string, mixed> $observe
     * @return array{WorkerReadinessReporter, LeasedWorkerRuntime, \Closure(): array<string, mixed>}
     */
    private function readiness(\Closure $observe, float &$now, string $code = 'sleep(30);'): array
    {
        $launches = 0;
        $runtime = $this->relayRuntime($code, $now, $launches);
        $directory = sys_get_temp_dir() . '/baander-readiness-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory . '/' . str_repeat('a', 32), 0700, true));
        $this->ipcDirectories[] = $directory;
        $reporter = new WorkerReadinessReporter(
            new WorkerReadinessRecord($directory, 'worker.baander.app', str_repeat('a', 32), 'control', new WorkerAutoscalingProfile(), new DeploymentProfile()),
            static function () use ($runtime, $observe): array {
                $evidence = [];
                foreach ($runtime->snapshot() as $id => $worker) {
                    if ($worker['pid'] !== null && $worker['identity'] !== null) {
                        $evidence[$id] = ['pid' => $worker['pid'], 'identity' => $worker['identity']];
                    }
                }
                return $observe($evidence);
            },
            static function () use (&$now): float {
                return $now;
            },
        );
        $path = WorkerReadinessFile::path($directory, str_repeat('a', 32), 'control');
        $record = static function () use ($path): array {
            $json = file_get_contents($path);
            self::assertIsString($json);
            $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($value);
            return $value;
        };
        return [$reporter, $runtime, $record];
    }

    private function failureRunner(): WorkerSupervisorRunner
    {
        return new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
    }

    /**
     * A live direct child of PID 1 as readiness reads it from /proc.
     *
     * @param list<string> $command
     * @param array<string,string> $environment
     * @return array{pid:int,command:list<string>,status:string,environment:string}
     */
    private static function liveChild(array $command, array $environment): array
    {
        $entries = array_map(static fn (string $key, string $value): string => $key . '=' . $value, array_keys($environment), $environment);

        return ['pid' => 4100, 'command' => $command, 'status' => "PPid:\t1\nState:\tS (sleeping)\n", 'environment' => implode("\0", $entries) . "\0"];
    }

    /**
     * The supervisor loop's failure pass for one tick. Without a namespace scan the namespace
     * holds the supervisor alone.
     *
     * @return mixed The roles whose state drains the unit.
     */
    private function failures(WorkerSupervisorRunner $runner, LeasedWorkerRuntime $runtime, ?PidNamespaceScan $scan = null): mixed
    {
        $this->confirmCleanExits($runner, $runtime, $scan);
        return (new \ReflectionMethod($runner, 'failedWorkers'))->invoke($runner, $runtime);
    }

    /** @return mixed The processes a control-loops exit left outside the tracked children. */
    private function confirmCleanExits(WorkerSupervisorRunner $runner, LeasedWorkerRuntime $runtime, ?PidNamespaceScan $scan = null): mixed
    {
        $scan ??= $this->namespace([1 => [0, 'S', [PHP_BINARY, dirname(__DIR__, 5) . '/bin/worker-supervisor.php']]]);
        return (new \ReflectionMethod($runner, 'confirmCleanExits'))->invoke($runner, $runtime, $this->runtimeDefinitions[spl_object_id($runtime)], $scan);
    }

    /**
     * A namespace scan over a fixed process table.
     *
     * @param array<int, array{int, string, list<string>}> $processes Parent PID, state and argument vector by PID.
     */
    private function namespace(array $processes): PidNamespaceScan
    {
        $table = array_map(static fn (array $process): array => ['ppid' => $process[0], 'state' => $process[1], 'argv' => $process[2]], $processes);
        return new PidNamespaceScan(static fn (): array => $table, dirname(__DIR__, 5) . '/bin/worker-lease-agent.php');
    }

    /** A compact control runtime: control-loops reserving two media children runs $code beside a resident autoscaler. */
    private function controlLoopsRuntime(string $code, float &$now, int &$launches): LeasedWorkerRuntime
    {
        $project = dirname(__DIR__, 5);
        return $this->runtime([
            new WorkerDefinition(WorkerSupervisorRunner::CONTROL_LOOPS, [PHP_BINARY, '-r', $code], $project, descendantProcessReservation: 2,
                roles: [WorkerRoles::RELAY, WorkerRoles::SCHEDULER, WorkerRoles::MEDIA]),
            new WorkerDefinition('autoscaler', [PHP_BINARY, '-r', 'sleep(30);'], $project),
        ], $now, $launches);
    }

    /**
     * The queues a consumer definition names, in the order it names them.
     *
     * @return list<string>
     */
    private function receivers(WorkerDefinition $consumer): array
    {
        $receivers = [];
        foreach (array_slice($consumer->argv, (int) array_search('messenger:consume', $consumer->argv, true) + 1) as $argument) {
            if (str_starts_with($argument, '--')) {
                break;
            }
            $receivers[] = $argument;
        }
        return $receivers;
    }

    /** A control runtime holding authority with only a relay whose child runs $code. */
    private function relayRuntime(string $code, float &$now, int &$launches, int $descendants = 0): LeasedWorkerRuntime
    {
        return $this->runtime([new WorkerDefinition('relay', [PHP_BINARY, '-r', $code], dirname(__DIR__, 5), descendantProcessReservation: $descendants)], $now, $launches);
    }

    /**
     * A control runtime holding authority whose ceiling fits the definitions and their descendants exactly.
     *
     * @param list<WorkerDefinition> $definitions
     */
    private function runtime(array $definitions, float &$now, int &$launches): LeasedWorkerRuntime
    {
        $authority = new LeaseAuthority('worker.baander.app', str_repeat('a', 32), 600, 10, 1);
        $request = $authority->request($now);
        self::assertNotNull($request);
        self::assertTrue($authority->accept($request['sequence'], new DeploymentLease('worker.baander.app', str_repeat('a', 32), 42), $now));
        $output = $this->childOutput();
        $processes = array_map(static fn (WorkerDefinition $definition): int => 1 + $definition->descendantProcessReservation, $definitions);
        $runtime = new LeasedWorkerRuntime(
            $definitions,
            1 + array_sum($processes),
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
        $this->runtimeDefinitions[spl_object_id($runtime)] = array_column($definitions, null, 'id');
        return $runtime;
    }

    /** Ticks until the worker's current child has been reaped. */
    private function awaitExit(LeasedWorkerRuntime $runtime, float &$now, string $id = 'relay'): void
    {
        $deadline = microtime(true) + 5;
        do {
            usleep(2000);
            $now += 0.001;
            $runtime->tick();
            if (microtime(true) >= $deadline) {
                self::fail('The ' . $id . ' child did not exit within five seconds.');
            }
        } while ($runtime->snapshot()[$id]['pid'] !== null);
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
