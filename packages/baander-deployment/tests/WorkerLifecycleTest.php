<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Worker\DeploymentTimeBudget;
use App\Shared\Infrastructure\Worker\DeploymentOperatorManifest;
use App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment;
use App\Shared\Infrastructure\Worker\WorkerReadinessObservation;
use App\Shared\Infrastructure\Worker\WorkerReadinessRecord;
use Baander\Configuration\ApplicationLayout;
use Baander\Core\MediaFolders;
use Baander\Core\WorkerReadinessFile;
use Baander\Containers\Docker\Target;
use Baander\Deployment\Profiles\ImageProfile;
use Baander\Deployment\Workers\Configuration;
use Baander\Deployment\Workers\Lifecycle;
use Baander\Deployment\Workers\OperatorOutcomeUnconfirmed;
use Baander\Deployment\Workers\StateStore;
use Baander\Filesystem\AtomicFile;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\ProcessResult;
use Baander\Tests\Tooling\Support\DevDataRunner;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use Baander\Tests\Tooling\Support\WorkerCommandExecutor;
use Baander\Tests\Tooling\Support\WorkerReadinessArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WorkerLifecycleTest extends TestCase
{
    private string $directory;
    private StateStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-worker-lifecycle-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $this->directory . '/docker');
        chmod($this->directory . '/docker', 0700);
        AtomicFile::writeJson($this->directory . '/daemon.json', ['daemonId' => 'daemon']);
        $this->store = new class ($this->directory . '/workers') implements StateStore {
            /** @var array<string,mixed>|null */
            private ?array $record = null;
            public function __construct(private readonly string $root) {}
            public function directory(): string
            {
                return $this->root;
            }
            public function load(): ?array
            {
                return $this->record;
            }
            public function save(array $record): void
            {
                $this->record = $record;
            }
        };
    }

    protected function tearDown(): void
    {
        Collector::remove($this->directory);
    }

    /** @param array<string,mixed> $overrides */
    private function configuration(array $overrides = []): Configuration
    {
        $profile = ImageProfile::fromArray([
            'version' => 2,
            'deployment' => json_decode(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1],
            'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320],
        ]);
        return new Configuration(...array_replace([
            'namespace' => 'preset-proof',
            'target' => DevelopmentCommandExecutor::target($this->directory . '/docker'),
            'network' => 'preset-network',
            'workerImage' => 'sha256:' . str_repeat('a', 64),
            'operatorImage' => 'sha256:' . str_repeat('b', 64),
            'layout' => ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']),
            'runtimeEnvironment' => ['APP_ENV' => 'prod', 'DATABASE_URL' => 'postgresql://baander@postgres/baander'],
            'sourceMountPolicy' => 'production',
            'mediaMounts' => [
                ['volume' => 'preset-media', 'target' => '/storage/media', 'role' => 'source', 'readOnly' => true],
                ['volume' => 'preset-derived', 'target' => '/srv/baander/storage', 'role' => 'derived', 'readOnly' => false],
            ],
            'resourceLabels' => ['app.baander.preset.owner' => 'preset-proof'],
            'profile' => $profile,
        ], $overrides));
    }

    /** A command that is killed from outside leaves an outcome that nobody knows. */
    public function testTheOperatorEndsBeforeItsContainerIsKilled(): void
    {
        $pooler = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/postgres/pooler/pgbouncer.ini');
        self::assertSame(1, preg_match('/^query_wait_timeout = (\d+)$/m', $pooler, $queue));
        self::assertEqualsWithDelta(BaanderDriverMiddleware::TCP_USER_TIMEOUT_MILLISECONDS / 1000 + 2 * (int) $queue[1], DeploymentTimeBudget::CONNECT_SECONDS, 0.001);

        $longest = DeploymentTimeBudget::OPERATOR_SECONDS + DeploymentTimeBudget::CLOSING_SECONDS + 2 * DeploymentTimeBudget::CONNECT_SECONDS;
        self::assertLessThanOrEqual(Lifecycle::OPERATOR_SECONDS - 20, $longest, 'The container needs time to start.');
    }

    public function testProductionPreparationWritesAnUnlimitedManifestAndPersistsIntentBeforeCreatingVolumes(): void
    {
        $runner = new WorkerCommandExecutor(function (array $arguments): string {
            if (in_array('info', $arguments, true)) {
                // A single small CPU and little memory still admit a worker pair.
                return '{"ID":"daemon","NCPU":1,"MemTotal":1073741824,"SecurityOptions":["name=seccomp,profile=builtin","name=cgroupns"]}';
            }
            if (in_array('volume', $arguments, true) && in_array('create', $arguments, true)) {
                self::assertSame('preparing', $this->store->load()['phase']);
                return $arguments[array_key_last($arguments)];
            }
            if (in_array('worker-controller', $arguments, true)) {
                return '{"success":true,"action":"status","result":{"state":"ready"}}';
            }
            return '';
        });
        $record = null;
        $configuration = $this->configuration(['logVolume' => 'preset-retained-logs', 'kernelCacheVolume' => 'preset-kernel-cache']);
        $lifecycle = new Lifecycle($this->store, $runner, getenv());
        $lifecycle->prepare($record, $configuration);
        self::assertSame('prepared', $record['phase']);
        self::assertSame($record, $this->store->load());
        self::assertSame($configuration->target, $record['target']);
        self::assertSame('preset-network', $record['network']);
        self::assertArrayNotHasKey('operator_memory_mib', $record);
        $manifest = AtomicFile::readJson($record['directory'] . '/manifest.json');
        $fields = ['version', 'sourceMountPolicy', 'namespace', 'bootId', 'daemonId', 'imageId', 'network', 'dockerBinary', 'dockerEndpoint',
            'autoscaling', 'deploymentProfile', 'deviceGroup', 'scheduledConsoleMiB', 'ipcVolume', 'mediaMounts', 'logVolume', 'kernelCacheVolume'];
        $saved = array_keys($manifest);
        sort($fields);
        sort($saved);
        self::assertSame($fields, $saved);
        self::assertSame(9, $manifest['version']);
        self::assertSame('preset-retained-logs', $manifest['logVolume']);
        self::assertSame('preset-kernel-cache', $manifest['kernelCacheVolume']);
        self::assertNull($manifest['deviceGroup']);
        self::assertSame('production', $manifest['sourceMountPolicy']);
        self::assertSame(320, $manifest['scheduledConsoleMiB']);
        self::assertSame([], Lifecycle::sourceMountArguments($manifest));
        self::assertEquals($configuration->mediaMounts, $manifest['mediaMounts']);
        self::assertSame(['state' => 'ready'], $lifecycle->invoke($record, 'status'));
        $operators = array_filter($runner->calls, static fn(array $call): bool => in_array('worker-controller', $call['arguments'], true) || ($call['arguments'][3] ?? null) === 'create');
        self::assertCount(2, $operators);
        foreach ($operators as $call) {
            foreach (['--memory', '--memory-swap', '--pids-limit', '--cpus', '--cpuset-cpus', '--cpu-shares'] as $limit) {
                self::assertNotContains($limit, $call['arguments']);
            }
        }
    }

    public function testPreparedManifestIsTheShapeTheApplicationOperatorAccepts(): void
    {
        $runner = new WorkerCommandExecutor(static function (array $arguments): string {
            if (in_array('volume', $arguments, true) && in_array('create', $arguments, true)) {
                return $arguments[array_key_last($arguments)];
            }
            return in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '';
        });
        $deployment = AtomicFile::readJson(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/deployment-profile.json');
        $profile = ImageProfile::fromArray(['version' => 2, 'deployment' => $deployment,
            'autoscaling' => AtomicFile::readJson(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/autoscaling-profile.json'),
            'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320]]);
        $record = null;
        new Lifecycle($this->store, $runner, getenv())->prepare($record, $this->configuration(['profile' => $profile, 'mediaMounts' => [
            ['volume' => 'preset-media', 'target' => '/storage/media', 'role' => 'source', 'readOnly' => true],
            ['volume' => 'preset-derived', 'target' => '/srv/baander/storage', 'role' => 'derived', 'readOnly' => false],
            ['volume' => 'preset-state', 'target' => '/srv/baander/var/transcode_state', 'role' => 'derived', 'readOnly' => false],
        ]]));
        $contents = file_get_contents($record['directory'] . '/manifest.json');
        self::assertIsString($contents);
        $manifest = DeploymentOperatorManifest::fromJson($contents, '/srv/baander');
        self::assertSame(320 * 1024 ** 2, $manifest->scheduledConsoleBytes);
        self::assertSame('transcode', $manifest->deploymentProfile->capability);
    }

    public function testHardwareManifestMapsTheDeviceAndItsHostGroupIntoExecutionOnly(): void
    {
        $runner = new WorkerCommandExecutor(static function (array $arguments): string {
            if (in_array('volume', $arguments, true) && in_array('create', $arguments, true)) {
                return $arguments[array_key_last($arguments)];
            }
            return in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '';
        });
        // /dev/null stands in for the render node: a character device whose group the host reports.
        $deployment = new DeploymentProfile(hardware: new HardwareEncoder('vaapi', '/dev/null'));
        $profile = ImageProfile::fromArray(['version' => 2, 'deployment' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'autoscaling' => AtomicFile::readJson(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/autoscaling-profile.json'),
            'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320]]);
        $mounts = [
            ['volume' => 'preset-media', 'target' => '/storage/media', 'role' => 'source', 'readOnly' => true],
            ['volume' => 'preset-derived', 'target' => '/srv/baander/storage', 'role' => 'derived', 'readOnly' => false],
            ['volume' => 'preset-state', 'target' => '/srv/baander/var/transcode_state', 'role' => 'derived', 'readOnly' => false],
        ];
        $record = null;
        new Lifecycle($this->store, $runner, getenv())->prepare($record, $this->configuration(['profile' => $profile, 'mediaMounts' => $mounts]));
        $contents = file_get_contents($record['directory'] . '/manifest.json');
        self::assertIsString($contents);
        $manifest = DeploymentOperatorManifest::fromJson($contents, '/srv/baander');
        self::assertSame(stat('/dev/null')['gid'], $manifest->deviceGroup);
        self::assertEquals($deployment, $manifest->deploymentProfile);
        $environment = new DeploymentRuntimeEnvironment(['BAANDER_DEPLOYMENT_PROFILE' => $deployment->toJson()]);
        $execution = $manifest->recipe(DeploymentUnit::Execution, $environment);
        $control = $manifest->recipe(DeploymentUnit::Control, $environment);
        self::assertSame([['/dev/null'], [stat('/dev/null')['gid']]], [$execution->devices, $execution->groups]);
        self::assertSame([[], []], [$control->devices, $control->groups]);

        $record = null;
        new Lifecycle($this->store, $runner, getenv())->prepare($record, $this->configuration(['profile' => $profile, 'mediaMounts' => $mounts, 'deviceGroup' => 485]));
        self::assertSame(485, AtomicFile::readJson($record['directory'] . '/manifest.json')['deviceGroup']);
    }

    public function testHardwareDeviceThatIsNotADeviceNodeIsRefusedBeforePreparation(): void
    {
        $deployment = new DeploymentProfile(hardware: new HardwareEncoder('vaapi', '/dev/dri/baander-missing-render-node'));
        $profile = ImageProfile::fromArray(['version' => 2, 'deployment' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1], 'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('set hardware.group');
        $this->configuration(['profile' => $profile])->deviceGroup();
    }

    public function testRootlessDaemonIsRefusedBeforeAnythingIsSaved(): void
    {
        $runner = new WorkerCommandExecutor(static fn(): string => '{"ID":"daemon","SecurityOptions":["name=seccomp,profile=builtin","name=rootless"]}');
        $record = null;
        $this->expectExceptionMessage('rootless');
        try {
            new Lifecycle($this->store, $runner, getenv())->prepare($record, $this->configuration());
        } finally {
            self::assertNull($record);
            self::assertNull($this->store->load());
        }
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function unsafeProductionFolders(): iterable
    {
        yield 'writable' => [['readOnly' => false], 'read-only media source'];
        yield 'derived storage' => [['role' => 'derived'], 'read-only media source'];
        yield 'no path' => [['source' => null], 'read-only media source'];
        yield 'over the application' => [['source' => '/srv'], 'own containers use /srv/baander'];
        yield 'over the credentials' => [['source' => '/operator'], 'own containers use /operator'];
        yield 'over the Docker socket' => [['source' => '/run'], 'own containers use /run/docker.sock'];
        yield 'a second option' => [['source' => '/mnt/music,readonly=false'], 'contains a comma'];
        yield 'not canonical' => [['source' => '/mnt/../etc'], 'realpath'];
    }

    /** @param array<string,mixed> $changes */
    #[DataProvider('unsafeProductionFolders')]
    public function testProductionRefusesAFolderThatIsWritableOrCoversTheOperator(array $changes, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        $this->configuration(['mediaMounts' => [array_replace(['source' => '/mnt/music', 'target' => '/media/music', 'role' => 'source', 'readOnly' => true], $changes)]]);
    }

    public function testAProductionControllerMountsAFolderThatItCannotSee(): void
    {
        $folder = '/mnt/baander-test-' . bin2hex(random_bytes(8)) . '/Müsik & Film';
        $runner = new WorkerCommandExecutor(static fn(array $arguments): string => match (true) {
            in_array('info', $arguments, true) => '{"ID":"daemon"}',
            in_array('volume', $arguments, true) && in_array('create', $arguments, true) => $arguments[array_key_last($arguments)],
            in_array('worker-controller', $arguments, true) => json_encode(['success' => true, 'action' => $arguments[array_key_last($arguments)], 'result' => ['state' => 'ready']], JSON_THROW_ON_ERROR),
            default => '',
        });
        $record = null;
        $lifecycle = new Lifecycle($this->store, $runner, getenv());
        $lifecycle->prepare($record, $this->configuration(['mediaMounts' => [
            ['volume' => 'preset-media', 'target' => '/storage/media', 'role' => 'source', 'readOnly' => true],
            ['source' => $folder, 'target' => '/media/music', 'role' => 'source', 'readOnly' => true],
        ]]));
        $lifecycle->invoke($record, 'readiness');
        $lifecycle->invoke($record, 'recover');

        $mount = 'type=bind,src=' . $folder . ',dst=' . $folder . ',readonly,bind-propagation=rprivate,bind-recursive=readonly';
        $placeholder = $folder . ':ro,noexec,nosuid,nodev,size=1m,mode=0555';
        [$validation, $readiness, $recovery] = array_filter($runner->calls, static fn(array $call): bool => in_array('--cgroupns', $call['arguments'], true))
            |> array_values(...)
            |> (static fn(array $calls): array => array_column($calls, 'arguments'));
        foreach ([$validation, $readiness] as $arguments) {
            self::assertContains($mount, $arguments);
            self::assertNotContains($placeholder, $arguments);
        }
        self::assertNotContains($mount, $recovery);
        self::assertContains($placeholder, $recovery);
        $volumes = array_filter($runner->calls, static fn(array $call): bool => in_array('volume', $call['arguments'], true) && in_array('create', $call['arguments'], true));
        self::assertSame(['preset-media', $record['ipc_volume']], array_map(static fn(array $call): string => $call['arguments'][array_key_last($call['arguments'])], $volumes) |> array_values(...));
    }

    public function testOnlyAProductionManifestSkipsTheLookAtTheHost(): void
    {
        $mounts = [['source' => $this->directory . '/missing', 'target' => '/media/music', 'role' => 'source', 'readOnly' => true]];
        self::assertCount(2, Lifecycle::sourceMountArguments(['sourceMountPolicy' => 'production', 'mediaMounts' => $mounts]));
        foreach ([['sourceMountPolicy' => 'local-development'], []] as $policy) {
            try {
                Lifecycle::sourceMountArguments([...$policy, 'mediaMounts' => $mounts]);
                self::fail('A missing development source was mounted.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('recorded source directory changed', $error->getMessage());
            }
        }
    }

    public function testASavedFolderRefusedTodayIsRetired(): void
    {
        foreach (['/home/anna', '/tmp/music', '/var/lib/music'] as $folder) {
            self::assertNotNull(MediaFolders::problem($folder, '/srv/baander'));
            self::assertSame(
                ['--tmpfs', $folder . ':ro,noexec,nosuid,nodev,size=1m,mode=0555'],
                Lifecycle::retirementMountArguments(['mediaMounts' => [['source' => $folder, 'target' => '/media/music', 'role' => 'source', 'readOnly' => true]]], '/srv/baander'),
            );
        }
    }

    public function testOperatorReceiptCombinesShutdownPeakWithFinalDockerState(): void
    {
        [$lifecycle, $record] = $this->measuredOperator();
        self::assertSame(['state' => 'ready'], $lifecycle->invoke($record, 'status'));
        $paths = glob($record['directory'] . '/operator-measurements/status-*.json');
        self::assertCount(1, $paths);
        $receipt = AtomicFile::readJson($paths[0]);
        self::assertSame('complete', $receipt['status']);
        self::assertSame(10485760, $receipt['cgroup']['memoryPeakBytes']);
        self::assertSame(false, $receipt['docker']['oomKilled']);
        self::assertSame('private', $receipt['docker']['cgroupNamespace']);
        self::assertArrayNotHasKey('limits', $receipt);
        self::assertSame(1700, $receipt['startedMonotonic']);
        self::assertSame($record['operator_image'], $receipt['imageId']);
        self::assertSame(0600, fileperms($paths[0]) & 0777);
        self::assertStringNotContainsString('private-password', file_get_contents($paths[0]));
    }

    public function testMissingOperatorShutdownMeasurementStaysIncomplete(): void
    {
        [$lifecycle, $record] = $this->measuredOperator(marker: false);
        self::assertSame(['state' => 'ready'], $lifecycle->invoke($record, 'status'));
        $paths = glob($record['directory'] . '/operator-measurements/status-*.json');
        self::assertCount(1, $paths);
        $receipt = AtomicFile::readJson($paths[0]);
        self::assertSame('incomplete', $receipt['status']);
        self::assertNull($receipt['cgroup']);
        self::assertContains('shutdown-measurement-missing', $receipt['errors']);
    }

    public function testHostCgroupNamespaceCannotProduceACompleteOperatorReceipt(): void
    {
        [$lifecycle, $record] = $this->measuredOperator(cgroupNamespace: 'host');
        $lifecycle->invoke($record, 'status');
        $paths = glob($record['directory'] . '/operator-measurements/status-*.json');
        $receipt = AtomicFile::readJson($paths[0]);
        self::assertSame('incomplete', $receipt['status']);
        self::assertContains('container-state-unconfirmed', $receipt['errors']);
    }

    public function testOperatorContainerLimitsCannotProduceACompleteReceipt(): void
    {
        foreach ([['memory' => 536870912, 'memorySwap' => 536870912], ['memorySwap' => 536870912], ['nanoCpus' => 1000000000], ['pidsLimit' => 64], ['cpuSet' => '0'],
            ['cgroup' => ['memoryMaxBytes' => 536870912]], ['cgroup' => ['swapMaxBytes' => 0]]] as $limit) {
            [$lifecycle, $record] = $this->measuredOperator(limits: $limit);
            self::assertSame(['state' => 'ready'], $lifecycle->invoke($record, 'status'));
            $paths = glob($record['directory'] . '/operator-measurements/status-*.json');
            self::assertCount(1, $paths);
            $receipt = AtomicFile::readJson($paths[0]);
            self::assertSame('incomplete', $receipt['status'], json_encode($limit, JSON_THROW_ON_ERROR));
            self::assertSame(['container-limit-present'], $receipt['errors']);
            Collector::remove($record['directory']);
        }
    }

    public function testOomFailureRetainsFinalStateWithoutFabricatingPeak(): void
    {
        [$lifecycle, $record] = $this->measuredOperator(marker: false, oom: true);
        try {
            $lifecycle->invoke($record, 'status');
            self::fail('Failed operator accepted.');
        } catch (OperatorOutcomeUnconfirmed) {
        }
        $paths = glob($record['directory'] . '/operator-measurements/status-*.json');
        self::assertCount(1, $paths);
        $receipt = AtomicFile::readJson($paths[0]);
        self::assertSame('incomplete', $receipt['status']);
        self::assertTrue($receipt['docker']['oomKilled']);
        self::assertSame(137, $receipt['docker']['exitCode']);
        self::assertNull($receipt['cgroup']);
    }

    /** @param array<string,mixed> $limits container settings, or cgroup values under 'cgroup', that replace the unlimited defaults
     * @return array{Lifecycle,array<string,mixed>}
     */
    private function measuredOperator(bool $marker = true, bool $oom = false, string $cgroupNamespace = 'private', array $limits = []): array
    {
        $record = ['directory' => $this->directory . '/boot', 'namespace' => 'preset-proof', 'boot_id' => str_repeat('a', 32),
            'network' => 'preset-network', 'socket' => '/var/run/docker.sock', 'operator_image' => 'sha256:' . str_repeat('b', 64),
            'layout' => ['version' => 1, 'root' => '/srv/baander'],
            'target' => DevelopmentCommandExecutor::target($this->directory . '/docker')];
        AtomicFile::writeJson($record['directory'] . '/manifest.json', ['mediaMounts' => []]);
        AtomicFile::writeJson($record['directory'] . '/credentials.json', ['controllerDatabaseUrl' => 'private-password']);
        $cgroupLimits = $limits['cgroup'] ?? [];
        unset($limits['cgroup']);
        $runner = new WorkerCommandExecutor(static function (array $arguments) use ($record, $marker, $oom, $cgroupNamespace, $limits, $cgroupLimits): string|ProcessResult {
            if (in_array('info', $arguments, true)) {
                return '{"ID":"daemon"}';
            }
            if (in_array('inspect', $arguments, true) && str_contains(implode(' ', $arguments), 'cgroupNamespace')) {
                return json_encode(['id' => $arguments[array_key_last($arguments)], 'image' => $record['operator_image'], 'status' => 'exited',
                    'running' => false, 'exitCode' => $oom ? 137 : 0, 'oomKilled' => $oom, 'startedAt' => '2026-11-02T10:00:00Z', 'finishedAt' => '2026-11-02T10:00:01Z',
                    'memory' => 0, 'memorySwap' => 0, 'nanoCpus' => 0, 'pidsLimit' => null, 'cpuSet' => '', 'cgroupNamespace' => $cgroupNamespace, ...$limits], JSON_THROW_ON_ERROR);
            }
            if (in_array('worker-controller', $arguments, true)) {
                self::assertSame('private', $arguments[array_search('--cgroupns', $arguments, true) + 1]);
                $paths = glob($record['directory'] . '/operator-measurements/status-*.json');
                $receipt = $paths === [] ? ['nonce' => 'absent'] : AtomicFile::readJson($paths[0]);
                $metrics = ['version' => 1, 'nonce' => $receipt['nonce'], 'startedMonotonic' => 1700.0, 'finishedMonotonic' => 1701.0,
                    'startedEpochSeconds' => 1793613600.0, 'finishedEpochSeconds' => 1793613601.0, 'errors' => [],
                    'cgroup' => [...['identity' => '27:42', 'path' => '/', 'memoryCurrentBytes' => 7340032, 'memoryPeakBytes' => 10485760, 'memoryMaxBytes' => 'max',
                        'memoryEvents' => ['oom' => 0, 'oom_kill' => 0], 'swapCurrentBytes' => 0, 'swapPeakBytes' => 0, 'swapMaxBytes' => 'max',
                        'pidsCurrent' => 2, 'pidsPeak' => null, 'pidsMax' => 'max', 'unwanted' => 'private-password'], ...$cgroupLimits]];
                $stderr = $marker ? "\nBAANDER_OPERATOR_MEASURE_V1:" . $receipt['nonce'] . ':' . json_encode($metrics, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) . "\n" : '';
                return new ProcessResult($oom ? 137 : 0, null, false, false, '{"success":true,"action":"status","result":{"state":"ready"}}', $stderr, 1.0);
            }
            return '';
        });
        return [new Lifecycle($this->store, $runner, getenv()), $record];
    }

    public function testAlreadyRetiredBootRemovesOnlyItsVerifiedControllerTag(): void
    {
        $record = $this->retiredRecord();
        $tag = $record['controller_tag'];
        $present = true;
        $removed = [];
        $runner = new DevDataRunner(static function (array $arguments) use (&$present, &$removed, $record, $tag): string|ProcessResult {
            $args = array_slice($arguments, 3);
            if ($args[0] === 'info') {
                return '{"ID":"daemon"}';
            }
            if (array_slice($args, 0, 2) === ['image', 'inspect']) {
                return $present ? json_encode([['Id' => $record['operator_image']]], JSON_THROW_ON_ERROR)
                    : new ProcessResult(1, null, false, false, '', 'Error response from daemon: No such image: ' . $tag, 0);
            }
            if (array_slice($args, 0, 2) === ['image', 'rm']) {
                $removed[] = $args[2];
                $present = false;
            }
            return '';
        });
        $lifecycle = new Lifecycle($this->store, $runner, getenv());
        $lifecycle->retire($record);
        $lifecycle->retire($record);
        self::assertSame([$tag], $removed);
        self::assertTrue($this->store->load()['controller_tag_cleaned']);
        self::assertSame('retired', $record['phase']);
    }

    public function testRetaggedControllerAliasCannotAuthorizeForeignImageRemoval(): void
    {
        $record = $this->retiredRecord();
        $runner = new DevDataRunner(static fn(array $arguments): string => in_array('info', $arguments, true)
            ? '{"ID":"daemon"}' : json_encode([['Id' => 'sha256:' . str_repeat('c', 64)]], JSON_THROW_ON_ERROR));
        $this->expectExceptionMessage('controller tag no longer identifies');
        try {
            new Lifecycle($this->store, $runner, getenv())->retire($record);
        } finally {
            self::assertFalse(array_any($runner->calls, static fn(array $call): bool => in_array('rm', $call['arguments'], true)));
        }
    }

    public function testControllerCleanupFailureCanRetryAfterDurableRetirement(): void
    {
        $record = $this->retiredRecord();
        $tag = $record['controller_tag'];
        $present = true;
        $attempts = 0;
        $runner = new DevDataRunner(static function (array $arguments) use (&$present, &$attempts, $record, $tag): string|ProcessResult {
            $args = array_slice($arguments, 3);
            if ($args[0] === 'info') {
                return '{"ID":"daemon"}';
            }
            if (array_slice($args, 0, 2) === ['image', 'inspect']) {
                return $present ? json_encode([['Id' => $record['operator_image']]], JSON_THROW_ON_ERROR)
                    : new ProcessResult(1, null, false, false, '', 'Error response from daemon: No such image: ' . $tag, 0);
            }
            if (array_slice($args, 0, 2) === ['image', 'rm']) {
                if (++$attempts === 1) {
                    return new ProcessResult(1, null, false, false, '', 'remove failed', 0);
                }
                $present = false;
            }
            return '';
        });
        $this->store->save($record);
        $lifecycle = new Lifecycle($this->store, $runner, getenv());
        try {
            $lifecycle->retire($record);
            self::fail('Removal failure accepted.');
        } catch (CommandFailure) {
            self::assertSame('retired', $this->store->load()['phase']);
        }
        $lifecycle->retire($record);
        self::assertSame(2, $attempts);
        self::assertTrue($record['controller_tag_cleaned']);
    }

    public function testAControllerTagAContainerStillUsesNeitherBlocksRetirementNorIsForgotten(): void
    {
        $record = $this->retiredRecord();
        $tag = $record['controller_tag'];
        $image = new class {
            public bool $present = true;
            public bool $inUse = true;
            /** @var list<list<string>> */
            public array $removals = [];
        };
        $runner = new DevDataRunner(static function (array $arguments) use ($image, $record, $tag): string|ProcessResult {
            $args = array_slice($arguments, 3);
            if ($args[0] === 'info') {
                return '{"ID":"daemon"}';
            }
            if (array_slice($args, 0, 2) === ['image', 'inspect']) {
                return $image->present ? json_encode([['Id' => $record['operator_image']]], JSON_THROW_ON_ERROR)
                    : new ProcessResult(1, null, false, false, '', 'Error response from daemon: No such image: ' . $tag, 0);
            }
            if (array_slice($args, 0, 2) === ['image', 'rm']) {
                $image->removals[] = array_slice($args, 2);
                if ($image->inUse) {
                    return new ProcessResult(1, null, false, false, '', 'Error response from daemon: conflict: unable to delete '
                        . $tag . ' (must be forced) - container a1220a3b96d1 is using its referenced image 44c07770d3a7', 0);
                }
                $image->present = false;
            }
            if ($args[0] === 'container') {
                self::assertContains('ancestor=' . $record['operator_image'], $args);

                return $image->inUse ? "a1220a3b96d1\n" : '';
            }
            return '';
        });
        $lifecycle = new Lifecycle($this->store, $runner, getenv());
        $lifecycle->retire($record);
        self::assertSame('retired', $record['phase']);
        self::assertSame([$tag => $record['operator_image']], $this->store->load()['held_controller_tags']);

        // The container is replaced; the next cleanup removes the tag.
        $image->inUse = false;
        $lifecycle->retire($record);
        self::assertSame([], $this->store->load()['held_controller_tags']);
        $lifecycle->retire($record);
        self::assertSame([[$tag], [$tag]], $image->removals, 'The removal is never forced and not repeated once it worked.');
    }

    public function testTheNextBootKeepsTheTagsContainersHeld(): void
    {
        $held = ['baander-worker-controller:preset-proof-' . str_repeat('9', 32) => 'sha256:' . str_repeat('b', 64)];
        $record = [...$this->retiredRecord(), 'controller_tag_cleaned' => true, 'held_controller_tags' => $held];
        $previous = $record['boot_id'];
        $runner = new WorkerCommandExecutor(static function (array $arguments) use ($held): string|ProcessResult {
            $args = array_slice($arguments, 3);

            return match (true) {
                $args[0] === 'info' => '{"ID":"daemon"}',
                array_slice($args, 0, 3) === ['image', 'inspect', array_key_first($held)] => json_encode([['Id' => array_first($held)]], JSON_THROW_ON_ERROR),
                array_slice($args, 0, 2) === ['image', 'rm'] => new ProcessResult(1, null, false, false, '', 'conflict', 0),
                array_slice($args, 0, 2) === ['container', 'ls'] => 'a1220a3b96d1',
                array_slice($args, 0, 2) === ['volume', 'create'] => $args[array_key_last($args)],
                default => '',
            };
        });

        new Lifecycle($this->store, $runner, getenv())->prepare($record, $this->configuration());

        self::assertNotSame($previous, $record['boot_id']);
        self::assertSame($held, $this->store->load()['held_controller_tags']);
    }

    public function testOldRetiredRecordDerivesOnlyItsCanonicalControllerTag(): void
    {
        $record = $this->retiredRecord();
        unset($record['controller_tag']);
        $tag = 'baander-worker-controller:preset-proof-' . $record['boot_id'];
        $runner = new DevDataRunner(static fn(array $arguments): string|\Baander\Process\Execution\ProcessResult => in_array('info', $arguments, true)
            ? '{"ID":"daemon"}' : (in_array('inspect', $arguments, true)
                ? new ProcessResult(1, null, false, false, '', 'Error response from daemon: No such image: ' . $tag, 0) : ''));
        new Lifecycle($this->store, $runner, getenv())->retire($record);
        self::assertTrue($record['controller_tag_cleaned']);
        self::assertContains($tag, $runner->calls[1]['arguments']);
    }

    /** @return array<string,mixed> */
    private function retiredRecord(): array
    {
        return ['phase' => 'retired', 'namespace' => 'preset-proof', 'boot_id' => str_repeat('a', 32),
            'operator_image' => 'sha256:' . str_repeat('b', 64),
            'target' => DevelopmentCommandExecutor::target($this->directory . '/docker'),
            'controller_tag' => 'baander-worker-controller:preset-proof-' . str_repeat('a', 32)];
    }

    /** Recovery commits each proof on its own, so a run that ended unconfirmed resumes where it stopped. */
    public function testUnconfirmedRecoveryIsRetriedUntilTheBootIsRetired(): void
    {
        $lifecycle = $this->retiringLifecycle([
            new OperatorOutcomeUnconfirmed('Worker recover was not confirmed; inspect status and use explicit recovery.'),
            ['state' => 'retired'],
        ]);
        $record = $this->runningRecord();
        $lifecycle->retire($record);
        self::assertSame(['status', 'recover', 'recover'], $lifecycle->actions);
        self::assertSame('retired', $record['phase']);
        self::assertSame('retired', $this->store->load()['phase']);
    }

    public function testRecoveryRetriesAreBounded(): void
    {
        $unconfirmed = new OperatorOutcomeUnconfirmed('Worker recover was not confirmed; inspect status and use explicit recovery.');
        $lifecycle = $this->retiringLifecycle([$unconfirmed, $unconfirmed, $unconfirmed, ['state' => 'retired']], containers: 'control execution');
        $record = $this->runningRecord();
        try {
            $lifecycle->retire($record);
            self::fail('Repeated unconfirmed recovery accepted.');
        } catch (OperatorOutcomeUnconfirmed $error) {
            self::assertSame($unconfirmed, $error);
        }
        self::assertSame(['status', 'recover', 'recover', 'recover'], $lifecycle->actions);
        self::assertSame('retirement_unconfirmed', $this->store->load()['phase']);
    }

    /** @return iterable<string,array{\RuntimeException}> */
    public static function failedRetirements(): iterable
    {
        yield 'unconfirmed outcome' => [new OperatorOutcomeUnconfirmed('Worker recover was not confirmed; inspect status and use explicit recovery.')];
        yield 'operator that cannot start' => [new \RuntimeException('docker exited with status 1. network preset-proof-private not found')];
    }

    #[DataProvider('failedRetirements')]
    public function testAFailedRetirementWithoutContainersNamesTheWayOut(\RuntimeException $failure): void
    {
        $lifecycle = $this->retiringLifecycle([$failure, $failure, $failure]);
        $record = $this->runningRecord();
        try {
            $lifecycle->retire($record);
            self::fail('Missing containers were taken as retired.');
        } catch (OperatorOutcomeUnconfirmed $error) {
            self::assertSame($failure, $error->getPrevious());
            self::assertStringContainsString('no container of it exists', $error->getMessage());
            self::assertStringContainsString($failure->getMessage(), $error->getMessage());
            self::assertStringContainsString('--workers-removed', $error->getMessage());
        }
        self::assertSame('retirement_unconfirmed', $this->store->load()['phase']);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function bootsWithoutContainers(): iterable
    {
        yield 'after an unconfirmed retirement' => [['phase' => 'retirement_unconfirmed']];
        yield 'recorded as retired without its operator' => [['phase' => 'retired', 'operator_lost' => true]];
    }

    /** @param array<string,mixed> $state */
    #[DataProvider('bootsWithoutContainers')]
    public function testRemovedContainersRetireThroughTheGivenOperator(array $state): void
    {
        $lifecycle = $this->retiringLifecycle([['state' => 'retired']]);
        $record = array_replace($this->runningRecord(), $state);
        $image = $record['operator_image'];
        $lifecycle->retireRemoved($record, 'sha256:newer-operator');
        self::assertSame(['status', 'recover-removed'], $lifecycle->actions);
        self::assertSame(['sha256:newer-operator'], array_unique($lifecycle->images));
        self::assertSame(['retired', $image], [$record['phase'], $record['operator_image']]);
        self::assertArrayNotHasKey('operator_lost', $this->store->load());
    }

    /** The receipt of an operator whose launcher was killed would refuse every later operator run. */
    public function testRetirementEndsTheOperatorsOfAKilledRunFirst(): void
    {
        $record = $this->runningRecord();
        $docker = $this->directory . '/docker';
        file_put_contents($docker, "#!/bin/sh\necho '{\"ID\":\"daemon\"}'\n");
        chmod($docker, 0700);
        $record['target'] = new Target($docker, 'unix:///run/baander.app-docker.sock', 'daemon', null, null)->toArray();
        $receipt = static fn(array $target): array => ['version' => 1, 'token' => str_repeat('b', 32), 'target' => $target, 'resources' => []];
        $interrupted = $record['directory'] . '/operator-interrupted-resources.json';
        AtomicFile::writeJson($interrupted, $receipt([...$record['target'], 'daemonId' => 'another-daemon']));
        $refused = $this->retiringLifecycle([]);
        try {
            $refused->retire($record);
            self::fail('An operator on another daemon was treated as ended.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('operator ownership differs', $error->getMessage());
        }
        self::assertSame([], $refused->actions);

        AtomicFile::writeJson($interrupted, $receipt($record['target']));
        $lifecycle = $this->retiringLifecycle([['state' => 'retired']]);
        $lifecycle->retire($record);
        self::assertFileDoesNotExist($interrupted);
        self::assertSame(['status', 'recover'], $lifecycle->actions);

        AtomicFile::writeJson($interrupted, $receipt($record['target']));
        $record['phase'] = 'create_unconfirmed';
        $this->retiringLifecycle([])->discard($record);
        self::assertFileDoesNotExist($interrupted, 'An operator left behind could still create a container.');
    }

    public function testContainersThatStillExistAreNeverTreatedAsRemoved(): void
    {
        $lifecycle = $this->retiringLifecycle([], containers: 'control');
        $record = $this->runningRecord();
        try {
            $lifecycle->retireRemoved($record, 'sha256:newer-operator');
            self::fail('A boot with a container was retired as removed.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('still exist: control', $error->getMessage());
        }
        self::assertSame([], $lifecycle->actions);
        self::assertSame('ready', $record['phase']);
    }

    /** @return iterable<string,array{string,string,list<string>}> */
    public static function discardedBoots(): iterable
    {
        yield 'without containers' => ['ready', '', []];
        yield 'with a container' => ['ready', 'control', ['status', 'recover']];
        yield 'without containers after an unconfirmed creation' => ['create_unconfirmed', '', []];
    }

    /** @param list<string> $actions */
    #[DataProvider('discardedBoots')]
    public function testABootDiscardedWithItsDatabaseAsksTheOperatorOnlyToStopContainers(string $phase, string $containers, array $actions): void
    {
        $lifecycle = $this->retiringLifecycle([['state' => 'retired']], $containers);
        $record = [...$this->runningRecord(), 'phase' => $phase];
        $lifecycle->discard($record);
        self::assertSame($actions, $lifecycle->actions);
        self::assertSame('retired', $this->store->load()['phase']);
    }

    /** A timed-out or interrupted operator can still have Docker work in flight; a local refusal is final. */
    #[DataProvider('unrepeatedRecoveryFailures')]
    public function testRecoveryThatDidNotRunToAnUnconfirmedReplyIsNotRepeated(\RuntimeException $failure): void
    {
        $lifecycle = $this->retiringLifecycle([$failure, ['state' => 'retired']], containers: $failure instanceof CommandFailure ? '' : 'control execution');
        $record = $this->runningRecord();
        try {
            $lifecycle->retire($record);
            self::fail('Failed recovery accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['status', 'recover'], $lifecycle->actions);
    }

    /** @return iterable<string,array{\RuntimeException}> */
    public static function unrepeatedRecoveryFailures(): iterable
    {
        yield 'timeout' => [new CommandFailure('operator timed out', 124)];
        yield 'interruption' => [new CommandFailure('operator was interrupted', 143)];
        yield 'missing inputs' => [
            new \RuntimeException('Worker operator inputs are missing or unreadable; preserve the saved ownership record.'),
        ];
    }

    /** The retirement removes the containers, and with them the only word on why the pair ended. */
    #[TestWith(['worker_supervisor_stopped'])]
    #[TestWith(['worker_supervisor_draining'])]
    public function testTheReasonOfAPairThatEndedIsReadFromItsContainers(string $event): void
    {
        $labels = static fn(string $unit): array => ['app.baander.worker.namespace' => 'preset-proof', 'app.baander.worker.boot-id' => str_repeat('a', 32), 'app.baander.worker.role' => $unit];
        $inspected = json_encode([
            ['Id' => 'execution-id', 'Image' => 'sha256:worker', 'Config' => ['Labels' => $labels('execution')],
                'State' => ['Running' => false, 'Status' => 'exited', 'ExitCode' => 1, 'FinishedAt' => '2027-01-02T13:07:22.320123456Z']],
            ['Id' => 'control-id', 'Image' => 'sha256:worker', 'Config' => ['Labels' => $labels('control')], 'State' => ['Running' => true, 'Status' => 'running']],
        ], JSON_THROW_ON_ERROR);
        $output = "ready\n" . '{"event":"' . $event . '","launchAttempts":2,"exitCode":1,"cause":{"reason":"role_failed","failure":"authority_lost"}}' . "\n";
        $runner = new DevDataRunner(static fn(array $arguments): string => match (true) {
            in_array('info', $arguments, true) => '{"ID":"daemon"}',
            in_array('ps', $arguments, true) => "execution-id\ncontrol-id",
            in_array('inspect', $arguments, true) => $inspected,
            in_array('logs', $arguments, true) => end($arguments) === 'execution-id' ? $output : 'not asked for',
            default => '',
        });
        $record = $this->runningRecord();
        AtomicFile::writeJson($record['directory'] . '/manifest.json', ['namespace' => $record['namespace'], 'bootId' => $record['boot_id'], 'imageId' => 'sha256:worker']);
        self::assertSame(
            ['execution' => 'it ended at ' . date(DATE_ATOM, 1798895242) . ' with status 1, {"reason":"role_failed","failure":"authority_lost"}'],
            new Lifecycle($this->store, $runner, getenv())->endings($record),
        );
        self::assertSame(['control' => 'its container is gone', 'execution' => 'its container is gone'], new Lifecycle($this->store, $runner, getenv())->endings(null));
    }

    /**
     * @param list<array<string,mixed>|\Throwable> $recoveries
     * @param string $containers the daemon's containers of the boot
     * @return Lifecycle&object{actions: list<string>, images: list<string>}
     */
    private function retiringLifecycle(array $recoveries, string $containers = ''): Lifecycle
    {
        $missingTag = 'Error response from daemon: No such image: baander-worker-controller:preset-proof-' . str_repeat('a', 32);
        $runner = new DevDataRunner(static fn(array $arguments): string|ProcessResult => match (true) {
            in_array('info', $arguments, true) => '{"ID":"daemon"}',
            in_array('inspect', $arguments, true) => new ProcessResult(1, null, false, false, '', $missingTag, 0),
            in_array('ps', $arguments, true) => $containers,
            default => '',
        });
        return new class ($this->store, $runner, getenv(), $recoveries) extends Lifecycle {
            /** @var list<string> */
            public array $actions = [];
            /** @var list<string> */
            public array $images = [];

            /** @param array<string,string> $environment
             * @param list<array<string,mixed>|\Throwable> $recoveries
             */
            public function __construct(StateStore $store, DevDataRunner $runner, array $environment, private array $recoveries)
            {
                parent::__construct($store, $runner, $environment);
            }

            public function invoke(array $record, string $action): array
            {
                $this->actions[] = $action;
                $this->images[] = $record['operator_image'];
                if ($action === 'status') {
                    return [
                        'namespace' => $record['namespace'],
                        'bootId' => $record['boot_id'],
                        'retirement' => 'none',
                        'reservation' => 'this_boot',
                        'units' => ['control' => [], 'execution' => []],
                    ];
                }
                $outcome = array_shift($this->recoveries) ?? throw new \LogicException('No recovery outcome left.');
                if ($outcome instanceof \Throwable) {
                    throw $outcome;
                }
                return $outcome;
            }

            protected function retryDelay(): void {}
        };
    }

    /** @return array<string,mixed> */
    private function runningRecord(): array
    {
        $directory = $this->directory . '/workers/' . str_repeat('a', 32);
        mkdir($directory, 0700, true);
        $retired = $this->retiredRecord();
        AtomicFile::writeJson($directory . '/manifest.json', ['namespace' => $retired['namespace'], 'bootId' => $retired['boot_id']]);
        return [
            ...$retired,
            'phase' => 'ready',
            'directory' => $directory,
            'ipc_volume' => 'preset-proof-ipc-' . str_repeat('a', 32),
            'cleanup_budget' => 10.0,
        ];
    }

    public function testReadinessRunsTheOperatorOnceBothRecordsReadReady(): void
    {
        $events = [];
        $calls = [];
        // Missing, not ready, then ready; the operator may run only after the third read of each.
        $lifecycle = $this->readinessLifecycle(['control' => [null, false, true], 'execution' => [false, true, true]], null, $events, $calls);
        $record = $this->startedRecord();
        $lifecycle->ready($record);
        self::assertSame('ready', $record['phase']);
        self::assertSame(['read', 'read', 'read', 'read', 'read', 'read', 'readiness'], $events);
        foreach ($calls as $arguments) {
            self::assertNotContains('exec', $arguments);
        }
        $reads = array_filter($calls, static fn(array $arguments): bool => in_array('cp', $arguments, true)) |> array_values(...);
        self::assertSame(['container', 'cp', str_repeat('c', 64) . ':/run/baander-worker/' . str_repeat('a', 32) . '/control-readiness.json', '-'], array_slice($reads[0], -4));
        $lookups = array_filter($calls, static fn(array $arguments): bool => in_array('ps', $arguments, true));
        self::assertCount(1, $lookups, 'The unit containers were looked up again.');
    }

    public function testRecordsThatNeverTurnReadyStillGetOneOperatorRunThatReportsTheFailure(): void
    {
        $events = [];
        $calls = [];
        $failure = new OperatorOutcomeUnconfirmed('Worker readiness was not confirmed; inspect status and use explicit recovery.');
        $lifecycle = $this->readinessLifecycle(['control' => [true], 'execution' => [false]], $failure, $events, $calls);
        $record = $this->startedRecord();
        try {
            $lifecycle->ready($record, Lifecycle::READINESS_RUN_SECONDS + 0.2);
            self::fail('A pair that never settled was reported ready.');
        } catch (OperatorOutcomeUnconfirmed $error) {
            self::assertSame($failure, $error);
        }
        $runs = array_filter($events, static fn(string $event): bool => $event === 'readiness');
        self::assertSame(['readiness'], array_values($runs));
        self::assertSame('readiness', $events[array_key_last($events)]);
        self::assertContains('read', $events);
        self::assertSame('started', $record['phase']);
    }

    /** While both records read ready and the operator rejects, each pass runs it again; the run at the final window has the last word. */
    public function testAnOperatorThatRejectsSettledRecordsRunsAgainOnEachPass(): void
    {
        $events = [];
        $calls = [];
        $failure = new OperatorOutcomeUnconfirmed('Worker readiness was not confirmed; inspect status and use explicit recovery.');
        $lifecycle = $this->readinessLifecycle(['control' => [true], 'execution' => [true]], $failure, $events, $calls);
        $record = $this->startedRecord();
        try {
            $lifecycle->ready($record, Lifecycle::READINESS_RUN_SECONDS + 0.2);
            self::fail('A pair the operator rejected was reported ready.');
        } catch (OperatorOutcomeUnconfirmed $error) {
            self::assertSame($failure, $error);
        }
        $passes = intdiv(count($events) - 1, 3);
        self::assertGreaterThanOrEqual(1, $passes);
        $expected = [...array_merge(...array_fill(0, $passes, ['read', 'read', 'readiness'])), 'readiness'];
        self::assertSame($expected, $events);
        self::assertSame('started', $record['phase']);
    }

    /** @return iterable<string,array{ProcessResult|\Throwable}> */
    public static function interruptedReads(): iterable
    {
        yield 'a copy cancelled by an interrupt' => [new ProcessResult(130, null, false, true, '', '', 0.1, requestedSignal: 2)];
        yield 'a copy ended by a signal' => [new ProcessResult(143, 15, false, false, '', '', 0.1)];
        yield 'a copy that timed out' => [new ProcessResult(124, null, true, false, '', '', 10.0)];
        yield 'the executor refusing work after an interrupt' => [new CommandFailure('Execution interrupted.', 130)];
        yield 'the executor budget running out' => [new CommandFailure('Execution budget expired.', 124)];
    }

    /** An interrupt or a timeout while the records are read ends the wait at once instead of reading as a record that is not ready yet. */
    #[DataProvider('interruptedReads')]
    public function testAnInterruptedRecordReadEndsTheWait(ProcessResult|\Throwable $read): void
    {
        $events = [];
        $calls = [];
        $lifecycle = $this->readinessLifecycle(['control' => [false, $read, true], 'execution' => [false]], null, $events, $calls);
        $record = $this->startedRecord();
        try {
            $lifecycle->ready($record);
            self::fail('An interrupted readiness wait went on.');
        } catch (CommandFailure $error) {
            self::assertTrue($error->getCode() === 124 || $error->getCode() >= 128, $error->getMessage());
        }
        self::assertSame(['read', 'read', 'read'], $events, 'Nothing ran after the interrupted read.');
        self::assertSame('started', $record['phase']);
    }

    /** A command that failed with its own exit status, however high, leaves the record unread, not the wait interrupted. */
    public function testACommandsOwnHighExitStatusIsNotAnInterrupt(): void
    {
        $events = [];
        $calls = [];
        $failed = new CommandFailure('docker exited with status 137.', 137, new ProcessResult(137, null, false, false, '', 'Error response from daemon: container stopped', 0.1));
        $lifecycle = $this->readinessLifecycle(['control' => [$failed, true], 'execution' => [true]], null, $events, $calls);
        $record = $this->startedRecord();
        $lifecycle->ready($record);
        self::assertSame(['read', 'read', 'read', 'readiness'], $events);
        self::assertSame('ready', $record['phase']);
    }

    /** @return array<string,mixed> */
    private function startedRecord(): array
    {
        $directory = $this->directory . '/workers/' . str_repeat('a', 32);
        mkdir($directory, 0700, true);
        AtomicFile::writeJson($directory . '/manifest.json', ['namespace' => 'preset-proof', 'bootId' => str_repeat('a', 32), 'imageId' => 'sha256:' . str_repeat('a', 64)]);
        return ['phase' => 'started', 'namespace' => 'preset-proof', 'boot_id' => str_repeat('a', 32), 'directory' => $directory,
            'target' => DevelopmentCommandExecutor::target($this->directory . '/docker')];
    }

    /**
     * A lifecycle whose unit containers serve readiness records in the given order, one per read,
     * the last repeating. True and false are the records the supervisor's writer publishes for a
     * ready and a not-ready unit, null is a missing record, and a process result or a throwable
     * is what the copy returns or throws. The operator confirms readiness unless a failure is
     * given.
     *
     * @param array<string,list<bool|null|ProcessResult|\Throwable>> $records
     * @param list<string> $events Each record read and each operator run, in order.
     * @param list<list<string>> $calls Each Docker command.
     */
    private function readinessLifecycle(array $records, ?\Throwable $failure, array &$events, array &$calls): Lifecycle
    {
        $ids = ['control' => str_repeat('c', 64), 'execution' => str_repeat('e', 64)];
        $archives = [];
        foreach (['control', 'execution'] as $unit) {
            foreach ([true, false] as $ready) {
                $archives[$unit][(int) $ready] = $this->publishedRecord($unit, $ready);
            }
        }
        $runner = new DevDataRunner(static function (array $arguments) use (&$events, &$calls, &$records, $ids, $archives): string|ProcessResult {
            $calls[] = $arguments;
            if (in_array('info', $arguments, true)) {
                return '{"ID":"daemon"}';
            }
            if (in_array('ps', $arguments, true)) {
                return implode("\n", $ids);
            }
            if (in_array('inspect', $arguments, true)) {
                return json_encode(array_map(
                    static fn(string $unit): array => ['Id' => $ids[$unit], 'Image' => 'sha256:' . str_repeat('a', 64), 'State' => ['Running' => true],
                        'Config' => ['Labels' => ['app.baander.worker.namespace' => 'preset-proof', 'app.baander.worker.boot-id' => str_repeat('a', 32), 'app.baander.worker.role' => $unit]]],
                    ['control', 'execution'],
                ), JSON_THROW_ON_ERROR);
            }
            if (in_array('cp', $arguments, true)) {
                $events[] = 'read';
                $unit = array_search(strstr($arguments[count($arguments) - 2], ':', true), $ids, true);
                $read = count($records[$unit]) > 1 ? array_shift($records[$unit]) : $records[$unit][0];
                if ($read instanceof \Throwable) {
                    throw $read;
                }
                return match ($read) {
                    null => new ProcessResult(1, null, false, false, '', 'Error response from daemon: Could not find the file', 0),
                    true, false => $archives[$unit][(int) $read],
                    default => $read,
                };
            }
            return '';
        });
        $operator = static function (string $action) use (&$events, $failure): array {
            $events[] = $action;
            if ($failure !== null) {
                throw $failure;
            }
            return ['readiness' => 'ready'];
        };
        return new class ($this->store, $runner, getenv(), $operator) extends Lifecycle {
            /**
             * @param array<string,string> $environment
             * @param \Closure(string): array<string,mixed> $operator
             */
            public function __construct(StateStore $store, DevDataRunner $runner, array $environment, private readonly \Closure $operator)
            {
                parent::__construct($store, $runner, $environment);
            }

            public function invoke(array $record, string $action): array
            {
                return ($this->operator)($action);
            }

            protected function readinessDelay(): void
            {
                usleep(20_000);
            }
        };
    }

    /** The unit's record as the supervisor's writer publishes it for this boot, in the tar stream `docker container cp` writes. */
    private function publishedRecord(string $unit, bool $ready): string
    {
        $directory = $this->directory . '/ipc';
        $boot = $directory . '/' . str_repeat('a', 32);
        if (!is_dir($boot)) {
            mkdir($boot, 0700, true);
        }
        $autoscaling = new WorkerAutoscalingProfile();
        $deployment = new DeploymentProfile();
        $workers = array_map(static fn(): int => 1, WorkerReadinessObservation::layout($unit, $autoscaling, $deployment));
        new WorkerReadinessRecord($directory, 'preset-proof', str_repeat('a', 32), $unit, $autoscaling, $deployment)
            ->publish(1, $ready ? $workers : [], $ready ? null : ['reason' => 'awaiting_observation'], 0.0);
        $path = WorkerReadinessFile::path($directory, str_repeat('a', 32), $unit);
        $json = file_get_contents($path);
        self::assertIsString($json);
        return WorkerReadinessArchive::of($unit, $json);
    }

    public function testUncertainCreationIsSavedWithoutDevelopmentInstanceState(): void
    {
        $lifecycle = new class ($this->store, new WorkerCommandExecutor(static fn(): string => ''), getenv()) extends Lifecycle {
            public function invoke(array $record, string $action): array
            {
                throw new \RuntimeException('create transport interrupted');
            }
        };
        $record = ['phase' => 'prepared', 'namespace' => 'preset-proof'];
        try {
            $lifecycle->start($record);
            self::fail('Unconfirmed creation accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame('create transport interrupted', $error->getMessage());
        }
        self::assertSame('create_unconfirmed', $this->store->load()['phase']);
        $this->expectExceptionMessage('already attempted');
        $lifecycle->start($record);
    }
}
