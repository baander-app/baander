<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Shared\Application\DTO\MediaSlotBounds;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Swoole\Drain\DrainBudget;
use App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment;
use App\Shared\Infrastructure\Worker\OutOfMemoryKillOrder;
use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\Sources\JsonDocument;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Deployment\Database\Pooler;
use Baander\Deployment\Database\PostgresConfiguration;
use Baander\Deployment\Database\PostgresSettings;
use Baander\Deployment\Preset;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\GeneratedSecrets;
use Baander\Deployment\Presets\RedisCredentials;
use Baander\Deployment\Presets\Renderer;
use Baander\Deployment\Presets\StateStore;
use Baander\Deployment\Profiles\ImageProfile;
use Baander\Deployment\Workers\KillOrder;
use Baander\Filesystem\AtomicFile;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Yaml\Yaml;

final class PresetDeploymentTest extends TestCase
{
    /** An image of another source revision than every other image of these tests. */
    private const string EARLIER_IMAGE = 'baander/fixture:earlier';

    /** The web server's and the worker pair's server connections at each shipped size, in GB, and the pair's for `transcode` where it has more. */
    private const array POOLS = [1 => [3, 2, 2], 2 => [4, 2, 2], 4 => [8, 3, 3], 8 => [10, 4, 4], 16 => [20, 6, 7], 32 => [40, 6, 8], 64 => [60, 6, 9]];

    /** The secrets and passwords a configuration may leave out for the preset to generate. */
    private const array GENERATED = ['APP_SECRET', 'STREAM_URL_HMAC_SECRET', 'AUTH_TOTP_ENCRYPTION_KEY', 'DB_PASSWORD', 'REDIS_PASSWORD'];

    /** @return array<string,mixed> A remux deployment of two web workers, four database slots, one consumer and two copy slots. */
    public static function configuration(): array
    {
        return [
            'version' => 2, 'name' => 'baander-preset', 'capability' => 'remux',
            'size' => ['webWorkers' => 2, 'databaseSlots' => 4, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 128, 'workMemMiB' => 4, 'copySlots' => 2],
            'origin' => 'http://baander.app:8080',
            'listen' => ['address' => '127.0.0.1', 'port' => 8080],
            'images' => array_fill_keys(['application', 'worker', 'operator', 'postgres', 'gateway', 'redis'], 'baander/fixture:local'),
            'environment' => ['APP_SECRET' => str_repeat('a1', 32), 'STREAM_URL_HMAC_SECRET' => str_repeat('b2', 32), 'AUTH_TOTP_ENCRYPTION_KEY' => 'cHJpdmF0ZS10b3RwLWVuY3J5cHRpb24ta2V5LTMyYiE=', 'DB_USERNAME' => 'baander', 'DB_PASSWORD' => 'private-database-secret-of-the-preset-tests', 'DB_DATABASE' => 'baander', 'REDIS_PASSWORD' => 'private-redis-secret-of-the-preset-tests'],
        ];
    }

    /**
     * A transcode deployment of four web workers, ten database slots and four consumers.
     *
     * @param array<string,int> $size
     * @return array<string,mixed>
     */
    public static function transcodeConfiguration(array $size = []): array
    {
        return array_replace(self::configuration(), ['capability' => 'transcode',
            'size' => [...['webWorkers' => 4, 'databaseSlots' => 10, 'ordinaryConsumers' => 4, 'sharedBuffersMiB' => 256, 'workMemMiB' => 16], ...$size]]);
    }

    /** @return array<string,mixed> The remux configuration without the named environment variables. */
    private static function configurationWithout(string ...$variables): array
    {
        $data = self::configuration();
        $data['environment'] = array_diff_key($data['environment'], array_flip($variables));

        return $data;
    }

    public function testManagedLoggingUsesPinnedCollectorAndRetainedDedicatedVolumes(): void
    {
        $configuration = Configuration::fromArray(self::configuration());
        $target = new Target('/usr/bin/docker', 'unix:///run/owner/docker.sock', 'captured-daemon', null, null);
        $compose = Renderer::render($configuration, $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $this->profile(), 'max_connections = 21', 'owner', [
            'target' => $target->toArray(), 'credentials' => '/private/log-credentials', 'boot' => 'fresh-web-boot',
        ]);
        $agent = $compose['services']['log-agent'];
        self::assertSame(['-n', '-c', '/usr/local/etc/php/roles/log-agent.ini', '/srv/baander/bin/log-agent.php'], $agent['command']);
        $config = json_decode($agent['environment']['BAANDER_LOG_AGENT_CONFIG'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('captured-daemon', $config['expectedDaemonId']);
        self::assertSame('owner', $config['containerGroups'][0]['labels']['org.baander.preset.owner']);
        self::assertSame('owner', $agent['labels']['org.baander.preset.owner']);
        self::assertSame('/run/baander-docker-proxy/docker.sock', $config['dockerSocket']);
        self::assertTrue($agent['volumes'][2]['read_only']);
        self::assertSame('/var/log/baander/web/fresh-web-boot', $compose['services']['web']['environment']['BAANDER_LOG_DIR']);
        self::assertContains(['type' => 'volume', 'source' => 'kernel_cache', 'target' => '/srv/baander/var/cache'], $compose['services']['web']['volumes']);
        self::assertSame('1', $compose['services']['web']['environment']['BAANDER_SHARED_KERNEL_CACHE']);
        self::assertSame(['name' => $configuration->name . '-kernel-cache', 'external' => true], $compose['volumes']['kernel_cache']);
        self::assertTrue($compose['volumes']['logs']['external']);
        self::assertTrue($compose['volumes']['log_index']['external']);
        self::assertNotContains('/run/baander-log-docker.sock', array_column($compose['services']['web']['volumes'], 'target'));
    }

    public function testTheLogAgentReachesDockerOnlyThroughAReadOnlyProxy(): void
    {
        $configuration = Configuration::fromArray(self::configuration());
        $target = new Target('/usr/bin/docker', 'unix:///run/owner/docker.sock', 'captured-daemon', null, null);
        $compose = Renderer::render($configuration, $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $this->profile(), 'max_connections = 21', 'owner', [
            'target' => $target->toArray(), 'credentials' => '/private/log-credentials', 'boot' => 'fresh-web-boot',
        ]);
        $proxy = $compose['services']['docker-proxy'];
        $sockets = static fn(array $service): array => array_filter($service['volumes'] ?? [], static fn(array $mount): bool => $mount['source'] === '/run/owner/docker.sock') |> array_values(...);

        foreach ($compose['services'] as $name => $service) {
            self::assertSame($name === 'docker-proxy', $sockets($service) !== [], $name . ' mounts the Docker socket');
            self::assertSame(in_array($name, ['docker-proxy', 'log-agent'], true), in_array('docker_proxy', array_column($service['volumes'] ?? [], 'source'), true), $name . ' shares the proxy socket');
        }
        self::assertSame($this->images()['gateway']['id'], $proxy['image']);
        self::assertSame('none', $proxy['network_mode']);
        self::assertArrayNotHasKey('networks', $proxy);
        self::assertArrayNotHasKey('ports', $proxy);
        self::assertSame(['ALL'], $proxy['cap_drop']);
        self::assertArrayNotHasKey('cap_add', $proxy);
        self::assertTrue($proxy['read_only']);
        self::assertSame(KillOrder::DOCKER_PROXY, $proxy['oom_score_adj']);
        self::assertSame('service_started', $compose['services']['log-agent']['depends_on']['docker-proxy']['condition']);
        self::assertSame(['name' => 'baander-preset-docker-proxy', 'external' => true], $compose['volumes']['docker_proxy']);
        $nginx = Renderer::configurationFiles($configuration, 'max_connections = 21')['docker_proxy_configuration'];
        self::assertSame('nginx.conf', $nginx['name']);
        self::assertStringContainsString("limit_except GET {\n                deny all;", $nginx['content']);
        // PCRE's $ also matches before a final newline, and proxy_pass sends the decoded $uri.
        self::assertSame(1, preg_match_all('#^\s*location ~ "\^[^"\n]*\\\\z" \{$#m', $nginx['content']));
        self::assertStringContainsString('proxy_pass http://docker$uri$is_args$args;', $nginx['content']);
        self::assertStringContainsString('server unix:/run/baander-log-docker.sock;', $nginx['content']);
        self::assertStringContainsString('listen unix:/run/baander-docker-proxy/docker.sock;', $nginx['content']);
        self::assertStringContainsString("location / {\n            return 403;", $nginx['content']);
        self::assertContains(['type' => 'volume', 'source' => 'docker_proxy_configuration', 'target' => '/etc/baander-docker-proxy', 'read_only' => true], $proxy['volumes']);
        self::assertSame('application', Preset::helperRoles(true)['seed-docker-proxy-configuration']);
    }

    public function testRenderedServicesCarryNoContainerLimitsAndRenderTheKillOrder(): void
    {
        $remux = Configuration::fromArray(self::configuration());
        $transcode = Configuration::fromArray(self::transcodeConfiguration());
        self::assertSame(['redisMaxmemoryMiB' => 192], $remux->resources);
        self::assertSame($remux->resources, $transcode->resources);
        foreach ([['resources' => ['webMemoryMiB' => 1536]], ['resources' => ['operatorMemoryMiB' => 512]], ['resources' => ['postgresMemoryMiB' => 1536]], ['controlCpuSet' => [0]], ['executionCpuSet' => [1]]] as $override) {
            try {
                Configuration::fromArray(array_replace(self::configuration(), $override));
                self::fail('Accepted a container limit or CPU set.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('Unknown key', $error->getMessage());
            }
        }
        self::assertSame('remux', $remux->capability);
        self::assertSame('transcode', $transcode->capability);
        self::assertSame('baander-preset-media', $remux->volumes['media']);
        self::assertSame('private-database-secret-of-the-preset-tests', $remux->environment['DB_PASSWORD']);
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        $scores = ['web' => KillOrder::WEB, 'postgres' => KillOrder::POSTGRES, 'pooler' => KillOrder::POOLER, 'redis' => KillOrder::REDIS, 'gateway' => KillOrder::GATEWAY];
        foreach ([[$remux, $this->profile()], [$transcode, $this->profile('transcode')]] as [$configuration, $profile]) {
            $compose = Renderer::render($configuration, $this->images(), $layout, $profile, 'max_connections = 21', 'owner');
            self::assertSame(array_keys($scores), array_keys($compose['services']));
            foreach ($compose['services'] as $name => $service) {
                foreach (['mem_limit', 'memswap_limit', 'mem_reservation', 'pids_limit', 'cpus', 'cpu_shares', 'cpuset', 'cpu_quota', 'cpu_period', 'deploy'] as $limit) {
                    self::assertArrayNotHasKey($limit, $service, $configuration->capability . ' ' . $name . ' ' . $limit);
                }
                self::assertSame($scores[$name], $service['oom_score_adj'], $configuration->capability . ' ' . $name);
                self::assertSame($configuration->capability, $service['labels']['org.baander.deployment.capability'], $name);
            }
            self::assertStringContainsString('--maxmemory 192mb', implode(' ', $compose['services']['redis']['command']));
        }
        $target = new Target('/usr/bin/docker', 'unix:///run/owner/docker.sock', 'captured-daemon', null, null);
        $logged = Renderer::render($remux, $this->images(), $layout, $this->profile(), 'max_connections = 21', 'owner', [
            'target' => $target->toArray(), 'credentials' => '/private/log-credentials', 'boot' => 'fresh-web-boot',
        ]);
        foreach ($logged['services'] as $name => $service) {
            self::assertSame(['driver' => 'local', 'options' => ['max-size' => '50m', 'max-file' => '5']], $service['logging'] ?? null, $name);
            foreach (['mem_limit', 'memswap_limit', 'mem_reservation', 'pids_limit', 'cpus', 'cpu_shares', 'cpuset', 'cpu_quota', 'cpu_period', 'deploy'] as $limit) {
                self::assertArrayNotHasKey($limit, $service, $name . ' ' . $limit);
            }
        }
    }

    public function testKillOrderSacrificesWebAndMediaWorkBeforeStatefulServices(): void
    {
        $order = [
            'web' => KillOrder::WEB,
            'media work' => OutOfMemoryKillOrder::MEDIA_WORK,
            'execution unit' => OutOfMemoryKillOrder::EXECUTION_UNIT,
            'redis' => KillOrder::REDIS,
            'gateway' => KillOrder::GATEWAY,
            'postgres' => KillOrder::POSTGRES,
        ];
        self::assertSame([900, 600, 300, 100, 0, -500], array_values($order));
        $scores = array_values($order);
        $sorted = $scores;
        rsort($sorted);
        self::assertSame($sorted, $scores);
        self::assertSame(count($scores), array_unique($scores) |> count(...));
        self::assertSame(KillOrder::POSTGRES, KillOrder::POOLER);
        self::assertSame(KillOrder::POSTGRES, OutOfMemoryKillOrder::CONTROL_UNIT);
        self::assertLessThan(0, KillOrder::POSTGRES);
    }

    public function testRemuxRendersItsSharedCopyProfileAndNativeLimitsUnchanged(): void
    {
        $application = new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2);
        $deployment = json_decode($application->toJson(), true, flags: JSON_THROW_ON_ERROR);
        $runtime = ['phpHeapMiB' => $application->phpHeapMiB(), 'phpProcessMemoryMiB' => $application->phpProcessMemoryMiB(),
            'nativeManagerHeapMiB' => $application->nativeManagerHeapMiB(), 'nativeCommandLimit' => $application->nativeCommandLimit(),
            'nativeResultLimit' => $application->nativeResultLimit(), 'nativeClientLimit' => $application->nativeClientLimit(),
            'mediaHelperLimit' => $application->mediaHelperLimit(), 'scheduledConsoleMiB' => $application->phpProcessMemoryMiB()];
        $profile = ImageProfile::fromArray(['version' => 2, 'deployment' => $deployment, 'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1], 'runtime' => $runtime]);
        $before = $profile->toArray();
        $configuration = Configuration::fromArray(self::configuration());
        self::assertSame(['capability' => 'remux', 'webWorkers' => 2, 'doctrinePoolSlots' => 4, 'ordinaryConsumerLimit' => 1, 'sharedCopySlots' => 2,
            'videoEncoderSlots' => null, 'audioEncoderSlots' => null, 'phpHeapMiB' => 256, 'workerLayout' => 'split', 'hardware' => null], $configuration->profileSettings());
        $compose = Renderer::render($configuration, $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $profile, 'max_connections = 21', 'owner');
        $rendered = json_decode(str_replace('$$', '$', $compose['services']['web']['environment']['BAANDER_DEPLOYMENT_PROFILE']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($profile->deployment, $rendered);
        $renderedJson = json_encode($rendered, JSON_THROW_ON_ERROR);
        self::assertEquals($application, DeploymentProfile::fromJson($renderedJson));
        self::assertSame([2, 0, 0], [$rendered['sharedCopySlots'], $rendered['videoEncoderSlots'], $rendered['audioEncoderSlots']]);
        self::assertSame($rendered, json_decode(Renderer::workerEnvironment($configuration, $profile)['BAANDER_DEPLOYMENT_PROFILE'], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($before, $profile->toArray());
        self::assertSame($profile->fingerprint(), $compose['services']['web']['labels']['org.baander.deployment.fingerprint']);
    }

    public function testRootlessDaemonIsRefusedBeforeRendering(): void
    {
        KillOrder::assertApplicable(['SecurityOptions' => ['name=apparmor', 'name=seccomp,profile=builtin', 'name=cgroupns']]);
        KillOrder::assertApplicable([]);
        foreach (['name=rootless', 'name=rootless,detail=1'] as $option) {
            try {
                KillOrder::assertApplicable(['SecurityOptions' => ['name=seccomp,profile=builtin', $option]]);
                self::fail('Accepted a rootless daemon.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('rootless', $error->getMessage());
            }
        }
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $commands = [];
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command) use (&$commands): ProcessResult {
            $arguments = array_slice($command->argv, 3);
            $commands[] = $arguments;
            $output = $arguments[0] === 'info' ? '{"ID":"owned-daemon","SecurityOptions":["name=seccomp,profile=builtin","name=rootless","name=cgroupns"]}' : '';
            return new ProcessResult(0, null, false, false, $output, '', 0);
        });
        try {
            try {
                new Preset($store, new Client($executor, $target, []), $executor, [])->render(Configuration::fromArray(self::configuration()));
                self::fail('Rendered for a rootless daemon.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('negative out-of-memory scores', $error->getMessage());
            }
            self::assertSame(['info'], array_column($commands, 0));
            self::assertNull($store->load());
        } finally {
            Collector::remove($directory);
        }
    }

    public function testPlaceholderSecretsAreRefusedBeforeAnyDockerCommand(): void
    {
        $data = self::configuration();
        $data['environment']['STREAM_URL_HMAC_SECRET'] = 'replace-with-a-separate-private-random-value';
        $configuration = Configuration::fromArray($data);
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $commands = [];
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command) use (&$commands): ProcessResult {
            $commands[] = $command->argv;
            return new ProcessResult(0, null, false, false, '', '', 0);
        });
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $preset = new Preset(new StateStore($directory), new Client($executor, $target, []), $executor, []);
        try {
            foreach (['render', 'start'] as $action) {
                try {
                    $preset->{$action}($configuration);
                    self::fail($action . ' accepted a placeholder secret.');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('Replace the placeholder value of STREAM_URL_HMAC_SECRET before deploying.', $error->getMessage());
                }
            }
            self::assertSame([], $commands);
        } finally {
            Collector::remove($directory);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function committedSecrets(): iterable
    {
        $variables = ['APP_SECRET' => 'APP_SECRET', 'STREAM_URL_HMAC_SECRET' => 'STREAM_URL_HMAC_SECRET', 'AUTH_TOTP_ENCRYPTION_KEY' => 'AUTH_TOTP_ENCRYPTION_KEY', 'REDIS_PASSWORD' => 'REDIS_PASSWORD'];
        $urls = ['DATABASE_URL' => 'DB_PASSWORD', 'DATABASE_CONTROL_URL' => 'DB_PASSWORD', 'REDIS_URL' => 'REDIS_PASSWORD', 'REDIS_TEST_ADMIN_DSN' => 'REDIS_PASSWORD'];
        $root = dirname(__DIR__, 3);
        $sources = [];
        foreach (['.env.dev', '.env.example', '.env.test'] as $file) {
            $sources[$file] = new Dotenv()->parse((string) file_get_contents($root . '/' . $file), $file);
        }
        // The test stack's compose file commits the application's credentials again, and the
        // PostgreSQL superuser's and the Redis administrator's besides.
        $services = Yaml::parseFile($root . '/compose.test.yaml')['services'];
        $sources['compose.test.yaml'] = $services['app']['environment'];
        yield 'compose.test.yaml POSTGRES_PASSWORD' => ['DB_PASSWORD', $services['postgres']['environment']['POSTGRES_PASSWORD']];
        yield 'compose.test.yaml REDISCLI_AUTH' => ['REDIS_PASSWORD', $services['redis']['environment']['REDISCLI_AUTH']];
        foreach ($sources as $file => $values) {
            foreach ($variables as $variable => $setting) {
                if (($values[$variable] ?? '') !== '') {
                    yield $file . ' ' . $variable => [$setting, $values[$variable]];
                }
            }
            foreach ($urls as $variable => $setting) {
                $password = rawurldecode((string) parse_url($values[$variable] ?? '', PHP_URL_PASS));
                if ($password !== '') {
                    yield $file . ' ' . $variable => [$setting, $password];
                }
            }
        }
    }

    #[DataProvider('committedSecrets')]
    public function testThePresetRefusesEverySecretATrackedEnvironmentFileCommits(string $setting, string $value): void
    {
        $data = self::configuration();
        $data['environment'][$setting] = $value;

        try {
            Configuration::fromArray($data)->assertDeployable();
            self::fail('Rendering accepted a committed ' . $setting . '.');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString($setting, $refused->getMessage());
            self::assertStringNotContainsString($value, $refused->getMessage());
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function shortSecrets(): iterable
    {
        // The same 44 characters decode as base64 to 33 bytes; hexadecimal digits are measured as hexadecimal.
        yield '44-character hexadecimal APP_SECRET' => ['APP_SECRET', str_repeat('a1b2', 11), 'APP_SECRET holds less than 256 bits'];
        yield 'stream secret in no accepted encoding' => ['STREAM_URL_HMAC_SECRET', str_repeat('k9!x', 16), 'STREAM_URL_HMAC_SECRET is neither hexadecimal nor base64 or base64url'];
        yield '31-character database password' => ['DB_PASSWORD', str_repeat('d', 31), 'DB_PASSWORD is shorter than 32 characters'];
        yield '31-character Redis password' => ['REDIS_PASSWORD', str_repeat('r', 31), 'REDIS_PASSWORD is shorter than 32 characters'];
        yield '31-byte TOTP key' => ['AUTH_TOTP_ENCRYPTION_KEY', str_repeat("\x02", 31) |> base64_encode(...), 'AUTH_TOTP_ENCRYPTION_KEY is shorter than 32 bytes'];
        // The cipher takes a key of exactly 32 bytes.
        yield '33-byte TOTP key' => ['AUTH_TOTP_ENCRYPTION_KEY', str_repeat("\x02", 33) |> base64_encode(...), 'AUTH_TOTP_ENCRYPTION_KEY is longer than 32 bytes'];
    }

    #[DataProvider('shortSecrets')]
    public function testRenderingRefusesAShortSecretOrPassword(string $setting, string $value, string $problem): void
    {
        $data = self::configuration();
        $data['environment'][$setting] = $value;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($problem);
        Configuration::fromArray($data)->assertDeployable();
    }

    public function testRenderingAcceptsSecretsOf256BitsAndPasswordsOf32Characters(): void
    {
        $data = self::configuration();
        $data['environment'] = [
            'APP_SECRET' => str_repeat('a1b2', 16),
            'STREAM_URL_HMAC_SECRET' => '-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_-_8',
            'DB_PASSWORD' => str_repeat('d@:%', 8),
            'REDIS_PASSWORD' => str_repeat('r', 32),
        ] + $data['environment'];

        Configuration::fromArray($data)->assertDeployable();
        $this->addToAssertionCount(1);
    }

    public function testThePresetRefusesTheTestSecretsCommittedBeforeTheFloorRose(): void
    {
        // Git history keeps both, and each still reads as base64url of 32 bytes or more.
        $retired = ['APP_SECRET' => 'test-only-app-secret-never-use-in-production', 'STREAM_URL_HMAC_SECRET' => 'test-only-stream-url-secret-never-use-in-production'];
        foreach ($retired as $setting => $value) {
            $data = self::configuration();
            $data['environment'][$setting] = $value;
            try {
                Configuration::fromArray($data)->assertDeployable();
                self::fail('Rendering accepted the retired test value of ' . $setting . '.');
            } catch (\InvalidArgumentException $refused) {
                self::assertStringContainsString($setting . ' is a value the repository commits.', $refused->getMessage());
            }
        }
    }

    public function testAConfigurationMayOmitEachSecretThePresetGenerates(): void
    {
        $configuration = Configuration::fromArray(self::configurationWithout(...self::GENERATED));

        self::assertSame(self::GENERATED, $configuration->missingSecrets());
        self::assertSame(['DB_USERNAME' => 'baander', 'DB_DATABASE' => 'baander'], $configuration->environment);
        // Without its secrets a configuration renders nothing: render and start resolve them first.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('AUTH_TOTP_ENCRYPTION_KEY is not set.');
        $configuration->assertDeployable();
    }

    public function testPresetRefusesATotpEncryptionKeyThatIsPresentButBlank(): void
    {
        $data = self::configuration();
        $data['environment']['AUTH_TOTP_ENCRYPTION_KEY'] = ' ';
        $this->expectExceptionMessage('Missing or invalid AUTH_TOTP_ENCRYPTION_KEY.');
        Configuration::fromArray($data);
    }

    /** @return iterable<string, array{string}> */
    public static function absentVolumeAnswers(): iterable
    {
        // The two wordings of an absent volume the preset reads as a new installation.
        yield 'get NAME: no such volume' => ["Error response from daemon: get operator-named-database: no such volume\n"];
        yield 'No such volume: NAME' => ["Error: No such volume: operator-named-database\n"];
    }

    #[DataProvider('absentVolumeAnswers')]
    public function testAFirstStartGeneratesEverySecretTheConfigurationOmitsAndSaysWhereTheyAreKept(string $answer): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $data = self::configurationWithout(...self::GENERATED);
        $data['volumes'] = ['postgres' => 'operator-named-database'];
        $absent = new ProcessResult(1, null, false, false, "[]\n", $answer, 0);
        $commands = [];
        $notices = [];
        $preset = $this->presetAnswering($directory, $absent, $commands, $notices);
        try {
            $configuration = self::resolveSecrets($preset, $data);

            $configuration->assertDeployable();
            self::assertSame(['info', 'volume'], array_column($commands, 0));
            self::assertContains('operator-named-database', $commands[1]);
            self::assertCount(1, $notices);
            foreach (self::GENERATED as $variable) {
                self::assertStringContainsString($variable, $notices[0]);
                self::assertStringNotContainsString($configuration->environment[$variable], $notices[0]);
            }
            self::assertStringContainsString($directory . '/generated-secrets', $notices[0]);
        } finally {
            Collector::remove($directory);
        }
    }

    public function testADaemonThatGivesNoAnswerAboutTheDatabaseVolumeGeneratesNothing(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $unanswered = new ProcessResult(1, null, false, false, '', "Cannot connect to the Docker daemon at unix:///run/baander.app-docker.sock. Is the docker daemon running?\n", 0);
        $commands = [];
        $notices = [];
        $preset = $this->presetAnswering($directory, $unanswered, $commands, $notices);
        try {
            $error = null;
            try {
                self::resolveSecrets($preset, self::configurationWithout(...self::GENERATED));
            } catch (\RuntimeException $unanswered) {
                $error = $unanswered;
            }
            self::assertNotNull($error, 'Read an unanswered question as a new installation.');
            self::assertStringContainsString('Cannot tell whether the volume baander-preset-postgres exists', $error->getMessage());
            self::assertSame([], glob($directory . '/generated-secrets/*') ?: []);
            self::assertSame([], $notices);
        } finally {
            Collector::remove($directory);
        }
    }

    public function testASecretTheConfigurationSuppliesIsUsedAndALaterStartChangesNoKeptSecret(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $absent = new ProcessResult(1, null, false, false, "[]\n", "Error response from daemon: get baander-preset-postgres: no such volume\n", 0);
        $present = new ProcessResult(0, null, false, false, '[{"Name":"baander-preset-postgres"}]', '', 0);
        $commands = [];
        $notices = [];
        try {
            $first = self::resolveSecrets($this->presetAnswering($directory, $absent, $commands, $notices), self::configurationWithout(...self::GENERATED));
            $kept = [];
            foreach (self::GENERATED as $variable) {
                $kept[$variable] = hash_file('sha256', $directory . '/generated-secrets/' . $variable);
            }
            $supplied = str_repeat('c3', 32);
            $data = self::configurationWithout(...self::GENERATED);
            $data['environment']['APP_SECRET'] = $supplied;
            $notices = [];

            $second = self::resolveSecrets($this->presetAnswering($directory, $present, $commands, $notices), $data);

            self::assertSame($supplied, $second->environment['APP_SECRET']);
            self::assertNotSame($supplied, $first->environment['APP_SECRET']);
            foreach (array_diff(self::GENERATED, ['APP_SECRET']) as $variable) {
                self::assertSame($first->environment[$variable], $second->environment[$variable], $variable);
            }
            foreach (self::GENERATED as $variable) {
                self::assertSame($kept[$variable], hash_file('sha256', $directory . '/generated-secrets/' . $variable), $variable);
            }
            self::assertSame([], $notices);
        } finally {
            Collector::remove($directory);
        }
    }

    public function testStartRefusesAMissingAppSecretOverADatabaseVolumeBeforeItStopsAnything(): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands): void {
            try {
                $deployment->start(Configuration::fromArray(self::configurationWithout('APP_SECRET', 'STREAM_URL_HMAC_SECRET')));
                self::fail('Generated an APP_SECRET for a deployment that has data.');
            } catch (\InvalidArgumentException $refused) {
                self::assertStringContainsString('APP_SECRET', $refused->getMessage());
                self::assertStringContainsString('baander-preset-postgres', $refused->getMessage());
            }
            self::assertSame(['info', 'volume'], array_column($commands, 0));
            self::assertSame('starting', $store->load()['phase']);
            self::assertSame([], glob($store->directory . '/generated-secrets/*') ?: []);
        });
    }

    public function testStartRefusesToGoBackToAKeptSecretBeforeItStopsAnything(): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands): void {
            // Kept from an earlier start. The saved deployment last ran on the values its configuration supplied.
            $directory = $store->directory . '/generated-secrets';
            new GeneratedSecrets($directory)->resolve(self::GENERATED, 'baander-preset-postgres', static fn(): bool => false, []);
            $kept = hash_file('sha256', $directory . '/APP_SECRET');
            try {
                $deployment->start(Configuration::fromArray(self::configurationWithout('APP_SECRET')));
                self::fail('Went back to a kept APP_SECRET the deployment no longer runs on.');
            } catch (\InvalidArgumentException $refused) {
                self::assertStringContainsString('APP_SECRET', $refused->getMessage());
                self::assertStringContainsString($directory, $refused->getMessage());
            }
            self::assertSame([], $commands);
            self::assertSame('starting', $store->load()['phase']);
            self::assertSame($kept, hash_file('sha256', $directory . '/APP_SECRET'));
        });
    }

    public function testAStartThatFailsAfterGeneratingASecretCanBeRunAgain(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $present = new ProcessResult(0, null, false, false, '[{"Name":"baander-preset-postgres"}]', '', 0);
        $commands = [];
        $notices = [];
        try {
            // The last render used a Redis password the configuration supplied, and no file is kept for it.
            $supplied = Configuration::fromArray(self::configuration());
            new StateStore($directory)->save(['version' => 1, 'phase' => 'stopped', 'configuration' => $supplied->toArray()]);
            $data = self::configurationWithout('REDIS_PASSWORD');

            $first = self::resolveSecrets($this->presetAnswering($directory, $present, $commands, $notices), $data);
            // The start then failed before it rendered, and the operator runs it again.
            $second = self::resolveSecrets($this->presetAnswering($directory, $present, $commands, $notices), $data);

            self::assertNotSame($supplied->environment['REDIS_PASSWORD'], $first->environment['REDIS_PASSWORD']);
            self::assertSame($first->environment['REDIS_PASSWORD'], $second->environment['REDIS_PASSWORD']);
            self::assertCount(1, $notices);
        } finally {
            Collector::remove($directory);
        }
    }

    public function testASuppliedSecretBelowTheFloorIsRefusedBeforeAnythingIsGenerated(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $data = self::configurationWithout('APP_SECRET', 'STREAM_URL_HMAC_SECRET', 'AUTH_TOTP_ENCRYPTION_KEY', 'REDIS_PASSWORD');
        $data['environment']['DB_PASSWORD'] = str_repeat('d', 31);
        $configuration = Configuration::fromArray($data);
        $commands = [];
        $notices = [];
        $preset = $this->presetAnswering($directory, new ProcessResult(1, null, false, false, '', 'Error response from daemon: get baander-preset-postgres: no such volume', 0), $commands, $notices);
        try {
            foreach (['render', 'start'] as $action) {
                try {
                    $preset->{$action}($configuration);
                    self::fail($action . ' accepted a 31-character database password.');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('Generate private values before deploying: DB_PASSWORD is shorter than 32 characters.', $error->getMessage());
                }
            }
            self::assertSame([], $commands);
            self::assertSame([], glob($directory . '/generated-secrets/*') ?: []);
        } finally {
            Collector::remove($directory);
        }
    }

    public function testPoolsAndConnectionsAreDerivedFromTheDeploymentSize(): void
    {
        $remux = Pooler::pools($this->profile()->deployment);
        self::assertSame(['application' => 8, 'worker' => 3, 'control' => 4, 'direct' => 4], $remux);
        self::assertSame(22, Pooler::maxConnections($remux));
        $transcode = Pooler::pools($this->profile('transcode')->deployment);
        self::assertSame(['application' => 20, 'worker' => 7, 'control' => 8, 'direct' => 4], $transcode);
        self::assertSame(42, Pooler::maxConnections($transcode));
        self::assertSame($transcode, Pooler::defaultPools());

        foreach ([[self::configuration(), $remux, 22], [self::transcodeConfiguration(), $transcode, 42]] as [$data, $pools, $connections]) {
            $configuration = Configuration::fromArray($data);
            $content = PostgresConfiguration::render($configuration->size['sharedBuffersMiB'], $configuration->size['workMemMiB'], $pools);
            $rendered = Renderer::configurationFiles($configuration, $content)['postgres_configuration']['content'];
            $settings = new PostgresSettings($rendered)->expectedSettings();
            self::assertSame((string) $connections, $settings['max_connections'], $configuration->capability);
            self::assertSame((string) Pooler::SUPERUSER_SLOTS, $settings['superuser_reserved_connections'], $configuration->capability);
        }
    }

    public function testConfigurationVolumesAreNamedAfterTheirContent(): void
    {
        $configuration = Configuration::fromArray(self::configuration());
        $files = Renderer::configurationFiles($configuration, 'max_connections = 21');
        self::assertSame($files, Renderer::configurationFiles($configuration, 'max_connections = 21'));
        foreach ($files as $role => $file) {
            self::assertSame($configuration->name . '-' . str_replace('_', '-', $role) . '-' . substr(hash('xxh128', $file['content']), 0, 16), $file['volume']);
        }
        $changed = Renderer::configurationFiles($configuration, 'max_connections = 22');
        self::assertNotSame($files['postgres_configuration']['volume'], $changed['postgres_configuration']['volume']);
        self::assertSame($files['gateway_configuration']['volume'], $changed['gateway_configuration']['volume']);
    }

    public function testPostgresMemoryIsDerivedFromSharedBuffers(): void
    {
        foreach ([128 => ['64MB', '32MB', '512MB'], 1024 => ['256MB', '128MB', '4096MB']] as $sharedBuffers => [$maintenance, $autovacuum, $cache]) {
            $settings = new PostgresSettings(PostgresConfiguration::render($sharedBuffers, 8, Pooler::defaultPools()))->expectedSettings();
            self::assertSame(
                [$sharedBuffers . 'MB', '8MB', $maintenance, $autovacuum, $cache],
                [$settings['shared_buffers'], $settings['work_mem'], $settings['maintenance_work_mem'], $settings['autovacuum_work_mem'], $settings['effective_cache_size']],
            );
        }
    }

    public function testDevelopmentDatabaseConfigurationIsTheRenderedDefaultDeployment(): void
    {
        $example = Configuration::fromArray(JsonDocument::read(dirname(__DIR__, 3) . '/deploy/preset/example-16gb-transcode.json'));
        self::assertSame(
            PostgresConfiguration::render($example->size['sharedBuffersMiB'], $example->size['workMemMiB'], Pooler::defaultPools()),
            file_get_contents(dirname(__DIR__, 3) . '/docker/postgres/conf/postgresql.conf'),
        );
        $compose = file_get_contents(dirname(__DIR__, 3) . '/docker-compose.yml');
        self::assertIsString($compose);
        foreach (['APPLICATION' => 'application', 'WORKER' => 'worker', 'CONTROL' => 'control'] as $variable => $pool) {
            self::assertSame(1, preg_match_all('/^\s+BAANDER_POOLER_' . $variable . '_POOL_SIZE:\s*"?(\d+)"?\s*$/m', $compose, $matches), $variable);
            self::assertSame(Pooler::defaultPools()[$pool], (int) $matches[1][0], $variable);
        }
    }

    public function testConfigurationRejectsRetiredKeysOutOfRangeSizesAndHostSourceMounts(): void
    {
        self::assertSame(DrainBudget::MINIMUM_DEADLINE_SECONDS, Configuration::MINIMUM_WEB_DRAIN_SECONDS);
        $data = self::configuration();
        $size = $data['size'];
        foreach ([
            [['capability' => 'tiny'], 'Select the transcode or remux deployment capability.'],
            [['profile' => 'remux'], 'Unknown key in preset configuration.'],
            [['media' => ['videoSlots' => 8]], 'Unknown key in preset configuration.'],
            [['version' => 1], 'Unsupported preset configuration version.'],
            [['size' => ['sharedBuffersMiB' => 16] + $size], 'Deployment size requires sharedBuffersMiB between 32 and 16384.'],
            [['size' => ['workMemMiB' => 2048] + $size], 'Deployment size requires workMemMiB between 1 and 1024.'],
            [['size' => array_diff_key($size, ['copySlots' => true])], 'Deployment size requires copySlots.'],
            [['size' => array_diff_key($size, ['webWorkers' => true])], 'Deployment size requires webWorkers.'],
            [['volumes' => ['media' => '/home/operator/music']], 'Persistent storage requires named Docker volumes.'],
            [['environment' => $data['environment'] + ['BAANDER_DEPLOYMENT_PROFILE' => '{}']], 'Deployment derives environment variable BAANDER_DEPLOYMENT_PROFILE.'],
            [['environment' => $data['environment'] + ['OAUTH_ACCESS_TOKEN_SECRET_PATH' => '/run/baander/access-token.secret']], 'Deployment derives environment variable OAUTH_ACCESS_TOKEN_SECRET_PATH.'],
            [['environment' => $data['environment'] + ['OAUTH_ACCESS_TOKEN_SIGNING' => 'RS256']], 'OAUTH_ACCESS_TOKEN_SIGNING must be hmac, the default, or rsa.'],
            ...array_map(
                static fn(string $level): array => [['environment' => $data['environment'] + ['BAANDER_LOG_LEVEL' => $level]], 'BAANDER_LOG_LEVEL must be error, the default, or one of debug, info, notice, warning, critical, alert, emergency.'],
                ['', 'INFO', 'verbose'],
            ),
            ...array_map(
                static fn(string $deadline): array => [['environment' => $data['environment'] + ['WEB_DRAIN_SECONDS' => $deadline]], 'WEB_DRAIN_SECONDS must be a whole number of seconds, at least 8.'],
                ['7', '0', '-1', '8.5', 'abc'],
            ),
            ...array_map(
                static fn(string $choice): array => [['environment' => $data['environment'] + ['WEB_QUERIES_YIELD' => $choice]], 'WEB_QUERIES_YIELD must be true, or false, the default.'],
                ['', '1', 'on', 'TRUE'],
            ),
            [
                ['environment' => $data['environment'] + ['TRUSTED_PROXIES' => '192.0.2.10']],
                'Deployment derives TRUSTED_PROXIES from the gateway; declare reverse proxies in front of the gateway in listen.frontProxies.',
            ],
            [['network' => ['subnet' => '10.231.0.4/28']], 'The edge network subnet must be an IPv4 network address with a prefix of /29 or shorter.'],
            [['network' => ['subnet' => '10.231.0.0/30']], 'The edge network subnet must be an IPv4 network address with a prefix of /29 or shorter.'],
            [['network' => ['subnet' => 'fd00:baa::/64']], 'The edge network subnet must be an IPv4 network address with a prefix of /29 or shorter.'],
            [['network' => ['subnet6' => 'fd00:baa:231::4/64']], 'The edge network subnet6 must be an IPv6 network address with a prefix of /125 or shorter.'],
            [['network' => ['subnet6' => 'fd00:baa:231::/126']], 'The edge network subnet6 must be an IPv6 network address with a prefix of /125 or shorter.'],
            [['network' => ['subnet6' => '10.231.1.0/28']], 'The edge network subnet6 must be an IPv6 network address with a prefix of /125 or shorter.'],
            [['network' => ['gateway' => '10.231.0.1']], 'Unknown key in network configuration.'],
            [['network' => ['ipv6' => 'false']], 'network.ipv6 must be true or false.'],
            [
                ['network' => ['ipv6' => false, 'subnet6' => 'fd00:baa:231::/64']],
                'An IPv4-only edge network takes no network.subnet6; remove it or set network.ipv6 to true.',
            ],
            [
                ['listen' => ['address' => '127.0.0.1', 'port' => 8080, 'frontProxies' => ['192.0.2.10; allow all']]],
                'listen.frontProxies must list IP addresses or CIDR ranges.',
            ],
            [
                ['listen' => ['address' => '127.0.0.1', 'port' => 8080, 'frontProxies' => '192.0.2.10']],
                'listen.frontProxies must list IP addresses or CIDR ranges.',
            ],
        ] as [$override, $message]) {
            try {
                Configuration::fromArray(array_replace($data, $override));
                self::fail('Accepted an invalid preset configuration: ' . $message);
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
    }

    public function testTranscodeSizeCarriesItsMediaSlotsIntoTheRenderedProfile(): void
    {
        $configuration = Configuration::fromArray(self::transcodeConfiguration(['videoSlots' => 4, 'audioSlots' => 0]));
        self::assertSame([4, 0], [$configuration->profileSettings()['videoEncoderSlots'], $configuration->profileSettings()['audioEncoderSlots']]);
        self::assertSame(0, $configuration->profileSettings()['sharedCopySlots']);
        self::assertSame(['videoSlots' => 4, 'audioSlots' => 0], array_intersect_key($configuration->toArray()['size'], ['videoSlots' => true, 'audioSlots' => true]));
        self::assertEquals($configuration, Configuration::fromArray($configuration->toArray()));
        $partial = Configuration::fromArray(self::transcodeConfiguration(['audioSlots' => 6]));
        self::assertSame([null, 6], [$partial->profileSettings()['videoEncoderSlots'], $partial->profileSettings()['audioEncoderSlots']]);
        $unset = Configuration::fromArray(self::transcodeConfiguration());
        self::assertSame([null, null], [$unset->profileSettings()['videoEncoderSlots'], $unset->profileSettings()['audioEncoderSlots']]);
        self::assertArrayNotHasKey('videoSlots', $unset->toArray()['size']);

        $deployment = new DeploymentProfile(videoEncoderSlots: 4, audioEncoderSlots: 0);
        $profile = ImageProfile::fromArray([
            'version' => 2,
            'deployment' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1],
            'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320, 'nativeCommandLimit' => $deployment->nativeCommandLimit()],
        ]);
        $compose = Renderer::render($configuration, $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $profile, 'max_connections = 35', 'owner');
        $rendered = $compose['services']['web']['environment']['BAANDER_DEPLOYMENT_PROFILE'];
        self::assertEquals($deployment, DeploymentProfile::fromJson($rendered));
        self::assertEquals($deployment, DeploymentProfile::fromJson(Renderer::workerEnvironment($configuration, $profile)['BAANDER_DEPLOYMENT_PROFILE']));
        self::assertSame($profile->fingerprint(), $compose['services']['web']['labels']['org.baander.deployment.fingerprint']);
    }

    public function testTranscodeCarriesItsHardwareEncoderToTheProfileAndNoComposeService(): void
    {
        $hardware = ['accelerator' => 'vaapi', 'device' => '/dev/dri/renderD128', 'group' => 485];
        $configuration = Configuration::fromArray(self::transcodeConfiguration() + ['hardware' => $hardware]);
        self::assertSame(['accelerator' => 'vaapi', 'device' => '/dev/dri/renderD128'], $configuration->hardware());
        self::assertSame(['accelerator' => 'vaapi', 'device' => '/dev/dri/renderD128'], $configuration->profileSettings()['hardware']);
        self::assertSame(485, $configuration->hardwareGroup());
        self::assertSame([null, null], [$configuration->profileSettings()['videoEncoderSlots'], $configuration->profileSettings()['audioEncoderSlots']]);
        self::assertSame($hardware, $configuration->toArray()['hardware']);
        self::assertEquals($configuration, Configuration::fromArray($configuration->toArray()));
        $derived = Configuration::fromArray(self::transcodeConfiguration() + ['hardware' => ['accelerator' => 'nvenc']]);
        self::assertSame(['accelerator' => 'nvenc', 'device' => null], $derived->hardware());
        self::assertNull($derived->hardwareGroup());

        $deployment = new DeploymentProfile(hardware: new HardwareEncoder('vaapi', '/dev/dri/renderD128'));
        $profile = ImageProfile::fromArray([
            'version' => 2,
            'deployment' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1],
            'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320],
        ]);
        $compose = Renderer::render($configuration, $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $profile, 'max_connections = 35', 'owner');
        $profileJson = str_replace('$$', '$', $compose['services']['web']['environment']['BAANDER_DEPLOYMENT_PROFILE']);
        self::assertEquals($deployment, DeploymentProfile::fromJson($profileJson));
        self::assertEquals($deployment, DeploymentProfile::fromJson(Renderer::workerEnvironment($configuration, $profile)['BAANDER_DEPLOYMENT_PROFILE']));
        // Only the execution worker, which the worker lifecycle creates, receives the device.
        foreach ($compose['services'] as $name => $service) {
            foreach (['devices', 'group_add', 'gpus', 'device_cgroup_rules', 'privileged', 'cap_add'] as $field) {
                self::assertArrayNotHasKey($field, $service, $name . ' must not receive ' . $field);
            }
            foreach (['cpus', 'cpu_shares', 'cpuset', 'mem_limit', 'memswap_limit', 'pids_limit', 'deploy'] as $limit) {
                self::assertArrayNotHasKey($limit, $service, $name . ' must not carry ' . $limit);
            }
        }
        self::assertNotSame($this->profile('transcode')->fingerprint(), $compose['services']['web']['labels']['org.baander.deployment.fingerprint']);
    }

    public function testHardwareEncoderConfigurationRequiresItsShapeAndATranscodeDeployment(): void
    {
        foreach ([
            ['vaapi', 'hardware must be an object.'],
            [['device' => '/dev/dri/renderD128'], 'Missing or invalid accelerator.'],
            [['accelerator' => 'vaapi', 'device' => 128], 'Missing or invalid device.'],
            [['accelerator' => 'vaapi', 'device' => '/dev/dri/renderD128', 'group' => -1], 'The hardware encoder group must be a numeric group ID.'],
            [['accelerator' => 'vaapi', 'device' => '/dev/dri/renderD128', 'group' => '485'], 'The hardware encoder group must be a numeric group ID.'],
            [['accelerator' => 'vaapi', 'devices' => ['/dev/dri/renderD128']], 'Unknown key in hardware encoder configuration.'],
        ] as [$hardware, $message]) {
            try {
                Configuration::fromArray(self::transcodeConfiguration() + ['hardware' => $hardware]);
                self::fail('Accepted an invalid hardware encoder: ' . $message);
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        $this->expectExceptionMessage('A remux deployment runs no hardware encoder.');
        Configuration::fromArray(self::configuration() + ['hardware' => ['accelerator' => 'vaapi', 'device' => '/dev/dri/renderD128']]);
    }

    public function testThePoolerClientLimitIsTheOneTheSlotMaximumsAreDerivedFrom(): void
    {
        $configuration = file_get_contents(dirname(__DIR__, 3) . '/docker/postgres/pooler/pgbouncer.ini');
        self::assertIsString($configuration);
        self::assertSame(1, preg_match_all('/^max_client_conn\s*=\s*(\d+)\s*$/m', $configuration, $matches));
        self::assertSame(MediaSlotBounds::POOLER_CLIENT_LIMIT, (int) $matches[1][0]);
    }

    public function testThePoolerBoundsItsServerConnectionsAsTheApplicationBoundsItsOwn(): void
    {
        $settings = parse_ini_file(dirname(__DIR__, 3) . '/docker/postgres/pooler/pgbouncer.ini', true, INI_SCANNER_RAW);
        self::assertIsArray($settings);
        $bounds = array_map(intval(...), $settings['pgbouncer']);

        self::assertSame(BaanderDriverMiddleware::TCP_USER_TIMEOUT_MILLISECONDS, $bounds['tcp_user_timeout']);
        self::assertSame(BaanderDriverMiddleware::KEEPALIVE_IDLE_SECONDS, $bounds['tcp_keepidle']);
        self::assertSame(BaanderDriverMiddleware::KEEPALIVE_INTERVAL_SECONDS, $bounds['tcp_keepintvl']);
        self::assertSame(BaanderDriverMiddleware::TCP_USER_TIMEOUT_MILLISECONDS, $bounds['query_wait_timeout'] * 1000);
        self::assertGreaterThan($bounds['server_connect_timeout'], $bounds['query_wait_timeout'], 'A queued query must outlive one failed connect.');
        self::assertGreaterThan($bounds['server_login_retry'], $bounds['query_wait_timeout'], 'A queued query must outlive the pause before the next login.');
    }

    public function testThePoolerKeepsTheLimitsOfTheWebServersQueriesPerClient(): void
    {
        $settings = parse_ini_file(dirname(__DIR__, 3) . '/docker/postgres/pooler/pgbouncer.ini', true, INI_SCANNER_RAW);
        self::assertIsArray($settings);

        self::assertSame('statement_timeout, lock_timeout', $settings['pgbouncer']['track_extra_parameters']);
    }

    public function testEachCapabilityRefusesTheOtherCapabilitysMediaSlots(): void
    {
        foreach ([
            [self::configuration(), ['videoSlots' => 8], 'Unknown key in deployment size for remux.'],
            [self::configuration(), ['audioSlots' => 0], 'Unknown key in deployment size for remux.'],
            [self::transcodeConfiguration(), ['copySlots' => 2], 'Unknown key in deployment size for transcode.'],
        ] as [$data, $slots, $message]) {
            try {
                Configuration::fromArray(array_replace($data, ['size' => [...$data['size'], ...$slots]]));
                self::fail('Accepted another capability\'s media slots: ' . json_encode($slots));
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
    }

    public function testSizeSettingsRequireKnownKeysAndWholeNonNegativeCounts(): void
    {
        foreach ([
            [['subtitleSlots' => 1], 'Unknown key in deployment size for transcode.'],
            [['videoSlots' => -1], 'Deployment size videoSlots must be a non-negative integer.'],
            [['audioSlots' => '12'], 'Deployment size audioSlots must be a non-negative integer.'],
            [['videoSlots' => 2.0], 'Deployment size videoSlots must be a non-negative integer.'],
            [['webWorkers' => '4'], 'Deployment size webWorkers must be a non-negative integer.'],
        ] as [$size, $message]) {
            try {
                Configuration::fromArray(self::transcodeConfiguration($size));
                self::fail('Accepted invalid size settings: ' . $message);
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
    }

    public function testEachShippedExampleValidatesAndRendersItsCapability(): void
    {
        $examples = glob(dirname(__DIR__, 3) . '/deploy/preset/example-*.json') ?: [];
        self::assertCount(14, $examples);
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        foreach ($examples as $path) {
            $document = JsonDocument::read($path);
            $configuration = Configuration::fromArray($document);
            // An example sets none of the secrets: a copy deploys as it is, and the preset generates them.
            self::assertSame(self::GENERATED, $configuration->missingSecrets(), $path);
            $configuration = $configuration->withSecrets(self::configuration()['environment']);
            self::assertStringEndsWith('-' . $configuration->capability . '.json', $path);
            // Each example spells out the dual-stack default and the edge network's subnet in both families.
            self::assertSame(['subnet' => '10.231.0.0/28', 'ipv6' => true, 'subnet6' => 'fd00:baa:231::/64'], $document['network'], $path);
            $settings = $configuration->profileSettings();
            $deployment = new DeploymentProfile(
                $settings['capability'],
                $settings['webWorkers'],
                $settings['doctrinePoolSlots'],
                $settings['ordinaryConsumerLimit'],
                $settings['sharedCopySlots'],
                $settings['videoEncoderSlots'],
                $settings['audioEncoderSlots'],
                phpHeapMiB: $settings['phpHeapMiB'],
                workerLayout: $settings['workerLayout'],
            );
            // The size's shared buffers derive the heap: the two smallest steps run 128 MiB, the 4 to 16 GB steps the 256 default, and the two largest 512.
            self::assertSame($configuration->size['sharedBuffersMiB'] <= 64 ? 128 : ($configuration->size['sharedBuffersMiB'] >= 512 ? 512 : 256), $deployment->phpHeapMiB(), $path);
            // The 1 and 2 GB steps run the compact worker layout; 4 GB and up keep split.
            self::assertSame(1, preg_match('~/example-(\d+)gb-[a-z]+\.json\z~', $path, $size), $path);
            self::assertSame((int) $size[1] <= 2 ? 'compact' : 'split', $deployment->workerLayout, $path);
            $profile = ImageProfile::fromArray(['version' => 2, 'deployment' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR),
                'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1], 'runtime' => ['phpHeapMiB' => $deployment->phpHeapMiB(), 'scheduledConsoleMiB' => $deployment->phpProcessMemoryMiB()]]);
            $pools = Pooler::pools($profile->deployment);
            $postgres = PostgresConfiguration::render($configuration->size['sharedBuffersMiB'], $configuration->size['workMemMiB'], $pools);
            $compose = Renderer::render($configuration, $this->images(), $layout, $profile, $postgres, 'owner');
            self::assertEquals($deployment, DeploymentProfile::fromJson($compose['services']['web']['environment']['BAANDER_DEPLOYMENT_PROFILE']), $path);
            self::assertSame((string) $pools['application'], $compose['services']['pooler']['environment']['BAANDER_POOLER_APPLICATION_POOL_SIZE'], $path);
            [$web, $remux, $transcode] = self::POOLS[(int) $size[1]];
            self::assertSame([$web, $configuration->capability === 'remux' ? $remux : $transcode], [$pools['application'], $pools['worker']], $path);
            self::assertSame((string) Pooler::maxConnections($pools), new PostgresSettings($postgres)->expectedSettings()['max_connections'], $path);
        }
    }

    public function testRenderedEnvironmentsDisableTelemetryUnlessTheOperatorSetsIt(): void
    {
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        $default = Configuration::fromArray(self::configuration());
        $web = Renderer::render($default, $this->images(), $layout, $this->profile(), 'max_connections = 21', 'owner')['services']['web']['environment'];
        self::assertSame('false', $web['OTEL_ENABLED']);
        self::assertArrayNotHasKey('OTEL_EXPORTER_OTLP_ENDPOINT', $web);
        $worker = Renderer::workerEnvironment($default, $this->profile());
        self::assertSame('false', $worker['OTEL_ENABLED']);
        self::assertArrayNotHasKey('OTEL_EXPORTER_OTLP_ENDPOINT', $worker);

        $data = self::configuration();
        $data['environment'] += ['OTEL_ENABLED' => 'true', 'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector.baander.app:4318'];
        $configured = Configuration::fromArray($data);
        $web = Renderer::render($configured, $this->images(), $layout, $this->profile(), 'max_connections = 21', 'owner')['services']['web']['environment'];
        $worker = Renderer::workerEnvironment($configured, $this->profile());
        foreach ([$web, $worker] as $environment) {
            self::assertSame(['true', 'http://collector.baander.app:4318'], [$environment['OTEL_ENABLED'], $environment['OTEL_EXPORTER_OTLP_ENDPOINT']]);
        }
    }

    public function testTheLogLevelReachesWebAndWorkersOnlyWhenTheOperatorSetsIt(): void
    {
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        $data = self::configuration();
        $levels = function () use (&$data, $layout): array {
            $configuration = Configuration::fromArray($data);
            $web = Renderer::render($configuration, $this->images(), $layout, $this->profile(), 'max_connections = 21', 'owner')['services']['web']['environment'];

            return [$web['BAANDER_LOG_LEVEL'] ?? null, Renderer::workerEnvironment($configuration, $this->profile())['BAANDER_LOG_LEVEL'] ?? null];
        };

        self::assertSame([null, null], $levels(), 'The application defaults to error.');
        $data['environment']['BAANDER_LOG_LEVEL'] = 'warning';
        self::assertSame(['warning', 'warning'], $levels());
    }

    public function testTheTokenSigningModeAndItsKeyReachWebAndNoWorker(): void
    {
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        $data = self::configuration();
        $data['environment']['OAUTH_ACCESS_TOKEN_SIGNING'] = 'rsa';
        $configuration = Configuration::fromArray($data);
        $web = Renderer::render($configuration, $this->images(), $layout, $this->profile(), 'max_connections = 21', 'owner')['services']['web'];
        self::assertSame('rsa', $web['environment']['OAUTH_ACCESS_TOKEN_SIGNING']);
        self::assertContains(['type' => 'volume', 'source' => 'secrets', 'target' => '/srv/baander/config/secrets', 'read_only' => true], $web['volumes']);
        $workerVariables = array_keys(Renderer::workerEnvironment($configuration, $this->profile()));
        self::assertSame([], array_filter($workerVariables, static fn(string $name): bool => str_starts_with($name, 'OAUTH_')));
        $workerMounts = Renderer::mediaMounts($configuration, $layout);
        self::assertNotContains($configuration->volumes['secrets'], array_column($workerMounts, 'volume'));
        $workerTargets = array_column($workerMounts, 'target');
        self::assertSame([], array_filter($workerTargets, static fn(string $target): bool => str_starts_with($target, '/srv/baander/config')));
    }

    public function testWorkerEnvironmentIsAdmittedByTheWorkerRuntime(): void
    {
        $data = self::configuration();
        $data['environment'] += ['OTEL_ENABLED' => 'true', 'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector.baander.app:4318'];
        foreach ([self::configuration(), $data] as $configuration) {
            $worker = Renderer::workerEnvironment(Configuration::fromArray($configuration), $this->profile());
            ksort($worker);
            self::assertSame($worker, new DeploymentRuntimeEnvironment($worker)->variables);
        }
    }

    public function testWorkerEnvironmentCarriesTheVideoEncoderButNotTheSenderName(): void
    {
        $data = self::transcodeConfiguration();
        $data['environment'] += ['VIDEO_ENCODER' => 'h264_vaapi', 'MAIL_FROM_NAME' => 'Bånder'];
        $worker = Renderer::workerEnvironment(Configuration::fromArray($data), $this->profile('transcode'));
        self::assertSame('h264_vaapi', $worker['VIDEO_ENCODER']);
        self::assertArrayNotHasKey('MAIL_FROM_NAME', $worker);
        ksort($worker);
        self::assertSame($worker, new DeploymentRuntimeEnvironment($worker)->variables);
    }

    public function testWorkerEnvironmentCarriesTheConfiguredMovieMetadataToken(): void
    {
        $data = self::configuration();
        $data['environment']['TMDB_BEARER_TOKEN'] = 'fixture-tmdb-token';

        $worker = Renderer::workerEnvironment(Configuration::fromArray($data), $this->profile());

        self::assertSame('fixture-tmdb-token', $worker['TMDB_BEARER_TOKEN'] ?? null);
        ksort($worker);
        self::assertSame($worker, new DeploymentRuntimeEnvironment($worker)->variables);
    }

    public function testWorkerEnvironmentCarriesTheConfiguredTvdbKey(): void
    {
        $data = self::configuration();
        $data['environment']['TVDB_API_KEY'] = 'fixture-tvdb-key';
        $data['environment']['WEBHOOK_LAN_ALLOWLIST'] = '192.168.1.0/24';

        $worker = Renderer::workerEnvironment(Configuration::fromArray($data), $this->profile());

        self::assertSame('fixture-tvdb-key', $worker['TVDB_API_KEY'] ?? null);
        self::assertSame('192.168.1.0/24', $worker['WEBHOOK_LAN_ALLOWLIST'] ?? null);
        ksort($worker);
        self::assertSame($worker, new DeploymentRuntimeEnvironment($worker)->variables);
    }

    /** @return iterable<string, array{?string, string, string}> */
    public static function drainDeadlines(): iterable
    {
        yield 'default deadline' => [null, '35s', '40'];
        yield 'long deadline' => ['60', '65s', '70'];
        yield 'shortest deadline' => ['8', '13s', '40'];
        yield 'deadline beyond the time a Compose step has' => ['600', '605s', '610'];
    }

    #[DataProvider('drainDeadlines')]
    public function testTheWebServicesStopTimesFollowItsDrainDeadline(?string $deadline, string $grace, string $downTimeout): void
    {
        $data = self::configuration();
        if ($deadline !== null) {
            $data['environment']['WEB_DRAIN_SECONDS'] = $deadline;
        }
        $web = $this->compose($data)['services']['web'];
        self::assertSame($grace, $web['stop_grace_period']);
        self::assertSame($deadline ?? '30', $web['environment']['WEB_DRAIN_SECONDS'], 'The server drains to the deadline the stop times derive from.');

        $up = $this->startEdgeServices($data);
        self::assertGreaterThan((int) $grace, $up->timeout, 'Compose may recreate web, which waits for its stop grace.');
        $this->withSavedDeployment(static function (Preset $deployment, StateStore $store, array &$commands, array &$timeouts) use ($downTimeout): void {
            $deployment->stop();
            $down = array_filter($commands, static fn(array $arguments): bool => in_array('down', $arguments, true));
            self::assertCount(1, $down);
            $command = array_key_last($down);
            self::assertSame(['down', '--timeout', $downTimeout], array_slice($down[$command], -3));
            self::assertGreaterThan((int) $downTimeout, $timeouts[$command]);
        }, configuration: $data);
    }

    public function testProcessSizeBoundsMatchTheApplicationProfile(): void
    {
        self::assertSame([
            'webWorkers' => [1, DeploymentProfile::MAXIMUM_WEB_WORKERS],
            'databaseSlots' => [1, DeploymentProfile::MAXIMUM_DOCTRINE_POOL_SLOTS],
            'ordinaryConsumers' => [1, DeploymentProfile::MAXIMUM_ORDINARY_CONSUMERS],
            'copySlots' => [1, DeploymentProfile::MAXIMUM_COPY_SLOTS],
        ], Configuration::PROCESS_BOUNDS);
        foreach (['webWorkers' => 17, 'databaseSlots' => 0, 'ordinaryConsumers' => 5, 'copySlots' => 9] as $key => $value) {
            $data = self::configuration();
            $data['size'][$key] = $value;
            try {
                Configuration::fromArray($data);
                self::fail('Accepted ' . $key . ' ' . $value . '.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString($key, $error->getMessage());
            }
        }
    }

    public function testOriginRejectsUserInfoAndControlCharacters(): void
    {
        foreach (['https://operator@baander.app', "https://baander.app\n.invalid", 'https://baander.app/other'] as $origin) {
            try {
                Configuration::fromArray(array_replace(self::configuration(), ['origin' => $origin]));
                self::fail('Accepted an invalid origin.');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    /** A start creates its volumes before PostgreSQL would refuse one of these names. */
    #[TestWith(['DB_USERNAME', 'postgres'])]
    #[TestWith(['DB_USERNAME', 'pg_baander'])]
    #[TestWith(['DB_USERNAME', 'public'])]
    #[TestWith(['DB_USERNAME', 'none'])]
    #[TestWith(['DB_USERNAME', 'baander-app'])]
    #[TestWith(['DB_DATABASE', '1baander'])]
    #[TestWith(['DB_DATABASE', 'a_name_of_56_characters_leaves_no_room_for_the_suffix__x'])]
    public function testADatabaseNameTheServerOrThePoolerRefusesIsRefusedInTheConfiguration(string $variable, string $name): void
    {
        $data = self::configuration();
        $data['environment'][$variable] = $name;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($variable . ' must ');
        Configuration::fromArray($data);
    }

    public function testTheConfigurationTakesTheDatabaseNamesThePoolersScriptsTake(): void
    {
        $scripts = dirname(__DIR__, 3) . '/docker/postgres/pooler/';
        foreach (['baander-pooler', 'baander-pooler-credentials'] as $script) {
            self::assertStringContainsString("'[A-Za-z_][A-Za-z0-9_]{0,54}'", (string) file_get_contents($scripts . $script));
        }
        foreach (['baander', '_Media_2', str_repeat('a', 55)] as $name) {
            $data = self::configuration();
            $data['environment'] = ['DB_USERNAME' => $name, 'DB_DATABASE' => $name] + $data['environment'];

            self::assertSame($name, Configuration::fromArray($data)->environment['DB_USERNAME']);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function announcedOrigins(): iterable
    {
        yield 'HTTPS name' => ['https://music.baander.app', true];
        yield 'HTTPS public address' => ['https://203.0.113.7:8443', true];
        yield 'HTTP private address' => ['http://192.168.1.10:8080', true];
        yield 'HTTP unique local address' => ['http://[fd12:3456::10]:8080', true];
        yield 'HTTP mDNS name' => ['http://media.local:8080', true];
        yield 'HTTP public name' => ['http://baander.app:8080', false];
        yield 'HTTP public address' => ['http://203.0.113.7:8080', false];
        yield 'localhost' => ['http://localhost:8080', false];
        yield 'HTTPS localhost' => ['https://localhost', false];
        yield 'loopback address' => ['http://127.0.0.1:8080', false];
        yield 'IPv6 loopback' => ['http://[::1]:8080', false];
        yield 'longer than clients read' => ['https://' . str_repeat('a.', 120) . 'baander.app', false];
    }

    #[DataProvider('announcedOrigins')]
    public function testOnlyAnOriginThatClientsListAndOtherDevicesReachIsAnnounced(string $origin, bool $accepted): void
    {
        $data = array_replace(self::configuration(), ['origin' => $origin]);
        self::assertNull(Configuration::fromArray($data)->announceAs);
        $data['listen']['announceAs'] = 'Stue – Bånder';
        if (!$accepted) {
            $this->expectExceptionMessage('listen.announceAs needs an origin other devices can use');
        }

        $configuration = Configuration::fromArray($data);

        self::assertSame('Stue – Bånder', $configuration->announceAs);
        self::assertSame('Stue – Bånder', Configuration::fromArray($configuration->toArray())->announceAs);
    }

    public function testTheAnnouncedNameIsBounded(): void
    {
        $data = array_replace(self::configuration(), ['origin' => 'https://baander.app']);
        foreach (['', ' ', "two\nlines", str_repeat('å', 65), "\xff", 7] as $name) {
            $data['listen']['announceAs'] = $name;
            try {
                Configuration::fromArray($data);
                self::fail('Accepted the announced name ' . json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE));
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('announceAs', $error->getMessage());
            }
        }
        $data['listen']['announceAs'] = str_repeat('å', 64);
        self::assertSame($data['listen']['announceAs'], Configuration::fromArray($data)->announceAs);
    }

    public function testTheSearchResponderHasTheHostsNetworkAndNothingElse(): void
    {
        $data = array_replace(self::configuration(), ['origin' => 'https://baander.app']);
        $data['listen']['announceAs'] = 'Cost $5';
        $target = new Target('/usr/bin/docker', 'unix:///run/owner/docker.sock', 'captured-daemon', null, null);
        $compose = Renderer::render(Configuration::fromArray($data), $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $this->profile(), 'max_connections = 21', 'owner', [
            'target' => $target->toArray(), 'credentials' => '/private/log-credentials', 'boot' => 'fresh-web-boot',
        ]);
        $responder = $compose['services'][Renderer::LAN_DISCOVERY];

        self::assertSame(['host', true, ['ALL'], ['no-new-privileges:true']], [$responder['network_mode'], $responder['read_only'], $responder['cap_drop'], $responder['security_opt']]);
        foreach (['networks', 'ports', 'volumes', 'environment', 'cap_add'] as $key) {
            self::assertArrayNotHasKey($key, $responder);
        }
        self::assertSame($this->images()['application']['id'], $responder['image']);
        self::assertSame(['/srv/baander/bin/lan-discovery.php', 'Cost $$5', 'https://baander.app'], array_slice($responder['command'], -3));
        self::assertSame('owner', $responder['labels']['org.baander.preset.owner']);
        self::assertSame(['log-agent' => ['condition' => 'service_started']], $responder['depends_on']);
        $onTheHostsNetwork = array_filter($compose['services'], static fn(array $service): bool => ($service['network_mode'] ?? null) === 'host');
        self::assertSame([Renderer::LAN_DISCOVERY], array_keys($onTheHostsNetwork));
    }

    public function testRendererPinsImagesRetainsDataAndEscapesComposeInterpolation(): void
    {
        $data = self::configuration();
        $data['environment']['DB_PASSWORD'] = 'secret$literal';
        $configuration = Configuration::fromArray($data);
        $profile = $this->profile();
        $workerEnvironment = Renderer::workerEnvironment($configuration, $profile);
        self::assertSame($profile->deployment, json_decode($workerEnvironment['BAANDER_DEPLOYMENT_PROFILE'], true, flags: JSON_THROW_ON_ERROR));
        $images = $this->images();
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        $compose = Renderer::render($configuration, $images, $layout, $profile, 'max_connections = 36', 'owner');
        self::assertSame(['postgres', '-c', 'config_file=/etc/baander/postgresql.conf'], $compose['services']['postgres']['command']);
        self::assertSame('secret$$literal', $compose['services']['web']['environment']['DB_PASSWORD']);
        $gateway = Renderer::configurationFiles($configuration, 'max_connections = 36')['gateway_configuration']['content'];
        self::assertStringContainsString('$http_upgrade', $gateway);
        self::assertStringContainsString("location ~ ^/(?:api/ws$|rest/) {\n        error_log /dev/null;", $gateway);
        self::assertSame(2, substr_count($gateway, 'proxy_request_buffering off;'), 'A spooled request body would leave sign-ins on the disk.');
        self::assertContains('noeviction', $compose['services']['redis']['command']);
        self::assertSame('memory_limit=256M', $compose['services']['web']['command'][1]);
        self::assertSame($profile->fingerprint(), $compose['services']['web']['labels']['org.baander.deployment.fingerprint']);
        $roles = ['web' => 'application', 'postgres' => 'postgres', 'pooler' => 'postgres', 'redis' => 'redis', 'gateway' => 'gateway'];
        foreach ($compose['services'] as $name => $service) {
            self::assertSame($images[$roles[$name]]['id'], $service['image']);
            self::assertArrayNotHasKey('privileged', $service);
            foreach ($service['volumes'] ?? [] as $mount) {
                self::assertSame('volume', $mount['type']);
                self::assertNotSame('/var/run/docker.sock', $mount['target']);
                self::assertNotSame('/srv/baander/var', $mount['target']);
            }
        }
        foreach ($compose['volumes'] as $volume) {
            self::assertTrue($volume['external']);
        }
        self::assertTrue($compose['services']['web']['volumes'][0]['read_only']);
        self::assertContains(['type' => 'volume', 'source' => 'secrets', 'target' => '/srv/baander/config/secrets', 'read_only' => true], $compose['services']['web']['volumes']);
        self::assertNotContains($configuration->volumes['secrets'], array_column(Renderer::mediaMounts($configuration, $layout), 'volume'));
        self::assertArrayNotHasKey('DB_PASSWORD', $workerEnvironment);
        self::assertArrayNotHasKey('APP_DOMAIN', $workerEnvironment);
        $profileJson = str_replace('$$', '$', $compose['services']['web']['environment']['BAANDER_DEPLOYMENT_PROFILE']);
        self::assertSame($profile->deployment, json_decode($profileJson, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testWebTrustsExactlyTheGatewaysPinnedEdgeAddressInEachFamily(): void
    {
        $default = $this->compose(self::configuration());
        self::assertSame(['edge' => ['ipv4_address' => '10.231.0.2', 'ipv6_address' => 'fd00:baa:231::2']], $default['services']['gateway']['networks']);
        self::assertSame('10.231.0.2,fd00:baa:231::2', $default['services']['web']['environment']['TRUSTED_PROXIES']);
        self::assertTrue($default['networks']['edge']['enable_ipv6']);
        // Docker assigns dynamic addresses from each subnet's upper half only, so no container can take the gateway's.
        self::assertSame(
            [
                ['subnet' => '10.231.0.0/28', 'gateway' => '10.231.0.1', 'ip_range' => '10.231.0.8/29'],
                ['subnet' => 'fd00:baa:231::/64', 'gateway' => 'fd00:baa:231::1', 'ip_range' => 'fd00:baa:231:0:8000::/65'],
            ],
            $default['networks']['edge']['ipam']['config'],
        );

        $network = ['subnet' => '192.168.240.0/24', 'subnet6' => 'fd12:3456:789a:1::/112'];
        $configured = $this->compose(self::configuration() + ['network' => $network]);
        self::assertSame(['edge' => ['ipv4_address' => '192.168.240.2', 'ipv6_address' => 'fd12:3456:789a:1::2']], $configured['services']['gateway']['networks']);
        self::assertSame('192.168.240.2,fd12:3456:789a:1::2', $configured['services']['web']['environment']['TRUSTED_PROXIES']);
        self::assertSame(
            [
                ['subnet' => '192.168.240.0/24', 'gateway' => '192.168.240.1', 'ip_range' => '192.168.240.128/25'],
                ['subnet' => 'fd12:3456:789a:1::/112', 'gateway' => 'fd12:3456:789a:1::1', 'ip_range' => 'fd12:3456:789a:1::8000/113'],
            ],
            $configured['networks']['edge']['ipam']['config'],
        );
        self::assertSame(
            ['subnet' => '192.168.240.0/24', 'ipv6' => true, 'subnet6' => 'fd12:3456:789a:1::/112'],
            Configuration::fromArray(self::configuration() + ['network' => $network])->toArray()['network'],
        );

        // Either subnet may be set alone; the other keeps its default.
        $ipv4Only = $this->compose(self::configuration() + ['network' => ['subnet' => '192.168.240.0/24']]);
        self::assertSame('192.168.240.2,fd00:baa:231::2', $ipv4Only['services']['web']['environment']['TRUSTED_PROXIES']);
        $ipv6Only = $this->compose(self::configuration() + ['network' => ['subnet6' => 'fd12:3456:789a:1::/112']]);
        self::assertSame('10.231.0.2,fd12:3456:789a:1::2', $ipv6Only['services']['web']['environment']['TRUSTED_PROXIES']);
    }

    public function testOnlyTheGatewayAndWebJoinTheEdgeNetwork(): void
    {
        $target = new Target('/usr/bin/docker', 'unix:///run/owner/docker.sock', 'captured-daemon', null, null);
        $compose = Renderer::render(
            Configuration::fromArray(self::configuration()),
            $this->images(),
            ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']),
            $this->profile(),
            'max_connections = 21',
            'owner',
            ['target' => $target->toArray(), 'credentials' => '/private/log-credentials', 'boot' => 'fresh-web-boot'],
        );
        $networks = array_map(
            static fn(array $service): array => array_is_list($service['networks'] ?? []) ? $service['networks'] ?? [] : array_keys($service['networks']),
            $compose['services'],
        );

        self::assertSame(
            ['web' => ['private', 'edge'], 'postgres' => ['private'], 'pooler' => ['private'], 'redis' => ['private'], 'gateway' => ['edge'], 'log-agent' => ['private'], 'docker-proxy' => []],
            $networks,
        );
        self::assertSame('none', $compose['services']['docker-proxy']['network_mode']);
        self::assertSame('baander-preset-edge', $compose['networks']['edge']['name']);
        self::assertSame('owner', $compose['networks']['edge']['labels']['org.baander.preset.owner']);
        self::assertSame('baander-preset-private', $compose['networks']['private']['name']);
    }

    public function testStartRefusesAnEdgeSubnetThatOverlapsAnotherDockerNetwork(): void
    {
        $networks = [
            ['Name' => 'bridge', 'IPAM' => ['Config' => [['Subnet' => '172.17.0.0/16'], ['Subnet' => 'fd00:baa::/64']]]],
            ['Name' => 'host', 'IPAM' => ['Config' => []]],
            // The deployment's own edge network, left by an interrupted start.
            ['Name' => 'baander-preset-edge', 'IPAM' => ['Config' => [['Subnet' => '10.231.0.0/28'], ['Subnet' => 'fd00:baa:231::/64']]]],
        ];
        $this->assertEdgeSubnetFree(self::configuration(), $networks);

        foreach ([
            '10.0.0.0/8' => ['10.231.0.0/28', 'network.subnet'],
            '10.231.0.8/29' => ['10.231.0.0/28', 'network.subnet'],
            '10.231.0.0/24' => ['10.231.0.0/28', 'network.subnet'],
            'fd00::/8' => ['fd00:baa:231::/64', 'network.subnet6'],
            'fd00:baa:231:0:8000::/65' => ['fd00:baa:231::/64', 'network.subnet6'],
            'fd00:baa:231::/48' => ['fd00:baa:231::/64', 'network.subnet6'],
        ] as $subnet => [$edge, $setting]) {
            try {
                $this->assertEdgeSubnetFree(self::configuration(), [...$networks, ['Name' => 'baander-other', 'IPAM' => ['Config' => [['Subnet' => $subnet]]]]]);
                self::fail('Accepted an edge subnet that overlaps ' . $subnet . '.');
            } catch (\RuntimeException $error) {
                self::assertSame(
                    'Docker network baander-other uses ' . $subnet . ', which overlaps the edge subnet ' . $edge . '; set ' . $setting . ' to a free range.',
                    $error->getMessage(),
                );
            }
        }
    }

    public function testGatewaySetsEveryForwardingHeaderItself(): void
    {
        $data = self::configuration();
        $data['listen'] = ['address' => '192.0.2.40', 'port' => 8080];
        $gateway = $this->gatewayConfiguration($data);

        // Both locations, the WebSocket upgrade and everything else, replace what a client sent.
        foreach ([
            'proxy_set_header Host $http_host;',
            'proxy_set_header X-Forwarded-For $remote_addr;',
            'proxy_set_header X-Forwarded-Host $http_host;',
            'proxy_set_header X-Forwarded-Proto $forwarded_proto;',
            'proxy_set_header X-Forwarded-Port "";',
        ] as $header) {
            self::assertSame(2, substr_count($gateway, $header), $header);
        }
        self::assertStringNotContainsString('$proxy_add_x_forwarded_for', $gateway);
        // A listener on a LAN address with no declared front proxy takes no peer's word for the client.
        self::assertStringNotContainsString('set_real_ip_from', $gateway);
        self::assertMatchesRegularExpression('/geo \$realip_remote_addr \$from_front_proxy \{\s*default 0;\s*\}/', $gateway);
        self::assertMatchesRegularExpression('/map "\$from_front_proxy:\$http_x_forwarded_proto" \$forwarded_proto \{\s*default \$scheme;/', $gateway);
    }

    public function testGatewayAcceptsClientsAndReachesWebInBothFamilies(): void
    {
        $gateway = $this->gatewayConfiguration(self::configuration());

        self::assertMatchesRegularExpression('/server \{\s*listen 80;\s*listen \[::\]:80;/', $gateway);
        // Docker's DNS answers web's edge address in each family; a short validity follows a replaced web container.
        self::assertMatchesRegularExpression(
            '/upstream web \{\s*zone web \d+k;\s*resolver 127\.0\.0\.11 valid=\d+s;\s*server web:9501 resolve max_fails=0;\s*\}/',
            $gateway,
        );
        self::assertStringNotContainsString('ipv6=off', $gateway);
        self::assertSame(2, substr_count($gateway, 'proxy_pass http://web;'));
        self::assertStringNotContainsString('proxy_pass http://web:', $gateway);
        // Web listens on ::, whose IPv6 socket also takes the gateway's IPv4 connections.
        self::assertSame(
            ['-d', 'memory_limit=256M', '/srv/baander/bin/console', 'app:serve', '--host', '::', '--no-interaction'],
            $this->compose(self::configuration())['services']['web']['command'],
        );
    }

    /** Web's two addresses are one server: nginx neither sends a request again to the other nor leaves one out. */
    public function testAFailedRequestConcernsNoOtherRequestAndNoOtherAddress(): void
    {
        foreach ([self::configuration(), self::configuration() + ['network' => ['ipv6' => false]]] as $data) {
            $gateway = $this->gatewayConfiguration($data);

            self::assertSame(1, preg_match_all('/^\s*server web:9501 .*;$/m', $gateway, $servers));
            self::assertStringContainsString(' max_fails=0;', $servers[0][0]);
            // Set for the whole server, and no location sets one of its own.
            self::assertSame(1, substr_count($gateway, 'proxy_next_upstream'));
            self::assertMatchesRegularExpression('/^    proxy_next_upstream off;$/m', $gateway);
        }
    }

    public function testGatewayAnswersMetricsItselfInsteadOfForwardingIt(): void
    {
        foreach ([self::configuration(), self::configuration() + ['network' => ['ipv6' => false]]] as $data) {
            $gateway = $this->gatewayConfiguration($data);

            // Prometheus scrapes web directly; the public listener never forwards /metrics.
            self::assertMatchesRegularExpression('/\n    location = \/metrics \{\s*return 404;\s*\}\n/', $gateway);
            self::assertSame(2, substr_count($gateway, 'proxy_pass http://web;'));
        }
    }

    public function testAnIpv4OnlyEdgeNetworkCarriesNoIpv6Address(): void
    {
        $data = self::configuration() + ['network' => ['ipv6' => false]];
        $compose = $this->compose($data);
        $gateway = $this->gatewayConfiguration($data);

        self::assertArrayNotHasKey('enable_ipv6', $compose['networks']['edge']);
        self::assertSame([['subnet' => '10.231.0.0/28', 'gateway' => '10.231.0.1', 'ip_range' => '10.231.0.8/29']], $compose['networks']['edge']['ipam']['config']);
        self::assertSame(['edge' => ['ipv4_address' => '10.231.0.2']], $compose['services']['gateway']['networks']);
        self::assertSame('10.231.0.2', $compose['services']['web']['environment']['TRUSTED_PROXIES']);
        // Web keeps the configured 0.0.0.0 listener.
        self::assertSame(['-d', 'memory_limit=256M', '/srv/baander/bin/console', 'app:serve', '--no-interaction'], $compose['services']['web']['command']);
        self::assertMatchesRegularExpression('/server \{\s*listen 80;\s*server_name _;/', $gateway);
        self::assertStringNotContainsString('[::]', $gateway);
        // Host-local clients of the loopback listener arrive from the IPv4 bridge alone.
        self::assertStringContainsString("set_real_ip_from 10.231.0.1;\nreal_ip_header X-Forwarded-For;\n", $gateway);
        self::assertMatchesRegularExpression('/geo \$realip_remote_addr \$from_front_proxy \{\s*default 0;\s*10\.231\.0\.1 1;\s*\}/', $gateway);
        self::assertSame(['subnet' => '10.231.0.0/28', 'ipv6' => false], Configuration::fromArray($data)->toArray()['network']);

        $configured = self::configuration() + ['network' => ['subnet' => '192.168.240.0/24', 'ipv6' => false]];
        self::assertSame('192.168.240.2', $this->compose($configured)['services']['web']['environment']['TRUSTED_PROXIES']);
        self::assertSame($configured['network'], Configuration::fromArray($configured)->toArray()['network']);
    }

    public function testStartNamesTheIpv4OnlySettingWhenDockerCannotCreateTheDualStackEdgeNetwork(): void
    {
        $failure = "failed to create network baander-preset-edge: Error response from daemon: unable to enable IPv6 addresses on bridge\n";
        $error = $this->startEdgeServicesFailing(self::configuration(), $failure);
        self::assertStringContainsString('Docker could not create the dual-stack edge network baander-preset-edge;', $error->getMessage());
        self::assertStringContainsString('set network.ipv6 to false', $error->getMessage());
        // Docker's own reason stays in the message.
        self::assertStringContainsString('unable to enable IPv6 addresses on bridge', $error->getMessage());

        // Another failure, or one of an IPv4-only edge network, is reported as Docker reported it.
        foreach ([[self::configuration(), "container baander-preset-web-1 is unhealthy\n"], [self::configuration() + ['network' => ['ipv6' => false]], $failure]] as [$data, $stderr]) {
            self::assertStringNotContainsString('network.ipv6', $this->startEdgeServicesFailing($data, $stderr)->getMessage());
        }
    }

    public function testDeclaredFrontProxiesAloneReportTheClientAndItsProtocol(): void
    {
        $data = self::configuration();
        $proxies = ['192.0.2.10', '198.51.100.0/24', '2001:db8:2::10', '2001:db8:1::/64'];
        $data['listen'] = ['address' => '192.0.2.40', 'port' => 8080, 'frontProxies' => $proxies];
        $configuration = Configuration::fromArray($data);
        $gateway = $this->gatewayConfiguration($data);

        self::assertSame($proxies, $configuration->toArray()['listen']['frontProxies']);
        self::assertStringContainsString(
            "set_real_ip_from 192.0.2.10;\nset_real_ip_from 198.51.100.0/24;\nset_real_ip_from 2001:db8:2::10;\nset_real_ip_from 2001:db8:1::/64;\n"
            . "real_ip_header X-Forwarded-For;\nreal_ip_recursive on;\n",
            $gateway,
        );
        // The protocol gate lists every front proxy of either family.
        self::assertMatchesRegularExpression(
            '/geo \$realip_remote_addr \$from_front_proxy \{\s*default 0;\s*192\.0\.2\.10 1;\s*198\.51\.100\.0\/24 1;\s*2001:db8:2::10 1;\s*2001:db8:1::\/64 1;\s*\}/',
            $gateway,
        );
        // A declared front proxy's HTTP or HTTPS is passed on; any other peer's header falls back to the gateway's scheme.
        self::assertMatchesRegularExpression(
            '/map "\$from_front_proxy:\$http_x_forwarded_proto" \$forwarded_proto \{\s*default \$scheme;\s*"~\^1:\(https\?\)\$" \$1;\s*\}/',
            $gateway,
        );
        // An IPv6 front proxy connects to the gateway over IPv6.
        self::assertStringContainsString('listen [::]:80;', $gateway);
        self::assertArrayNotHasKey('TRUSTED_PROXIES', $configuration->environment);
        self::assertSame('10.231.0.2,fd00:baa:231::2', $this->compose($data)['services']['web']['environment']['TRUSTED_PROXIES']);
    }

    public function testALoopbackListenerTrustsHostClientsArrivingFromEitherEdgeBridge(): void
    {
        // Host-local clients reach an IPv4 loopback port from the IPv4 bridge and an IPv6 loopback port from the IPv6 bridge.
        foreach (['127.0.0.1', '127.0.1.1', '::1', '0:0:0:0:0:0:0:1'] as $address) {
            $data = self::configuration();
            $data['listen'] = ['address' => $address, 'port' => 8080];
            $gateway = $this->gatewayConfiguration($data);
            self::assertStringContainsString("set_real_ip_from 10.231.0.1;\nset_real_ip_from fd00:baa:231::1;\nreal_ip_header X-Forwarded-For;\n", $gateway, $address);
            self::assertMatchesRegularExpression('/geo \$realip_remote_addr \$from_front_proxy \{\s*default 0;\s*10\.231\.0\.1 1;\s*fd00:baa:231::1 1;\s*\}/', $gateway, $address);
            self::assertSame(
                [['target' => 80, 'published' => '8080', 'host_ip' => $address, 'protocol' => 'tcp']],
                $this->compose($data)['services']['gateway']['ports'],
                $address,
            );
        }
        $data = self::configuration() + ['network' => ['subnet' => '192.168.240.0/24', 'subnet6' => 'fd12:3456:789a:1::/112']];
        $data['listen']['frontProxies'] = ['192.0.2.10'];
        self::assertStringContainsString(
            "set_real_ip_from 192.0.2.10;\nset_real_ip_from 192.168.240.1;\nset_real_ip_from fd12:3456:789a:1::1;\n",
            $this->gatewayConfiguration($data),
        );

        // An IPv6 listener on another address publishes there and trusts neither bridge.
        $data = self::configuration();
        $data['listen'] = ['address' => '2001:db8::40', 'port' => 8443];
        self::assertStringNotContainsString('set_real_ip_from', $this->gatewayConfiguration($data));
        self::assertSame(
            [['target' => 80, 'published' => '8443', 'host_ip' => '2001:db8::40', 'protocol' => 'tcp']],
            $this->compose($data)['services']['gateway']['ports'],
        );
    }

    public function testRendererRoutesClientsThroughAPoolerThatAloneMountsItsCredentials(): void
    {
        $configuration = Configuration::fromArray(self::configuration());
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        $compose = Renderer::render($configuration, $this->images(), $layout, $this->profile(), 'max_connections = 20', 'owner');
        $pooler = $compose['services']['pooler'];
        self::assertSame($this->images()['postgres']['id'], $pooler['image']);
        self::assertSame(['baander-pooler'], $pooler['entrypoint']);
        self::assertSame('postgres', $pooler['user']);
        self::assertSame(['postgres' => ['condition' => 'service_healthy']], $pooler['depends_on']);
        self::assertSame('service_healthy', $compose['services']['web']['depends_on']['pooler']['condition']);
        self::assertArrayNotHasKey('postgres', $compose['services']['web']['depends_on']);
        self::assertSame(['BAANDER_POOLER_USER' => 'baander', 'BAANDER_POOLER_DATABASE' => 'baander', 'BAANDER_POOLER_SERVER_HOST' => 'postgres',
            'BAANDER_POOLER_APPLICATION_POOL_SIZE' => '8', 'BAANDER_POOLER_WORKER_POOL_SIZE' => '3', 'BAANDER_POOLER_CONTROL_POOL_SIZE' => '4'], $pooler['environment']);
        self::assertSame([['type' => 'volume', 'source' => 'pooler_credentials', 'target' => '/etc/baander-pooler/credentials', 'read_only' => true]], $pooler['volumes']);
        self::assertSame(['name' => 'baander-preset-pooler-credentials', 'external' => true], $compose['volumes']['pooler_credentials']);
        self::assertArrayNotHasKey('pooler_credentials', Renderer::configurationFiles($configuration, 'max_connections = 20'));
        foreach ($compose['services'] as $name => $service) {
            $sources = array_column($service['volumes'] ?? [], 'source');
            self::assertSame($name === 'pooler', in_array('pooler_credentials', $sources, true), $name);
        }
        self::assertArrayNotHasKey('DB_PASSWORD', $pooler['environment']);
        $web = $compose['services']['web']['environment'];
        self::assertSame('postgresql://baander:private-database-secret-of-the-preset-tests@pooler:6432/baander?serverVersion=18&charset=utf8', $web['DATABASE_URL']);
        self::assertSame('postgresql://baander_control:private-database-secret-of-the-preset-tests@pooler:6432/baander_control?serverVersion=18&charset=utf8', $web['DATABASE_CONTROL_URL']);
        $workers = Renderer::workerEnvironment($configuration, $this->profile());
        self::assertSame('postgresql://baander:private-database-secret-of-the-preset-tests@pooler:6432/baander_worker?serverVersion=18&charset=utf8', $workers['DATABASE_URL']);
        self::assertSame($web['DATABASE_CONTROL_URL'], $workers['DATABASE_CONTROL_URL']);
        $transcode = Configuration::fromArray(self::transcodeConfiguration());
        $transcodePooler = Renderer::render($transcode, $this->images(), $layout, $this->profile('transcode'), 'max_connections = 35', 'owner')['services']['pooler'];
        self::assertSame(['20', '7', '8'], array_map(static fn(string $pool): string => $transcodePooler['environment']['BAANDER_POOLER_' . $pool . '_POOL_SIZE'], ['APPLICATION', 'WORKER', 'CONTROL']));
    }

    public function testPoolerCredentialsRunFromTheDatabaseImageWithTheCredentialsVolumeAndNoPasswordInArguments(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $directory . '/docker');
        chmod($directory . '/docker', 0700);
        AtomicFile::writeJson($directory . '/daemon.json', ['daemonId' => 'owned-daemon']);
        $actual = new EngineExecutor(ExecutionContext::bounded(10, getenv()));
        $executor = $this->createStub(CommandExecutor::class);
        $created = null;
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command, CompletionPolicy $policy) use ($actual, &$created): ProcessResult {
            if (in_array('create', $command->argv, true)) {
                $created = $command;
            }
            return $actual->run($command, $policy);
        });
        $target = new Target($directory . '/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $deployment = new Preset($store, new Client($executor, $target, getenv()), $executor, getenv());
        try {
            new \ReflectionMethod(Preset::class, 'poolerCredentials')->invoke(
                $deployment,
                Configuration::fromArray(self::configuration()),
                ['owner' => 'fixture-owner', 'images' => ['postgres' => ['id' => 'sha256:' . str_repeat('d', 64)]]],
            );
            self::assertInstanceOf(ProcessSpec::class, $created);
            $arguments = implode(' ', $created->argv);
            // The superuser is reachable only over PostgreSQL's local socket, which the helper
            // reaches through the socket volume, joining no network.
            self::assertStringContainsString('--network none', $arguments);
            self::assertStringContainsString('type=volume,src=baander-preset-postgres-socket,dst=/var/run/postgresql', $arguments);
            self::assertStringContainsString('type=volume,src=baander-preset-pooler-credentials,dst=/credentials', $arguments);
            self::assertStringContainsString('--entrypoint baander-pooler-credentials', $arguments);
            self::assertStringEndsWith('sha256:' . str_repeat('d', 64) . ' /credentials', $arguments);
            self::assertStringNotContainsString('private-database-secret-of-the-preset-tests', $arguments);
            self::assertSame('private-database-secret-of-the-preset-tests', $created->environment['PGPASSWORD']);
            self::assertSame(['baander', 'baander', '/var/run/postgresql', 'postgres'], [$created->environment['BAANDER_POOLER_USER'], $created->environment['BAANDER_POOLER_DATABASE'], $created->environment['BAANDER_POOLER_SERVER_HOST'], $created->environment['BAANDER_POOLER_SUPERUSER']]);
            self::assertStringNotContainsString('secrets', $arguments);
        } finally {
            $actual->close();
            Collector::remove($directory);
        }
    }

    public function testRedisRunsAsANamedUnprivilegedIdentityWithNoPasswordInItsService(): void
    {
        $data = self::configuration();
        $data['environment']['REDIS_PASSWORD'] = 'private@redis%password';
        $configuration = Configuration::fromArray($data);
        $compose = Renderer::render($configuration, $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $this->profile(), 'max_connections = 20', 'owner');
        $redis = $compose['services']['redis'];

        self::assertSame('redis', $redis['user']);
        self::assertSame(['ALL'], $redis['cap_drop']);
        self::assertSame(['redis-server', '--dir', '/data', '--appendonly', 'yes', '--maxmemory', '192mb', '--maxmemory-policy', 'noeviction', '--aclfile', '/etc/baander-redis/users.acl'], $redis['command']);
        self::assertArrayNotHasKey('environment', $redis);
        self::assertStringNotContainsString('private@redis', json_encode($redis, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertContains(['type' => 'volume', 'source' => 'redis_credentials', 'target' => '/etc/baander-redis', 'read_only' => true], $redis['volumes']);
        self::assertSame(['name' => 'baander-preset-redis-credentials', 'external' => true], $compose['volumes']['redis_credentials']);
        foreach ($compose['services'] as $name => $service) {
            $volumeSources = array_column($service['volumes'] ?? [], 'source');
            self::assertSame($name === 'redis', in_array('redis_credentials', $volumeSources, true), $name);
        }
        $url = 'redis://baander:private%40redis%25password@redis:6379';
        $web = $compose['services']['web']['environment'];
        self::assertSame([$url, $url . '/messages'], [$web['REDIS_URL'], $web['MESSENGER_TRANSPORT_DSN']]);
        self::assertSame($url, Renderer::workerEnvironment($configuration, $this->profile())['REDIS_URL']);
    }

    public function testRedisAclTurnsTheDefaultUserOffAndAdmitsTheApplicationCommandsOnly(): void
    {
        $acl = RedisCredentials::aclFile(hash('sha256', 'private-redis-secret-of-the-preset-tests'));

        $expectedUsers = [
            'user default reset',
            'user baander on #' . hash('sha256', 'private-redis-secret-of-the-preset-tests') . ' ' . RedisCredentials::APPLICATION_RULES,
        ];
        $aclText = trim($acl);
        self::assertSame($expectedUsers, explode("\n", $aclText));
        self::assertSame('~* resetchannels -@all +@read +@write -@dangerous +eval +time +ping +select +info', RedisCredentials::APPLICATION_RULES);
        // The functional suite's Redis grants the application user the same commands.
        self::assertStringContainsString('--user baander on >', (string) file_get_contents(dirname(__DIR__, 3) . '/compose.test.yaml'));
        self::assertStringContainsString(' ' . RedisCredentials::APPLICATION_RULES . ' ', (string) file_get_contents(dirname(__DIR__, 3) . '/compose.test.yaml'));
    }

    public function testRedisCredentialsRunFromTheRedisImageWithTheSecretByNameOnly(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $directory . '/docker');
        chmod($directory . '/docker', 0700);
        AtomicFile::writeJson($directory . '/daemon.json', ['daemonId' => 'owned-daemon']);
        $actual = new EngineExecutor(ExecutionContext::bounded(10, getenv()));
        $executor = $this->createStub(CommandExecutor::class);
        $created = null;
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command, CompletionPolicy $policy) use ($actual, &$created): ProcessResult {
            if (in_array('create', $command->argv, true)) {
                $created = $command;
            }
            return $actual->run($command, $policy);
        });
        $target = new Target($directory . '/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $deployment = new Preset($store, new Client($executor, $target, getenv()), $executor, getenv());
        try {
            new \ReflectionMethod(Preset::class, 'redisCredentials')->invoke(
                $deployment,
                Configuration::fromArray(self::configuration()),
                ['owner' => 'fixture-owner', 'images' => ['redis' => ['id' => 'sha256:' . str_repeat('6', 64)]]],
            );
            self::assertInstanceOf(ProcessSpec::class, $created);
            $arguments = implode(' ', $created->argv);
            self::assertStringContainsString('--network none', $arguments);
            self::assertStringContainsString('type=volume,src=baander-preset-redis-credentials,dst=/credentials', $arguments);
            self::assertStringContainsString('type=volume,src=baander-preset-redis,dst=/data', $arguments);
            self::assertStringContainsString('--env REDIS_PASSWORD', $arguments);
            self::assertStringContainsString('sha256:' . str_repeat('6', 64) . ' -ec', $arguments);
            self::assertStringNotContainsString('private-redis-secret-of-the-preset-tests', $arguments);
            self::assertSame('private-redis-secret-of-the-preset-tests', $created->environment['REDIS_PASSWORD']);
        } finally {
            $actual->close();
            Collector::remove($directory);
        }
    }

    public function testWebAndWorkersHoldNoSuperuserCredential(): void
    {
        $configuration = Configuration::fromArray(self::configuration());
        $compose = Renderer::render($configuration, $this->images(), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), $this->profile(), 'max_connections = 20', 'owner');
        $postgres = $compose['services']['postgres'];

        self::assertSame('postgres', $postgres['environment']['POSTGRES_USER']);
        self::assertSame('baander', $postgres['environment']['POSTGRES_DB']);
        $bootstrap = $postgres['environment']['POSTGRES_PASSWORD'];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $bootstrap);
        foreach ($compose['services'] as $name => $service) {
            if ($name !== 'postgres') {
                self::assertStringNotContainsString($bootstrap, json_encode($service, JSON_THROW_ON_ERROR), $name);
            }
        }
        self::assertNotContains('private-database-secret-of-the-preset-tests', $postgres['environment']);
        self::assertContains(['type' => 'volume', 'source' => 'postgres_socket', 'target' => '/var/run/postgresql'], $postgres['volumes']);
        self::assertSame(['name' => 'baander-preset-postgres-socket', 'external' => true], $compose['volumes']['postgres_socket']);
        foreach ($compose['services'] as $name => $service) {
            $volumeSources = array_column($service['volumes'] ?? [], 'source');
            self::assertSame($name === 'postgres', in_array('postgres_socket', $volumeSources, true), $name);
        }
        $url = static fn(string $alias): string => 'postgresql://baander:private-database-secret-of-the-preset-tests@pooler:6432/' . $alias . '?serverVersion=18&charset=utf8';
        self::assertSame($url('baander'), $compose['services']['web']['environment']['DATABASE_URL']);
        self::assertSame($url('baander_worker'), Renderer::workerEnvironment($configuration, $this->profile())['DATABASE_URL']);
    }

    public function testRendererRejectsAResolvedProfileOfAnotherCapability(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Configured and resolved deployment capabilities disagree.');
        Renderer::render(Configuration::fromArray(self::transcodeConfiguration()), $this->images(), ApplicationLayout::load(), $this->profile(), 'max_connections = 36', 'owner');
    }

    public function testTheCompileStepFillsTheSharedCacheWithoutNetworkOrTheSharedCacheGuard(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $directory . '/docker');
        chmod($directory . '/docker', 0700);
        AtomicFile::writeJson($directory . '/daemon.json', ['daemonId' => 'owned-daemon']);
        $actual = new EngineExecutor(ExecutionContext::bounded(30, getenv()));
        $executor = $this->createStub(CommandExecutor::class);
        $created = null;
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command, CompletionPolicy $policy) use ($actual, &$created): ProcessResult {
            if (in_array('create', $command->argv, true)) {
                $created = $command;
            }
            return $actual->run($command, $policy);
        });
        $target = new Target($directory . '/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $configuration = Configuration::fromArray(self::configuration());
        try {
            new \ReflectionMethod(Preset::class, 'compileKernelCache')->invoke(
                new Preset($store, new Client($executor, $target, getenv()), $executor, getenv()),
                $configuration,
                ['owner' => 'fixture-owner', 'images' => ['application' => ['id' => 'sha256:' . str_repeat('a', 64)]]],
                ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']),
                $this->profile(),
            );
            self::assertInstanceOf(ProcessSpec::class, $created);
            self::assertSame('/srv/baander/bin/kernel-cache.php', $created->argv[array_key_last($created->argv)]);
            self::assertContains('type=volume,src=' . $configuration->name . '-kernel-cache,dst=/srv/baander/var/cache', $created->argv);
            self::assertSame('none', $created->argv[array_search('--network', $created->argv, true) + 1]);
            self::assertSame('prod', $created->environment['APP_ENV']);
            self::assertArrayNotHasKey('BAANDER_SHARED_KERNEL_CACHE', $created->environment);
            self::assertCount(1, glob($directory . '/helper-measurements/fixture-owner/kernel-cache-*.json'));
            self::assertSame('application', Preset::helperRoles(true)['kernel-cache']);
            self::assertSame('application', Preset::helperRoles(true)['seed-kernel-cache']);
        } finally {
            $actual->close();
            Collector::remove($directory);
        }
    }

    public function testMigrationsTransferGeneratedCredentialsThroughTheRealDisposableWrapper(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $directory . '/docker');
        chmod($directory . '/docker', 0700);
        AtomicFile::writeJson($directory . '/daemon.json', ['daemonId' => 'owned-daemon']);
        // The two disposable runs make 24 process-group Docker calls. Each holds its group for
        // the 250 ms descendant grace after exit and starts the fake Docker's own PHP, so the
        // test needs about 10 s on a developer host; the budget allows three times that.
        $actual = new EngineExecutor(ExecutionContext::bounded(30, getenv()));
        $executor = $this->createStub(CommandExecutor::class);
        $created = null;
        $started = null;
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command, CompletionPolicy $policy) use ($actual, &$created, &$started): ProcessResult {
            if (in_array('create', $command->argv, true)) {
                $created = $command;
            } elseif (in_array('--attach', $command->argv, true)) {
                $started = $command;
            }
            return $actual->run($command, $policy);
        });
        $target = new Target($directory . '/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $configuration = Configuration::fromArray(self::configuration());
        $notices = [];
        $deployment = new Preset($store, new Client($executor, $target, getenv()), $executor, getenv(), notice: static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        try {
            new \ReflectionMethod(Preset::class, 'migrate')->invoke(
                $deployment,
                $configuration,
                ['owner' => 'fixture-owner', 'images' => ['application' => ['id' => 'sha256:' . str_repeat('a', 64)]]],
                ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']),
                $this->profile(),
            );
            self::assertInstanceOf(ProcessSpec::class, $created);
            // A limit would roll a long migration back at every start; the operator hears about it instead.
            self::assertInstanceOf(ProcessSpec::class, $started);
            self::assertNull($started->timeout);
            self::assertNotNull($started->watch);
            ($started->watch->look)(720.0);
            self::assertCount(1, $notices);
            self::assertStringStartsWith('The database migrations have run for 12 minutes. ', $notices[0]);
            self::assertSame('baander-migration', $created->environment['PGAPPNAME']);
            self::assertContains('PGAPPNAME', $created->argv);
            // The migrations reach PostgreSQL directly, so their session ends with the helper.
            self::assertSame('postgresql://baander:private-database-secret-of-the-preset-tests@postgres:5432/baander?serverVersion=18&charset=utf8', $created->environment['DATABASE_URL']);
            self::assertSame('postgresql://baander_control:private-database-secret-of-the-preset-tests@pooler:6432/baander_control?serverVersion=18&charset=utf8', $created->environment['DATABASE_CONTROL_URL']);
            self::assertSame($configuration->name . '-private', $created->argv[array_search('--network', $created->argv, true) + 1]);
            self::assertSame('redis://baander:private-redis-secret-of-the-preset-tests@redis:6379/messages', $created->environment['MESSENGER_TRANSPORT_DSN']);
            self::assertSame('prod', $created->environment['APP_ENV']);
            self::assertContains('doctrine:migrations:migrate', $created->argv);
            self::assertContains('type=volume,src=' . $configuration->name . '-kernel-cache,dst=/srv/baander/var/cache', $created->argv);
            self::assertSame('1', $created->environment['BAANDER_SHARED_KERNEL_CACHE']);
            self::assertContains('--cgroupns', $created->argv);
            self::assertStringContainsString('BAANDER_OPERATOR_MEASURE_V1', implode(' ', $created->argv));
            $measurements = glob($directory . '/helper-measurements/fixture-owner/migration-*.json');
            self::assertCount(1, $measurements);
            self::assertSame('incomplete', AtomicFile::readJson($measurements[0])['status']);
            mkdir($directory . '/runtime/bin', 0700, true);
            $console = $directory . '/runtime/bin/console';
            file_put_contents($console, '<?php $_SERVER["APP_RUNTIME"] = "Symfony\\Component\\Runtime\\GenericRuntime"; require_once '
                . var_export(dirname(__DIR__, 3) . '/vendor/autoload_runtime.php', true)
                . '; return static function (array $context, array $argv): Closure { return static function () use ($context, $argv): int { echo json_encode(["argv" => $argv, "argc" => $context["argc"], "script" => $context["SCRIPT_FILENAME"]], JSON_THROW_ON_ERROR); return 23; }; };');
            $program = $created->argv[array_search('-r', $created->argv, true) + 1];
            self::assertNotContains('private-database-secret-of-the-preset-tests', $created->argv);
            self::assertFileDoesNotExist($directory . '/migration.json');
            new \ReflectionMethod(Preset::class, 'initializeSecrets')->invoke(
                $deployment,
                $configuration,
                ['owner' => 'fixture-owner', 'images' => ['application' => ['id' => 'sha256:' . str_repeat('a', 64)]]],
                ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']),
                $this->profile(),
            );
            $secretsProgram = $created->argv[array_search('-r', $created->argv, true) + 1];
            self::assertSame('postgresql://baander:private-database-secret-of-the-preset-tests@pooler:6432/baander?serverVersion=18&charset=utf8', $created->environment['DATABASE_URL']);
            $migration = $actual->run(new ProcessSpec([PHP_BINARY, '-r', $program, $console, 'doctrine:migrations:migrate', '--no-interaction']), new CompletionPolicy([0, 23]));
            $secrets = $actual->run(new ProcessSpec([PHP_BINARY, '-r', $secretsProgram, $directory . '/runtime']), new CompletionPolicy([0, 23]));
            self::assertSame([23, 23], [$migration->exitCode, $secrets->exitCode]);
            self::assertSame(['argv' => [$console, 'doctrine:migrations:migrate', '--no-interaction'], 'argc' => 3, 'script' => $console], json_decode($migration->stdout, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame(['argv' => [$console, 'app:oauth:generate-keys', '--no-interaction'], 'argc' => 3, 'script' => $console], json_decode($secrets->stdout, true, flags: JSON_THROW_ON_ERROR));
        } finally {
            $actual->close();
            Collector::remove($directory);
        }
    }

    /**
     * What start's secret initialisation does to the secrets volume, by the token signing mode
     * its environment selects and the files the volume holds: the console command it runs,
     * nothing, or a refusal.
     *
     * @return iterable<string,array{array<string,string>,list<string>,int,?string}>
     */
    public static function secretInitialisations(): iterable
    {
        yield 'default mode, empty volume' => [[], [], 23, 'app:oauth:generate-keys'];
        yield 'default mode, secret present' => [[], ['access-token.secret'], 0, null];
        yield 'default mode, key pair present without a secret' => [[], ['private.key', 'public.key'], 23, 'app:oauth:generate-keys'];
        yield 'default mode, one key file without a secret' => [[], ['private.key'], 23, 'app:oauth:generate-keys'];
        yield 'hmac, key pair and secret present' => [['OAUTH_ACCESS_TOKEN_SIGNING' => 'hmac'], ['private.key', 'public.key', 'access-token.secret'], 0, null];
        yield 'default mode, secret is a directory' => [[], ['access-token.secret/'], 1, 'The access token secret is not a regular file'];
        yield 'rsa, empty volume' => [['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa'], [], 23, 'app:oauth:generate-keys'];
        yield 'rsa, secret present without a key pair' => [['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa'], ['access-token.secret'], 23, 'app:oauth:generate-keys'];
        yield 'rsa, key pair present' => [['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa'], ['private.key', 'public.key'], 0, null];
        yield 'rsa, one key file' => [['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa'], ['public.key'], 1, 'Incomplete OAuth key pair'];
    }

    /**
     * @param array<string,string> $environment
     * @param list<string> $files Names under config/secrets/oauth; a trailing slash makes a directory.
     * @param ?string $outcome The console command run, or the start of the refusal.
     */
    #[DataProvider('secretInitialisations')]
    public function testSecretInitialisationCreatesWhatTheConfiguredModeNeedsAndTheVolumeLacks(array $environment, array $files, int $code, ?string $outcome): void
    {
        $root = sys_get_temp_dir() . '/baander.app-secrets-' . (random_bytes(8) |> bin2hex(...));
        mkdir($root . '/config/secrets/oauth', 0700, true);
        mkdir($root . '/bin');
        file_put_contents($root . '/bin/console', '<?php echo json_encode(array_slice($_SERVER["argv"], 1), JSON_THROW_ON_ERROR); exit(23);');
        foreach ($files as $file) {
            str_ends_with($file, '/') ? mkdir($root . '/config/secrets/oauth/' . $file) : file_put_contents($root . '/config/secrets/oauth/' . $file, "fixture\n");
        }
        $executor = new EngineExecutor(ExecutionContext::bounded(30, getenv()));
        try {
            $result = $executor->run(new ProcessSpec(
                [PHP_BINARY, '-r', $this->secretsBootstrapProgram(), $root],
                environment: array_diff_key(getenv(), ['OAUTH_ACCESS_TOKEN_SIGNING' => true]) + $environment,
            ), new CompletionPolicy(null));
            self::assertSame($code, $result->exitCode, $result->stderr);
            match ($code) {
                23 => self::assertSame([$outcome, '--no-interaction'], json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR)),
                0 => self::assertSame('', $result->stdout),
                default => self::assertStringStartsWith((string) $outcome, $result->stderr),
            };
        } finally {
            $executor->close();
            Collector::remove($root);
        }
    }

    /**
     * The application image's health check asks a web server, which no one-shot helper runs; web,
     * which sets no check of its own, keeps it, and the gateway waits for it.
     */
    public function testEveryApplicationImageHelperStartsWithoutTheImageHealthCheck(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $directory . '/docker');
        chmod($directory . '/docker', 0700);
        AtomicFile::writeJson($directory . '/daemon.json', ['daemonId' => 'owned-daemon']);
        // Four disposable runs through the fake Docker take about 20 s on a developer host.
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        $target = new Target($directory . '/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $configuration = Configuration::fromArray(self::configuration());
        $preset = new Preset($store, new Client($executor, $target, getenv()), $executor, getenv());
        $image = 'sha256:' . str_repeat('a', 64);
        $state = ['owner' => 'fixture-owner', 'images' => ['application' => ['id' => $image]]];
        $layout = ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']);
        try {
            new \ReflectionMethod(Preset::class, 'seedVolume')->invoke($preset, $configuration, $state, 'storage', 'baander-preset-storage', 'exit(0);');
            foreach (['compileKernelCache', 'migrate', 'initializeSecrets'] as $helper) {
                new \ReflectionMethod(Preset::class, $helper)->invoke($preset, $configuration, $state, $layout, $this->profile());
            }
            $creates = (file($directory . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])
                |> (static fn(array $lines): array => array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines))
                |> (static fn(array $calls): array => array_filter($calls, static fn(array $call): bool => $call[0] === 'create'));
            self::assertCount(4, $creates);
            foreach ($creates as $create) {
                // Docker reads options only before the image.
                self::assertContains('--no-healthcheck', array_slice($create, 0, (int) array_search($image, $create, true)));
            }
        } finally {
            $executor->close();
            Collector::remove($directory);
        }
        $compose = $this->compose(self::configuration());
        self::assertArrayNotHasKey('healthcheck', $compose['services']['web']);
        self::assertSame(['condition' => 'service_healthy'], $compose['services']['gateway']['depends_on']['web']);
    }

    /** The program start runs in the application image to initialise the secrets volume. */
    private function secretsBootstrapProgram(): string
    {
        static $program = null;
        if (is_string($program)) {
            return $program;
        }
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $directory . '/docker');
        chmod($directory . '/docker', 0700);
        AtomicFile::writeJson($directory . '/daemon.json', ['daemonId' => 'owned-daemon']);
        $actual = new EngineExecutor(ExecutionContext::bounded(30, getenv()));
        $executor = $this->createStub(CommandExecutor::class);
        $created = null;
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command, CompletionPolicy $policy) use ($actual, &$created): ProcessResult {
            if (in_array('create', $command->argv, true)) {
                $created = $command;
            }
            return $actual->run($command, $policy);
        });
        $target = new Target($directory . '/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        try {
            new \ReflectionMethod(Preset::class, 'initializeSecrets')->invoke(
                new Preset($store, new Client($executor, $target, getenv()), $executor, getenv()),
                Configuration::fromArray(self::configuration()),
                ['owner' => 'fixture-owner', 'images' => ['application' => ['id' => 'sha256:' . str_repeat('a', 64)]]],
                ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']),
                $this->profile(),
            );
            self::assertInstanceOf(ProcessSpec::class, $created);

            return $program = $created->argv[array_search('-r', $created->argv, true) + 1];
        } finally {
            $actual->close();
            Collector::remove($directory);
        }
    }

    public function testStartingWithAnotherVolumeInventoryDoesNotStopTheSavedDeployment(): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands): void {
            $configuration = self::configuration();
            $configuration['volumes'] = ['media' => 'another-media-volume'];
            try {
                $deployment->start(Configuration::fromArray($configuration));
                self::fail('Accepted a different persistent volume inventory.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('separate state directory', $error->getMessage());
            }
            self::assertSame([], $commands);
            self::assertSame('starting', $store->load()['phase']);
        });
    }

    public function testStopKeepsNamedVolumesAndCanRecoverAnInterruptedStart(): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands): void {
            $result = $deployment->stop();
            self::assertSame('stopped', $result['phase']);
            self::assertSame('stopped', $store->load()['phase']);
            $down = array_filter($commands, static fn(array $arguments): bool => in_array('down', $arguments, true)) |> array_values(...);
            self::assertCount(1, $down);
            self::assertNotContains('--volumes', $down[0]);
            self::assertNotContains('-v', $down[0]);
            self::assertSame('baander-preset-media', $result['dataVolumes']['media']);
        });
    }

    public function testStartRefusesImagesOfTwoRevisionsBeforeItStopsAnything(): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands): void {
            $configuration = self::configuration();
            $configuration['images']['worker'] = self::EARLIER_IMAGE;
            try {
                $deployment->start(Configuration::fromArray($configuration));
                self::fail('Started images of two source revisions.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('must declare the same source revision', $error->getMessage());
            }
            self::assertSame(['image'], array_column($commands, 0) |> array_unique(...) |> array_values(...));
            self::assertSame('starting', $store->load()['phase']);
        });
    }

    /**
     * The prune that removed the workers can have removed the database their operator writes to,
     * and the saved operator image, which only a start can replace.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRemovedWorkersRetireAfterTheDatabaseStarted(bool $start): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands) use ($start): void {
            self::saveWorkers($store);
            $configuration = Configuration::fromArray(self::configuration());
            try {
                $start ? $deployment->start($configuration, workersRemoved: true) : $deployment->stop(workersRemoved: true);
            } catch (\RuntimeException) {
                // The daemon of this test creates no operator container.
            }
            self::assertSame('stopping', $store->load()['phase']);
            $operator = $start ? 'sha256:' . hash('sha256', $configuration->images['operator']->reference) : 'sha256:operator';
            $steps = array_map(static fn(array $arguments): string => match (true) {
                in_array('up', $arguments, true) => 'up ' . implode(' ', array_slice($arguments, array_search('--wait', $arguments, true) + 1)),
                in_array('label=app.baander.worker.boot-id=boot', $arguments, true) => 'list',
                $arguments[0] === 'create' && in_array($operator, $arguments, true) => 'operator',
                in_array('down', $arguments, true) => 'down',
                default => '',
            }, $commands) |> array_filter(...) |> array_values(...);
            self::assertSame(['list', 'up postgres pooler', 'list', 'operator'], array_slice($steps, 0, 4));
            self::assertNotContains('down', $steps);
        });
    }

    public function testWorkersThatStillExistRefuseTheFlagBeforeAnythingChanges(): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands): void {
            self::saveWorkers($store);
            $saved = $store->load();
            try {
                $deployment->stop(workersRemoved: true);
                self::fail('A worker container that exists was taken as removed.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('still exist: worker-container', $error->getMessage());
            }
            self::assertSame($saved, $store->load());
            self::assertFalse(array_any($commands, static fn(array $arguments): bool => array_intersect(['up', 'down', 'create'], $arguments) !== []));
        }, workerContainers: 'worker-container');
    }

    private static function saveWorkers(StateStore $store): void
    {
        $store->save([...$store->load(), 'images' => ['operator' => ['id' => 'sha256:operator']]]);
        $workers = $store->workers();
        AtomicFile::writeJson($workers->directory() . '/boot/manifest.json', ['namespace' => 'preset', 'bootId' => 'boot', 'imageId' => 'sha256:worker', 'mediaMounts' => []]);
        AtomicFile::writeJson($workers->directory() . '/boot/credentials.json', []);
        $workers->save(['phase' => 'retirement_unconfirmed', 'boot_id' => 'boot', 'namespace' => 'preset', 'operator_image' => 'sha256:lost',
            'network' => 'preset-private', 'socket' => '/run/baander.app-docker.sock', 'layout' => ['version' => 1, 'root' => '/srv/baander'],
            'directory' => $workers->directory() . '/boot', 'target' => $store->load()['target']]);
    }

    /** A killed launcher leaves the receipt of the helper it ran, and with it the next action refuses. */
    public function testAnActionRemovesTheHelpersOfAKilledOneAndStatusDoesNot(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $docker = dirname(__DIR__, 3) . '/packages/baander-containers/tests/Fixtures/resource-ledger-docker.php';
        $target = new Target($docker, 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null)->toArray();
        $environment = array_replace(getenv(), ['RESOURCE_TEST_STATE' => $directory]);
        new StateStore($directory)->save(['version' => 1, 'target' => $target, 'composeFile' => $directory . '/absent.json', 'composeHash' => '']);
        $receipt = $directory . '/migration.json';
        AtomicFile::writeJson($receipt, ['version' => 1, 'token' => str_repeat('a', 32), 'target' => $target, 'resources' => []]);
        try {
            foreach (['status' => true, 'stop' => false] as $action => $kept) {
                try {
                    Preset::execute($action, $directory, null, dirname(__DIR__, 3), $environment);
                } catch (\Throwable) {
                    // The saved state names no deployment; only the receipt matters here.
                }
                self::assertSame($kept, is_file($receipt), $action);
            }
        } finally {
            Collector::remove($directory);
        }
    }

    /** An accepted command line fails later, at the state directory, which cannot be created. */
    #[TestWith(['start', true])]
    #[TestWith(['stop', true])]
    #[TestWith(['render', false])]
    #[TestWith(['status', false])]
    #[TestWith(['pull', false])]
    public function testOnlyStartAndStopTakeTheRemovedWorkersFlag(string $action, bool $accepted): void
    {
        $configuration = in_array($action, ['stop', 'status'], true) ? [] : ['--config', '/etc/baander.json'];
        try {
            Preset::main([$action, '--state', '/dev/null/state', ...$configuration, '--workers-removed'], dirname(__DIR__, 3), []);
            self::fail('A state directory below a device was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertFalse($accepted, $error->getMessage());
        } catch (\RuntimeException $error) {
            self::assertTrue($accepted, $error->getMessage());
        }
    }

    public function testStopRefusesForeignComposeContainersBeforeRemovingAnything(): void
    {
        $this->withSavedDeployment(function (Preset $deployment, StateStore $store, array &$commands): void {
            try {
                $deployment->stop();
                self::fail('Removed an unowned Compose project.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('another deployment', $error->getMessage());
            }
            self::assertSame('starting', $store->load()['phase']);
            self::assertSame([], array_filter($commands, static fn(array $arguments): bool => in_array('down', $arguments, true)) |> array_values(...));
        }, true);
    }

    /**
     * Runs the test against a deployment saved in the starting phase. The test receives the
     * Docker arguments of each command and, at the same index, its process timeout.
     *
     * @param array<string,mixed>|null $configuration the saved configuration, the remux one by default
     */
    private function withSavedDeployment(\Closure $test, bool $foreign = false, ?array $configuration = null, string $workerContainers = ''): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $commands = [];
        $timeouts = [];
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command) use (&$commands, &$timeouts, $foreign, $workerContainers): ProcessResult {
            $arguments = array_slice($command->argv, 3);
            $commands[] = $arguments;
            $timeouts[] = $command->timeout;
            $output = match ($arguments[0]) {
                'info' => '{"ID":"owned-daemon"}',
                'inspect' => json_encode([['Config' => ['Labels' => ['org.baander.preset.owner' => 'foreign']]]], JSON_THROW_ON_ERROR),
                'compose' => in_array('ps', $arguments, true) && $foreign ? 'container-id' : '',
                'image' => in_array('--format', $arguments, true)
                    ? 'sha256:' . hash('sha256', $arguments[array_key_last($arguments)])
                    : json_encode([self::applicationImage($arguments[array_key_last($arguments)])], JSON_THROW_ON_ERROR),
                'ps' => $workerContainers,
                default => '',
            };
            return new ProcessResult($arguments[0] === 'network' ? 1 : 0, null, false, false, $output, '', 0);
        });
        AtomicFile::write($directory . '/compose-fixture.json', '{}');
        $store->save(['version' => 1, 'phase' => 'starting', 'owner' => 'owned',
            'configuration' => Configuration::fromArray($configuration ?? self::configuration())->toArray(),
            'target' => $target->toArray(), 'profile' => $this->profile()->toArray(), 'profileFingerprint' => $this->profile()->fingerprint(),
            'composeFile' => $directory . '/compose-fixture.json', 'composeHash' => hash('sha256', '{}'), 'configurationVolumes' => []]);
        try {
            $test(new Preset($store, new Client($executor, $target, []), $executor, []), $store, $commands, $timeouts);
        } finally {
            Collector::remove($directory);
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function compose(array $data): array
    {
        return Renderer::render(
            Configuration::fromArray($data),
            $this->images(),
            ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']),
            $this->profile(),
            'max_connections = 21',
            'owner',
        );
    }

    /** @param array<string,mixed> $data */
    private function gatewayConfiguration(array $data): string
    {
        return Renderer::configurationFiles(Configuration::fromArray($data), 'max_connections = 21')['gateway_configuration']['content'];
    }

    /**
     * Runs the start check against a daemon whose network inventory is the given inspections.
     *
     * @param array<string,mixed> $data
     * @param list<array<string,mixed>> $networks
     */
    private function assertEdgeSubnetFree(array $data, array $networks): void
    {
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command) use ($networks): ProcessResult {
            $arguments = array_slice($command->argv, 3);
            $output = match (array_slice($arguments, 0, 2)) {
                ['network', 'ls'] => self::networkNames($networks) . "\n",
                ['network', 'inspect'] => json_encode($networks, JSON_THROW_ON_ERROR),
                default => throw new \LogicException('Unexpected Docker command: ' . implode(' ', $arguments)),
            };
            return new ProcessResult(0, null, false, false, $output, '', 0);
        });
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $preset = new Preset(new StateStore($directory), new Client($executor, $target, []), $executor, []);
        try {
            new \ReflectionMethod(Preset::class, 'assertEdgeSubnetFree')->invoke($preset, Configuration::fromArray($data));
        } finally {
            Collector::remove($directory);
        }
    }

    /** @param list<array<string,mixed>> $networks */
    private static function networkNames(array $networks): string
    {
        $indexes = array_keys($networks);
        return implode("\n", array_map(static fn(int $index): string => 'network-' . $index, $indexes));
    }

    /**
     * Runs start's last Compose step against a daemon that fails it with the given error output, and
     * returns the error start reports.
     *
     * @param array<string,mixed> $data
     */
    private function startEdgeServicesFailing(array $data, string $stderr): \RuntimeException
    {
        try {
            $this->startEdgeServices($data, new ProcessResult(1, null, false, false, '', $stderr, 0));
        } catch (\RuntimeException $error) {
            return $error;
        }
        self::fail('Start ignored a failed Compose step.');
    }

    /**
     * Runs start's last Compose step, which creates the edge network and starts web, against a daemon
     * that answers it with the given result, and returns the command it ran.
     *
     * @param array<string,mixed> $data
     */
    private function startEdgeServices(array $data, ProcessResult $answer = new ProcessResult(0, null, false, false, '', '', 0)): ProcessSpec
    {
        $ran = null;
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command, CompletionPolicy $policy) use ($answer, &$ran): ProcessResult {
            $ran = $command;

            return $policy->complete($answer, $command);
        });
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        AtomicFile::write($directory . '/compose-fixture.json', '{}');
        $store->save(['version' => 1, 'phase' => 'starting', 'composeFile' => $directory . '/compose-fixture.json']);
        $preset = new Preset($store, new Client($executor, $target, []), $executor, []);
        try {
            new \ReflectionMethod(Preset::class, 'startEdgeServices')->invoke($preset, Configuration::fromArray($data));
        } finally {
            Collector::remove($directory);
        }
        self::assertInstanceOf(ProcessSpec::class, $ran);

        return $ran;
    }

    /**
     * A preset over the given state directory whose daemon answers the question about the
     * database volume with the given result and takes no other command than its identity check.
     *
     * @param list<list<string>> $commands
     * @param list<string> $notices
     */
    private function presetAnswering(string $directory, ProcessResult $volume, array &$commands, array &$notices): Preset
    {
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command) use (&$commands, $volume): ProcessResult {
            $arguments = array_slice($command->argv, 3);
            $commands[] = $arguments;
            return match ($arguments[0]) {
                'info' => new ProcessResult(0, null, false, false, '{"ID":"owned-daemon"}', '', 0),
                'volume' => $volume,
                default => throw new \LogicException('Unexpected Docker command: ' . implode(' ', $arguments)),
            };
        });
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);

        return new Preset(new StateStore($directory), new Client($executor, $target, []), $executor, [], notice: static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
    }

    /**
     * The configuration render and start go on with: the given one, completed with the secrets it omits.
     *
     * @param array<string,mixed> $data
     */
    private static function resolveSecrets(Preset $preset, array $data): Configuration
    {
        return new \ReflectionMethod(Preset::class, 'resolveSecrets')->invoke($preset, Configuration::fromArray($data));
    }

    /** @return array<string,array{id:string}> */
    private function images(): array
    {
        $images = [];
        foreach (Configuration::IMAGE_ROLES as $index => $role) {
            $images[$role] = ['id' => 'sha256:' . str_repeat(dechex($index + 1), 64)];
        }
        return $images;
    }

    /** @return array<string,mixed> what the daemon reports of an application image */
    private static function applicationImage(string $id): array
    {
        $layout = ApplicationLayout::load(dirname(__DIR__, 2) . '/baander-configuration/resources/application-layout.json');

        return ['Config' => [
            'Env' => ['APP_HOME=' . $layout->root],
            'WorkingDir' => $layout->root,
            'Labels' => [
                ApplicationLayout::IMAGE_LABEL => json_encode($layout->toArray(), JSON_THROW_ON_ERROR),
                'org.opencontainers.image.revision' => $id === 'sha256:' . hash('sha256', self::EARLIER_IMAGE) ? 'earlier' : 'current',
            ],
        ]];
    }

    /** The resolved profile of the remux configuration, or of the transcode configuration with the image's slot defaults. */
    private function profile(string $capability = 'remux'): ImageProfile
    {
        $deployment = $capability === 'remux' ? new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2) : new DeploymentProfile();
        return ImageProfile::fromArray([
            'version' => 2,
            'deployment' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'autoscaling' => ['minimumConcurrency' => 1, 'maximumConcurrency' => 1],
            'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320],
        ]);
    }

    public function testStateUsesPrivateAtomicDocumentsAndExclusiveLock(): void
    {
        $directory = sys_get_temp_dir() . '/baander.app-preset-' . (random_bytes(8) |> bin2hex(...));
        $store = new StateStore($directory);
        try {
            self::assertNull($store->load());
            $store->save(['version' => 1, 'phase' => 'prepared']);
            self::assertSame('prepared', $store->load()['phase']);
            self::assertSame(0600, fileperms($directory . '/state.json') & 0777);
            $lock = $store->lock();
            try {
                $this->expectException(\RuntimeException::class);
                $store->lock();
            } finally {
                $lock->release();
            }
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
