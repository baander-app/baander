<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Application\DTO\WorkerRuntimeConfiguration;
use App\Shared\Application\Exception\DatabaseTimeZoneException;
use App\Shared\Application\Port\WorkerSupervisorRunnerInterface;
use App\Shared\Infrastructure\Messaging\WorkerTransportConfiguration;
use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use App\Shared\Infrastructure\Worker\WorkerSupervisorEntryPoint;
use App\Shared\Infrastructure\Worker\WorkerSupervisorRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

final class WorkerSupervisorEntryPointTest extends TestCase
{
    /** @var resource */
    private mixed $errors;

    /** @var array<string, mixed> */
    private array $previousServer;

    /** @var array<string, mixed> */
    private array $previousEnv;

    protected function setUp(): void
    {
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);
        $this->errors = $errors;
        $this->previousServer = $_SERVER;
        $this->previousEnv = $_ENV;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->previousServer;
        $_ENV = $this->previousEnv;
        fclose($this->errors);
    }

    public function testExplicitUnitIdentityReachesRunner(): void
    {
        $runner = new RecordingWorkerRunner();
        self::assertSame(7, $this->supervise($this->options(), $runner));
        self::assertNotNull($runner->configuration);
        self::assertSame('execution', $runner->configuration->unit);
        self::assertSame('baander.app:workers', $runner->configuration->namespace);
        self::assertSame(str_repeat('a', 32), $runner->configuration->bootId);
        self::assertSame(0, $runner->configuration->scheduledConsoleReservationBytes);
        self::assertSame('/tmp/baander-worker-locks', $runner->configuration->lockDirectory);
        self::assertSame('/run/baander-worker', $runner->configuration->ipcDirectory);
    }

    public function testScheduledConsoleReservationReachesRunner(): void
    {
        $runner = new RecordingWorkerRunner();
        self::assertSame(7, $this->supervise(['--scheduled-console-mib' => '320'] + $this->options(), $runner));
        self::assertNotNull($runner->configuration);
        self::assertSame(320 * 1024 * 1024, $runner->configuration->scheduledConsoleReservationBytes);
    }

    /** @param list<string> $arguments */
    #[DataProvider('malformedArguments')]
    public function testUnknownRepeatedOrMalformedArgumentsNeverBuildTheRunner(array $arguments): void
    {
        $built = false;
        $code = WorkerSupervisorEntryPoint::run([...$this->arguments($this->options()), ...$arguments], static function () use (&$built): WorkerSupervisorRunnerInterface {
            $built = true;
            return new RecordingWorkerRunner();
        }, $this->errors);
        self::assertSame(WorkerSupervisorEntryPoint::INVALID, $code);
        self::assertFalse($built);
        self::assertStringContainsString('--name=value', $this->errorOutput());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function malformedArguments(): iterable
    {
        yield 'removed memory option' => [['--memory-mib=4160']];
        yield 'removed PID option' => [['--pids-limit=256']];
        yield 'repeated option' => [['--unit=execution']];
        yield 'option without a value' => [['--lock-dir']];
        yield 'positional argument' => [['execution']];
        yield 'console flag' => [['--no-interaction']];
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidConfigurationNeverStartsSupervisor(string $option, ?string $value): void
    {
        $runner = new RecordingWorkerRunner();
        $options = $this->options();
        if ($value === null) {
            unset($options[$option]);
        } else {
            $options[$option] = $value;
        }
        self::assertSame(WorkerSupervisorEntryPoint::INVALID, $this->supervise($options, $runner));
        self::assertNull($runner->configuration);
    }

    /** @return iterable<array{string, ?string}> */
    public static function invalidOptions(): iterable
    {
        yield ['--autoscaling-profile', null];
        yield ['--autoscaling-profile', '{}'];
        yield ['--deployment-profile', null];
        yield ['--scheduled-console-mib', '-1'];
        yield ['--scheduled-console-mib', '320.5'];
        yield ['--scheduled-console-mib', '1048577'];
        yield ['--lock-dir', 'locks'];
        yield ['--unit', null];
        yield ['--unit', 'combined'];
        yield ['--scheduled-console-mib', '319'];
        yield ['--scheduled-console-mib', '00'];
        yield ['--ipc-dir', 'relative'];
        yield ['--boot-id', 'bad'];
    }

    public function testProfileThatDiffersFromTheEnvironmentProfileIsRefused(): void
    {
        $_SERVER['BAANDER_DEPLOYMENT_PROFILE'] = (new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2))->toJson();
        $runner = new RecordingWorkerRunner();
        self::assertSame(WorkerSupervisorEntryPoint::INVALID, $this->supervise($this->options(), $runner));
        self::assertNull($runner->configuration);
        self::assertStringContainsString('must match the web deployment profile', $this->errorOutput());
        $matching = ['--deployment-profile' => $_SERVER['BAANDER_DEPLOYMENT_PROFILE']] + $this->options();
        self::assertSame(7, $this->supervise($matching, $runner));
        self::assertNotNull($runner->configuration);
        self::assertSame('remux', $runner->configuration->deploymentProfile->capability);
    }

    public function testEnvironmentIdentityDefaultsAndErrorsDoNotExposeSecrets(): void
    {
        $_SERVER['BAANDER_WORKER_NAMESPACE'] = 'baander.app:environment';
        $_SERVER['BAANDER_WORKER_BOOT_ID'] = str_repeat('b', 32);
        $runner = new RecordingWorkerRunner();
        $runner->fail = true;
        $options = $this->options();
        unset($options['--deployment'], $options['--boot-id']);
        self::assertSame(WorkerSupervisorEntryPoint::FAILURE, $this->supervise($options, $runner));
        self::assertNotNull($runner->configuration);
        self::assertSame('baander.app:environment', $runner->configuration->namespace);
        self::assertStringNotContainsString('private-database-password', $this->errorOutput());
        self::assertStringContainsString('reconciled', $this->errorOutput());
        $otherRunner = new RecordingWorkerRunner();
        self::assertSame(WorkerSupervisorEntryPoint::INVALID, $this->supervise($this->options(), $otherRunner));
        self::assertNull($otherRunner->configuration, 'Options must not override the registered container identity.');
    }

    public function testUnitCannotOverrideTheRegisteredContainerIdentity(): void
    {
        $_SERVER['BAANDER_WORKER_UNIT'] = 'control';
        $runner = new RecordingWorkerRunner();
        self::assertSame(WorkerSupervisorEntryPoint::INVALID, $this->supervise($this->options(), $runner));
        self::assertNull($runner->configuration);
    }

    public function testTransportConfigurationFailureNamesTheSettingWithoutCredentials(): void
    {
        $runner = new class implements WorkerSupervisorRunnerInterface {
            public function run(WorkerRuntimeConfiguration $configuration): int
            {
                WorkerTransportConfiguration::validate([
                    'MESSENGER_TRANSPORT_DSN' => 'redis://operator:private-password@redis.baander.app/messages/baander/fixed',
                ]);
                return 0;
            }
        };
        self::assertSame(WorkerSupervisorEntryPoint::INVALID, $this->supervise($this->options(), $runner));
        self::assertStringContainsString('MESSENGER_TRANSPORT_DSN', $this->errorOutput());
        self::assertStringNotContainsString('private-password', $this->errorOutput());
        self::assertStringNotContainsString('reconciled', $this->errorOutput());
    }

    public function testNonUtcDatabaseDefaultRefusesWithTheZoneNamed(): void
    {
        $runner = new class implements WorkerSupervisorRunnerInterface {
            public function run(WorkerRuntimeConfiguration $configuration): int
            {
                throw DatabaseTimeZoneException::notUtc('Europe/Copenhagen');
            }
        };
        self::assertSame(WorkerSupervisorEntryPoint::FAILURE, $this->supervise($this->options(), $runner));
        self::assertStringContainsString('Europe/Copenhagen', $this->errorOutput());
        self::assertStringNotContainsString('reconciled', $this->errorOutput());
    }

    public function testRunnerThatCannotBeBuiltFailsWithoutItsDiagnostics(): void
    {
        $code = WorkerSupervisorEntryPoint::run($this->arguments($this->options()), static fn (): WorkerSupervisorRunnerInterface => new WorkerSupervisorRunner('/', 'postgresql://worker:private-password@db.baander.app/worker', ''), $this->errors);
        self::assertSame(WorkerSupervisorEntryPoint::FAILURE, $code);
        self::assertStringNotContainsString('private-password', $this->errorOutput());
        self::assertStringContainsString('reconciled', $this->errorOutput());
    }

    /**
     * The script runs in a copy of the project whose autoloader first defines a recording runner,
     * so the real bootstrap, Dotenv loading and option handling run up to the runner.
     */
    public function testScriptLoadsTheImageEnvironmentFileBeneathTheContainerEnvironment(): void
    {
        $project = dirname(__DIR__, 5);
        $directory = sys_get_temp_dir() . '/baander-supervisor-entry-' . bin2hex(random_bytes(8));
        mkdir($directory . '/bin', 0700, true);
        mkdir($directory . '/vendor', 0700);
        copy($project . '/bin/worker-supervisor.php', $directory . '/bin/worker-supervisor.php');
        copy($project . '/.env.example', $directory . '/.env');
        $stub = <<<'PHP'
<?php
namespace { require __AUTOLOAD__; }
namespace App\Shared\Infrastructure\Worker {
    final class WorkerSupervisorRunner implements \App\Shared\Application\Port\WorkerSupervisorRunnerInterface {
        private array $arguments;
        public function __construct(string ...$arguments) { $this->arguments = $arguments; }
        public function run(\App\Shared\Application\DTO\WorkerRuntimeConfiguration $configuration): int {
            $environment = [];
            foreach (['FFMPEG_PATH', 'FFPROBE_PATH', 'HW_ACCEL_DEVICE', 'VAPID_PUBLIC_KEY', 'APP_ENV'] as $name) {
                $environment[$name] = $_SERVER[$name] ?? null;
            }
            echo json_encode(['arguments' => $this->arguments, 'unit' => $configuration->unit, 'environment' => $environment], JSON_THROW_ON_ERROR);
            return 0;
        }
    }
}
PHP;
        $autoload = var_export($project . '/vendor/autoload.php', true);
        file_put_contents($directory . '/vendor/autoload.php', str_replace('__AUTOLOAD__', $autoload, $stub));
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        $child = null;
        try {
            $environment = ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'APP_ENV' => 'prod', 'APP_DEBUG' => '0',
                'DATABASE_URL' => 'postgresql://worker:private@db.baander.app/worker',
                'DATABASE_CONTROL_URL' => 'postgresql://worker_control:private@db.baander.app/worker_control',
                'FFPROBE_PATH' => '/opt/baander/ffprobe'];
            $child = WorkerChildProcess::start([PHP_BINARY, $directory . '/bin/worker-supervisor.php', ...$this->arguments($this->options())],
                $directory, $stdout, $stderr, $environment);
            $deadline = hrtime(true) / 1e9 + 10;
            while ($child->poll(hrtime(true) / 1e9)) {
                if (hrtime(true) / 1e9 >= $deadline) {
                    $child->requestStop(hrtime(true) / 1e9, 0);
                    self::fail('The supervisor script did not exit within ten seconds.');
                }
                usleep(1000);
            }
            $output = file_get_contents(stream_get_meta_data($stdout)['uri']);
            $diagnostic = file_get_contents(stream_get_meta_data($stderr)['uri']);
            self::assertIsString($output);
            self::assertIsString($diagnostic);
            self::assertSame(0, $child->exitCode(), $diagnostic);
            self::assertSame([
                'arguments' => [realpath($directory), $environment['DATABASE_URL'], $environment['DATABASE_CONTROL_URL']],
                'unit' => 'execution',
                'environment' => [
                    'FFMPEG_PATH' => '/usr/bin/ffmpeg',
                    'FFPROBE_PATH' => '/opt/baander/ffprobe',
                    'HW_ACCEL_DEVICE' => '',
                    'VAPID_PUBLIC_KEY' => '',
                    'APP_ENV' => 'prod',
                ],
            ], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
        } finally {
            unset($child);
            fclose($stdout);
            fclose($stderr);
            array_map(unlink(...), [$directory . '/bin/worker-supervisor.php', $directory . '/vendor/autoload.php', $directory . '/.env']);
            array_map(rmdir(...), [$directory . '/bin', $directory . '/vendor', $directory]);
        }
    }

    public function testValuesTheEnvironmentFileLoadsReachTheChildEnvironment(): void
    {
        $directory = sys_get_temp_dir() . '/baander-supervisor-dotenv-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        file_put_contents($directory . '/.env', "FFMPEG_PATH=/usr/bin/ffmpeg\nHW_ACCEL_DEVICE=\n");
        unset($_SERVER['FFMPEG_PATH'], $_ENV['FFMPEG_PATH'], $_SERVER['HW_ACCEL_DEVICE'], $_ENV['HW_ACCEL_DEVICE'], $_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS']);
        $_SERVER['APP_ENV'] = 'prod';
        $_SERVER['REDIS_URL'] = 'redis://redis.baander.app';
        $_SERVER['MESSENGER_TRANSPORT_DSN'] = 'redis://redis.baander.app/messages';
        try {
            new Dotenv()->bootEnv($directory . '/.env');
        } finally {
            unlink($directory . '/.env');
            rmdir($directory);
        }
        $runner = new WorkerSupervisorRunner(dirname(__DIR__, 5), 'postgresql://worker:private@db.baander.app/worker', 'postgresql://worker_control:private@db.baander.app/worker_control');
        $environment = (new \ReflectionMethod($runner, 'environment'))->invoke($runner);
        self::assertIsArray($environment);
        self::assertSame('/usr/bin/ffmpeg', $environment['FFMPEG_PATH']);
        self::assertSame('', $environment['HW_ACCEL_DEVICE']);
        self::assertArrayNotHasKey('SYMFONY_DOTENV_VARS', $environment);
    }

    /** @param array<string, string> $options */
    private function supervise(array $options, WorkerSupervisorRunnerInterface $runner): int
    {
        return WorkerSupervisorEntryPoint::run($this->arguments($options), static fn (): WorkerSupervisorRunnerInterface => $runner, $this->errors);
    }

    /**
     * @param array<string, string> $options
     * @return list<string>
     */
    private function arguments(array $options): array
    {
        $arguments = [];
        foreach ($options as $name => $value) {
            $arguments[] = $name . '=' . $value;
        }
        return $arguments;
    }

    private function errorOutput(): string
    {
        rewind($this->errors);
        return (string) stream_get_contents($this->errors);
    }

    /** @return array<string, string> */
    private function options(): array
    {
        return ['--deployment' => 'baander.app:workers', '--boot-id' => str_repeat('a', 32),
            '--deployment-profile' => (new DeploymentProfile())->toJson(),
            '--autoscaling-profile' => (new WorkerAutoscalingProfile())->toJson(),
            '--unit' => 'execution',
            '--lock-dir' => '/tmp/baander-worker-locks', '--ipc-dir' => '/run/baander-worker'];
    }
}

final class RecordingWorkerRunner implements WorkerSupervisorRunnerInterface
{
    public ?WorkerRuntimeConfiguration $configuration = null;
    public bool $fail = false;

    public function run(WorkerRuntimeConfiguration $configuration): int
    {
        $this->configuration = $configuration;
        if ($this->fail) {
            throw new \RuntimeException('private-database-password');
        }
        return 7;
    }
}
