<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Deployment\Preset;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\Generator;
use Baander\Deployment\Presets\StateStore;
use Baander\Deployment\Turnkey\ConfigurationFile;
use Baander\Deployment\Turnkey\Controller;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Filesystem\AtomicFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

final class TurnkeyConfigurationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-turnkey-' . (random_bytes(8) |> bin2hex(...));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /**
     * @param array<string,string> $overrides
     * @return array<string,string>
     */
    private static function environment(array $overrides = []): array
    {
        return array_replace([
            ConfigurationFile::APPLICATION_IMAGE => 'registry.baander.app/baander:qualification',
            ConfigurationFile::WORKER_IMAGE => 'registry.baander.app/baander-worker:qualification',
            ConfigurationFile::OPERATOR_IMAGE => 'registry.baander.app/baander-operator:qualification',
            ConfigurationFile::POSTGRES_IMAGE => 'registry.baander.app/baander-postgres:qualification',
        ], $overrides);
    }

    public function testTheFirstLoadGeneratesACompleteStepPresetFromTheEnvironment(): void
    {
        $path = $this->directory . '/state/preset.json';
        $configuration = new ConfigurationFile($path, self::environment())->load();

        self::assertFileExists($path);
        self::assertSame(0700, fileperms(dirname($path)) & 0777);
        self::assertSame('baander', $configuration->name);
        self::assertSame('transcode', $configuration->capability);
        self::assertSame('http://localhost:8080', $configuration->origin);
        self::assertSame('127.0.0.1', $configuration->listenAddress);
        self::assertSame(8080, $configuration->listenPort);
        self::assertSame(['webWorkers' => 4, 'databaseSlots' => 10, 'ordinaryConsumers' => 4, 'sharedBuffersMiB' => 256, 'workMemMiB' => 16, 'videoSlots' => 8, 'audioSlots' => 12], $configuration->size);
        self::assertSame([
            'application' => 'registry.baander.app/baander:qualification',
            'worker' => 'registry.baander.app/baander-worker:qualification',
            'operator' => 'registry.baander.app/baander-operator:qualification',
            'postgres' => 'registry.baander.app/baander-postgres:qualification',
            'gateway' => ToolingConfiguration::resolve()->images->role('presetGateway')->reference,
            'redis' => ToolingConfiguration::resolve()->images->role('presetRedis')->reference,
        ], array_map(static fn($image): string => $image->reference, $configuration->images));
    }

    public function testTheGeneratedFileFollowsEnvironmentChangesWhileAConfiguredFileIsRetained(): void
    {
        $path = $this->directory . '/preset.json';
        $first = new ConfigurationFile($path, self::environment([
            ConfigurationFile::SIZE => '4',
            ConfigurationFile::CAPABILITY => 'remux',
            ConfigurationFile::NAME => 'living-room',
            ConfigurationFile::ORIGIN => 'https://media.baander.app',
            ConfigurationFile::LISTEN_ADDRESS => '0.0.0.0',
            ConfigurationFile::LISTEN_PORT => '8088',
        ]));
        $configuration = $first->load();
        self::assertSame('living-room', $configuration->name);
        self::assertSame('remux', $configuration->capability);
        self::assertSame('https://media.baander.app', $configuration->origin);
        self::assertSame('0.0.0.0', $configuration->listenAddress);
        self::assertSame(8088, $configuration->listenPort);
        self::assertSame(['webWorkers' => 2, 'databaseSlots' => 4, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 128, 'workMemMiB' => 4, 'copySlots' => 2], $configuration->size);

        $second = new ConfigurationFile($path, self::environment([
            ConfigurationFile::SIZE => '16',
            ConfigurationFile::CAPABILITY => 'transcode',
            ConfigurationFile::APPLICATION_IMAGE => 'registry.baander.app/baander:next',
        ]))->load();
        self::assertSame('baander', $second->name);
        self::assertSame('transcode', $second->capability);
        self::assertSame('registry.baander.app/baander:next', $second->images['application']->reference);
        self::assertSame(['webWorkers' => 4, 'databaseSlots' => 10, 'ordinaryConsumers' => 4, 'sharedBuffersMiB' => 256, 'workMemMiB' => 16, 'videoSlots' => 8, 'audioSlots' => 12], $second->size);

        $retained = $this->directory . '/retained.json';
        $custom = Generator::preset(8, 'remux', 'retained') |> Generator::encode(...);
        AtomicFile::write($retained, $custom);
        $explicit = new ConfigurationFile($retained, self::environment([
            ConfigurationFile::CONFIG_FILE => $retained,
            ConfigurationFile::SIZE => '64',
        ]))->load();
        self::assertSame('retained', $explicit->name);
        self::assertSame('remux', $explicit->capability);
        self::assertSame($custom, (string) file_get_contents($retained));
    }

    public function testAnExplicitConfigurationMustExistAndIsNotGenerated(): void
    {
        $path = $this->directory . '/missing.json';
        try {
            new ConfigurationFile($path, self::environment([ConfigurationFile::CONFIG_FILE => $path]))->load();
            self::fail('Generated a file at an explicitly configured path.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('does not exist', $error->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    public function testThePortSelectsTheDefaultOriginAndOptionalImagesAndHardwareArePassedToThePreset(): void
    {
        $configuration = new ConfigurationFile($this->directory . '/preset.json', self::environment([
            ConfigurationFile::LISTEN_PORT => '9090',
            ConfigurationFile::GATEWAY_IMAGE => 'registry.baander.app/gateway:qualification',
            ConfigurationFile::REDIS_IMAGE => 'registry.baander.app/redis:qualification',
            ConfigurationFile::HARDWARE_ACCELERATOR => 'vaapi',
            ConfigurationFile::HARDWARE_DEVICE => '/dev/dri/renderD128',
            ConfigurationFile::HARDWARE_GROUP => '993',
        ]))->load();

        self::assertSame('http://localhost:9090', $configuration->origin);
        self::assertSame(9090, $configuration->listenPort);
        self::assertSame('registry.baander.app/gateway:qualification', $configuration->images['gateway']->reference);
        self::assertSame('registry.baander.app/redis:qualification', $configuration->images['redis']->reference);
        self::assertSame(['accelerator' => 'vaapi', 'device' => '/dev/dri/renderD128', 'group' => 993], $configuration->toArray()['hardware']);
    }

    public function testTheAnnouncedNameIsPassedToThePresetOnlyWhenItIsSet(): void
    {
        $origin = [ConfigurationFile::ORIGIN => 'http://192.168.1.10:8080'];
        $load = fn(array $environment): ?string => new ConfigurationFile($this->directory . '/preset.json', self::environment([...$origin, ...$environment]))->load()->announceAs;

        self::assertNull($load([]));
        self::assertNull($load([ConfigurationFile::ANNOUNCE_AS => '']));
        self::assertSame('Living room', $load([ConfigurationFile::ANNOUNCE_AS => 'Living room']));
    }

    public function testTheMediaFoldersArePassedToThePresetOnlyWhenThereAreSome(): void
    {
        $path = $this->directory . '/preset.json';
        $load = static fn(array $environment): array => new ConfigurationFile($path, self::environment($environment))->load()->mediaFolders;

        self::assertSame([], $load([]));
        $without = (string) file_get_contents($path);
        self::assertStringNotContainsString('mediaFolders', $without);
        self::assertSame([], $load([ConfigurationFile::MEDIA_FOLDERS => '']));
        self::assertSame($without, (string) file_get_contents($path));

        self::assertSame(
            ['music' => "/srv/Rock 'n' Roll = \$HOME #1", '2024' => '/mnt/nas/Müsik & Film'],
            $load([ConfigurationFile::MEDIA_FOLDERS => "music=/srv/Rock 'n' Roll = \$HOME #1:2024=/mnt/nas/Müsik & Film:"]),
        );
    }

    /** @return iterable<string, array{array<string,string>, string}> */
    public static function invalidEnvironment(): iterable
    {
        yield 'a folder without a name' => [self::environment([ConfigurationFile::MEDIA_FOLDERS => '/srv/music']), 'BAANDER_MEDIA_FOLDERS must list folders as name=/path with a colon between them'];
        yield 'a folder without a path' => [self::environment([ConfigurationFile::MEDIA_FOLDERS => 'music=']), 'BAANDER_MEDIA_FOLDERS must list folders as name=/path'];
        yield 'two folders with one name' => [self::environment([ConfigurationFile::MEDIA_FOLDERS => 'music=/srv/music:music=/mnt/music']), 'BAANDER_MEDIA_FOLDERS has two folders with the name music.'];
        yield 'a folder name that is no slug' => [self::environment([ConfigurationFile::MEDIA_FOLDERS => 'My Music=/srv/music']), 'The name "My Music" cannot be used for a media folder.'];
        yield 'announced default origin' => [self::environment([ConfigurationFile::ANNOUNCE_AS => 'Living room']), 'listen.announceAs needs an origin other devices can use'];
        yield 'missing application image' => [array_diff_key(self::environment(), [ConfigurationFile::APPLICATION_IMAGE => true]), 'BAANDER_APPLICATION_IMAGE is required'];
        yield 'missing worker image' => [array_diff_key(self::environment(), [ConfigurationFile::WORKER_IMAGE => true]), 'BAANDER_WORKER_IMAGE is required'];
        yield 'missing operator image' => [array_diff_key(self::environment(), [ConfigurationFile::OPERATOR_IMAGE => true]), 'BAANDER_OPERATOR_IMAGE is required'];
        yield 'missing postgres image' => [array_diff_key(self::environment(), [ConfigurationFile::POSTGRES_IMAGE => true]), 'BAANDER_POSTGRES_IMAGE is required'];
        yield 'non-numeric size' => [self::environment([ConfigurationFile::SIZE => 'large']), 'BAANDER_SIZE must be a whole number'];
        yield 'zero size' => [self::environment([ConfigurationFile::SIZE => '0']), 'BAANDER_SIZE must be a whole number'];
        yield 'out-of-range size' => [self::environment([ConfigurationFile::SIZE => '65']), 'between 1 and 64'];
        yield 'non-numeric port' => [self::environment([ConfigurationFile::LISTEN_PORT => 'http']), 'BAANDER_LISTEN_PORT must be a TCP port'];
        yield 'out-of-range port' => [self::environment([ConfigurationFile::LISTEN_PORT => '65536']), 'BAANDER_LISTEN_PORT must be a TCP port'];
        yield 'unknown capability' => [self::environment([ConfigurationFile::CAPABILITY => 'convert']), 'Select the transcode or remux deployment capability'];
        yield 'invalid name' => [self::environment([ConfigurationFile::NAME => 'Bad Name']), 'Deployment name requires'];
        yield 'non-numeric hardware group' => [self::environment([ConfigurationFile::HARDWARE_ACCELERATOR => 'vaapi', ConfigurationFile::HARDWARE_GROUP => 'render']), 'BAANDER_HARDWARE_GROUP must be a numeric group ID'];
        yield 'hardware device without accelerator' => [self::environment([ConfigurationFile::HARDWARE_DEVICE => '/dev/dri/renderD128']), 'BAANDER_HARDWARE_DEVICE requires BAANDER_HARDWARE_ACCELERATOR'];
        yield 'hardware group without accelerator' => [self::environment([ConfigurationFile::HARDWARE_GROUP => '993']), 'BAANDER_HARDWARE_GROUP requires BAANDER_HARDWARE_ACCELERATOR'];
        yield 'hardware on a remux preset' => [self::environment([ConfigurationFile::CAPABILITY => 'remux', ConfigurationFile::HARDWARE_ACCELERATOR => 'vaapi', ConfigurationFile::HARDWARE_DEVICE => '/dev/dri/renderD128']), 'A remux deployment runs no hardware encoder'];
        yield 'control character in image' => [self::environment([ConfigurationFile::APPLICATION_IMAGE => "registry.baander.app/baander\nlatest"]), 'must not contain control characters'];
    }

    /** @param array<string,string> $environment */
    #[DataProvider('invalidEnvironment')]
    public function testAnInvalidEnvironmentIsRefusedAndWritesNoConfiguration(array $environment, string $message): void
    {
        $path = $this->directory . '/preset.json';
        try {
            new ConfigurationFile($path, $environment)->load();
            self::fail('Accepted an invalid turnkey environment.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    public function testAnExistingConfigurationIsValidatedBeforeItIsUsed(): void
    {
        $path = $this->directory . '/preset.json';
        $invalid = json_encode(['version' => 2, 'name' => 'baander'], JSON_THROW_ON_ERROR);
        AtomicFile::write($path, $invalid);
        try {
            new ConfigurationFile($path, self::environment([ConfigurationFile::CONFIG_FILE => $path]))->load();
            self::fail('Accepted an existing invalid configuration.');
        } catch (\InvalidArgumentException) {
            self::assertSame($invalid, (string) file_get_contents($path));
        }
    }

    public function testTheConfigurationPathMustBeAbsolute(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be absolute');
        new ConfigurationFile('preset.json', self::environment());
    }

    public function testTheDefaultConfigurationPathLivesInTheStateDirectoryAndCanBeOverridden(): void
    {
        $default = new Controller('/srv/baander', '/state', self::environment());
        self::assertSame('/state/preset.json', $default->configurationFile());
        $custom = new Controller('/srv/baander', '/state', self::environment([
            ConfigurationFile::CONFIG_FILE => '/etc/baander/preset.json',
        ]));
        self::assertSame('/etc/baander/preset.json', $custom->configurationFile());

        $this->expectException(\InvalidArgumentException::class);
        new Controller('/srv/baander', '/state', self::environment([
            ConfigurationFile::CONFIG_FILE => 'preset.json',
        ]))->configurationFile();
    }

    public function testTheTurnkeyComposeUsesSeparateProjectStateAndPrebuiltImagesFromOneVersion(): void
    {
        $document = Yaml::parseFile(dirname(__DIR__, 3) . '/deploy/compose/docker-compose.yml');
        self::assertSame('${BAANDER_NAME:-baander}-install', $document['name']);
        self::assertSame(['controller'], array_keys($document['services']));
        self::assertSame(['state'], array_keys($document['volumes']));
        self::assertSame('${BAANDER_NAME:-baander}-install-state', $document['volumes']['state']['name']);

        $controller = $document['services']['controller'];
        self::assertSame('ghcr.io/baander-app/baander-operator:${BAANDER_VERSION:-latest}', $controller['image']);
        self::assertSame('unless-stopped', $controller['restart']);
        self::assertSame('0:0', $controller['user']);
        self::assertSame(['/usr/local/bin/start-installer.sh'], $controller['entrypoint']);
        self::assertSame(['label=disable'], $controller['security_opt']);
        self::assertGreaterThanOrEqual(230, (int) rtrim((string) $controller['stop_grace_period'], 's'));

        $environment = $controller['environment'];
        self::assertSame('/state', $environment[ConfigurationFile::STATE_DIRECTORY]);
        self::assertSame('${BAANDER_NAME:-baander}-install-state', $environment[ConfigurationFile::STATE_VOLUME]);
        foreach (['application' => 'APPLICATION', 'worker' => 'WORKER', 'operator' => 'OPERATOR'] as $role => $suffix) {
            self::assertArrayHasKey('BAANDER_' . $suffix . '_IMAGE', $environment);
            self::assertStringEndsWith(':${BAANDER_VERSION:-latest}', $environment['BAANDER_' . $suffix . '_IMAGE']);
            self::assertTrue(str_starts_with($environment['BAANDER_' . $suffix . '_IMAGE'], 'ghcr.io/baander-app/'));
        }
        self::assertSame('ghcr.io/baander-app/baander-postgres:${BAANDER_POSTGRES_VERSION:-latest}', $environment[ConfigurationFile::POSTGRES_IMAGE]);
        self::assertSame('${BAANDER_SIZE:-16}', $environment[ConfigurationFile::SIZE]);
        self::assertSame('${BAANDER_CAPABILITY:-transcode}', $environment[ConfigurationFile::CAPABILITY]);
        self::assertSame('${BAANDER_LISTEN_ADDRESS:-127.0.0.1}', $environment[ConfigurationFile::LISTEN_ADDRESS]);
        self::assertSame('${BAANDER_PULL_IMAGES:-true}', $environment[ConfigurationFile::PULL_IMAGES]);
        self::assertSame('${BAANDER_ANNOUNCE_AS:-}', $environment[ConfigurationFile::ANNOUNCE_AS]);
        self::assertSame('${BAANDER_HARDWARE_ACCELERATOR:-}', $environment[ConfigurationFile::HARDWARE_ACCELERATOR]);
        self::assertSame('${BAANDER_HARDWARE_DEVICE:-}', $environment[ConfigurationFile::HARDWARE_DEVICE]);
        self::assertSame('${BAANDER_HARDWARE_GROUP:-}', $environment[ConfigurationFile::HARDWARE_GROUP]);
        self::assertSame('${BAANDER_MEDIA_FOLDERS:-}', $environment[ConfigurationFile::MEDIA_FOLDERS]);
        self::assertSame('${BAANDER_INSTALL_DIR:-}', $environment[ConfigurationFile::INSTALL_DIRECTORY]);
        self::assertSame('${BAANDER_GATEWAY_IMAGE:-}', $environment[ConfigurationFile::GATEWAY_IMAGE]);
        self::assertSame('${BAANDER_REDIS_IMAGE:-}', $environment[ConfigurationFile::REDIS_IMAGE]);
        self::assertContains('${DOCKER_SOCKET:-/var/run/docker.sock}:/var/run/docker.sock', $controller['volumes']);
        self::assertContains('state:/state', $controller['volumes']);
        self::assertArrayNotHasKey('ports', $controller, 'The deployment gateway publishes the configured port.');
        self::assertSame(['CMD', '/usr/local/bin/start-installer.sh', '--healthcheck'], $controller['healthcheck']['test']);
        self::assertSame('300s', $controller['healthcheck']['start_period']);
    }

    public function testPullResolvesEveryConfiguredImageToAnImmutableIdentity(): void
    {
        $commands = [];
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function (ProcessSpec $command) use (&$commands): ProcessResult {
            $arguments = array_slice($command->argv, 3);
            $commands[] = $arguments;
            if ($arguments[0] === 'info') {
                return new ProcessResult(0, null, false, false, '{"ID":"owned-daemon"}', '', 0);
            }
            if ($arguments[0] === 'pull') {
                return new ProcessResult(0, null, false, false, '', '', 0);
            }
            if (array_slice($arguments, 0, 2) === ['image', 'inspect']) {
                return new ProcessResult(0, null, false, false, 'sha256:' . hash('sha256', $arguments[4]), '', 0);
            }
            throw new \LogicException('Unexpected Docker command: ' . implode(' ', $arguments));
        });
        $target = new Target('/usr/bin/docker', 'unix:///run/baander.app-docker.sock', 'owned-daemon', null, null);
        $configuration = Configuration::fromArray([
            'version' => 2, 'name' => 'baander-pull', 'capability' => 'remux',
            'size' => ['webWorkers' => 1, 'databaseSlots' => 2, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 32, 'workMemMiB' => 2, 'copySlots' => 1],
            'origin' => 'http://localhost:8080', 'listen' => ['address' => '127.0.0.1', 'port' => 8080, 'frontProxies' => []],
            'network' => ['subnet' => '10.231.0.0/28', 'ipv6' => true, 'subnet6' => 'fd00:baa:231::/64'],
            'images' => array_fill_keys(['application', 'worker', 'operator', 'postgres', 'gateway', 'redis'], 'registry.baander.app/baander:qualification'),
            'environment' => ['DB_USERNAME' => 'baander', 'DB_DATABASE' => 'baander', 'MAILER_DSN' => 'null://null'],
        ]);
        $result = new Preset(new StateStore($this->directory), new Client($executor, $target, []), $executor, [])->pull($configuration);

        self::assertSame(['application', 'worker', 'operator', 'postgres', 'gateway', 'redis'], array_keys($result['images']));
        foreach ($result['images'] as $role => $image) {
            self::assertSame('registry.baander.app/baander:qualification', $image['reference'], $role);
            self::assertSame('sha256:' . hash('sha256', 'registry.baander.app/baander:qualification'), $image['id'], $role);
        }
        self::assertCount(13, $commands);
        self::assertSame('info', $commands[0][0]);
        self::assertSame('pull', $commands[1][0]);
        self::assertSame(['image', 'inspect'], array_slice($commands[2], 0, 2));
    }

    public function testTheInstallerEntrypointAndComposePluginAreInTheOperatorStage(): void
    {
        $dockerfile = (string) file_get_contents(dirname(__DIR__, 3) . '/Dockerfile');
        $operator = explode('FROM production AS dev-operator', $dockerfile, 2)[1];
        self::assertStringContainsString('COPY --from=operator-helper /usr/local/libexec/docker/cli-plugins /usr/local/libexec/docker/cli-plugins', $operator);
        self::assertStringContainsString('COPY --chmod=755 ./docker/general/start-installer.sh /usr/local/bin/start-installer.sh', $operator);
        self::assertStringContainsString('ENTRYPOINT ["/usr/local/bin/start-operator.sh"]', $operator);
        self::assertFileExists(dirname(__DIR__, 3) . '/docker/general/start-installer.sh');
        self::assertFileExists(dirname(__DIR__, 3) . '/scripts/compose-controller.php');
    }
}
