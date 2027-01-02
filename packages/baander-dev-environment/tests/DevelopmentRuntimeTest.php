<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Configuration\ApplicationLayout;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Deployment\Observability\LogCollection;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\Tests\Support\RuntimeRecordingRunner;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\ProcessResult;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DevelopmentRuntimeTest extends TestCase
{
    private string $root;
    private string $docker;
    private InstanceStateStore $store;
    private ComposeRuntime $runtime;
    /** @var array<string,mixed> */
    private array $instance;
    /** @var array<string,mixed> */
    private array $release;
    private RuntimeRecordingRunner $runner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-runtime-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->docker = $this->root . '/docker';
        copy(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/development-runtime-docker.php', $this->docker);
        chmod($this->docker, 0700);
        $this->store = new InstanceStateStore($this->root);
        $this->instance = [
            'id' => 'persistent',
            'kind' => 'persistent',
            'project' => 'baander-persistent',
            'hostname' => 'dev.baander.app',
            'docker' => DevelopmentCommandExecutor::target($this->docker, 'owned', 'daemon'),
            'network' => 'baander-persistent',
            'media' => [],
            'volumes' => [],
        ];
        $this->store->save('persistent', $this->instance);
        file_put_contents($this->store->directory('persistent') . '/env.json', '{"REDIS_PASSWORD":"secret$literal"}');
        $this->runner = new RuntimeRecordingRunner();
        $this->runtime = new ComposeRuntime($this->store, $this->runner);
        mkdir($this->root . '/source/docker/dev', 0700, true);
        copy(dirname(__DIR__, 3) . '/docker/dev/frontend.conf.template', $this->root . '/source/docker/dev/frontend.conf.template');
        $this->release = ['revision' => 'revision', 'source' => $this->root . '/source', 'layout' => ['version' => 1, 'root' => '/var/www/html']];
        foreach (['app', 'worker', 'postgres', 'redis', 'nginx', 'tool'] as $role) {
            $this->release[$role . '_image'] = 'sha256:' . $role;
        }
        $this->release = DevelopmentCommandExecutor::release($this->release, $this->instance);
    }

    protected function tearDown(): void
    {
        new DevelopmentCommandExecutor()->execute(['rm', '-rf', '--', $this->root]);
    }

    /** @return iterable<string,array{list<string>,list<list<string>>}> */
    public static function missingServices(): iterable
    {
        yield 'the log agent' => [['log-agent'], [['up', '-d', '--no-deps', '--no-recreate', 'log-agent']]];
        yield 'the database' => [['postgres'], [['up', '-d', '--wait', 'postgres', 'redis']]];
        yield 'the web server with its frontend' => [['app', 'nginx'], [
            ['up', '-d', '--no-deps', '--no-recreate', 'nginx'], ['ps', '-q', 'nginx'], ['up', '-d', '--no-deps', '--no-recreate', 'app'],
        ]];
    }

    /**
     * @param list<string> $services
     * @param list<list<string>> $expected
     */
    #[DataProvider('missingServices')]
    public function testOnlyTheServicesThatEndedStartAndNoneIsReplaced(array $services, array $expected): void
    {
        $this->instance['compose_file'] = $this->root . '/compose.json';
        file_put_contents($this->instance['compose_file'], '{"services": {}}');
        $this->runtime->startMissing([...$this->instance, 'proxy_ip' => '172.20.0.3'], $services);
        $compose = array_filter($this->runner->calls, static fn(array $call): bool => in_array('compose', $call, true));
        self::assertSame($expected, array_map(fn(array $call): array => array_slice($call, array_search($this->root . '/compose.json', $call, true) + 1), $compose) |> array_values(...));
    }

    public function testAFrontendAtAnotherAddressIsNotServedByTheRunningWebServer(): void
    {
        $this->instance['compose_file'] = $this->root . '/compose.json';
        file_put_contents($this->instance['compose_file'], '{"services": {}}');
        $this->expectException(WorkflowError::class);
        $this->expectExceptionMessage('another address');
        $this->runtime->startMissing([...$this->instance, 'proxy_ip' => '172.20.0.9'], ['nginx', 'app']);
    }

    public function testPreviewCollectorKeepsPreparedSourceAndDependenciesDuringPriorReleasePreflight(): void
    {
        $instance = array_replace($this->instance, [
            'kind' => 'preview', 'worktree' => $this->release['source'],
            'prepared_release' => ['images' => ['operator_image' => ['resolvedId' => 'sha256:fresh-collector-runtime']]],
        ]);
        $config = $this->runtime->config($instance, $this->release);
        $collector = $config['services']['log-agent'];
        self::assertSame('sha256:fresh-collector-runtime', $collector['image']);
        $home = ApplicationLayout::fromArray($this->release['layout'])->root;
        self::assertSame(['-n', '-c', '/usr/local/etc/php/roles/log-agent.ini', $home . '/bin/log-agent.php'], $collector['command']);
        self::assertNull(array_find($collector['volumes'], static fn(array $mount): bool => $mount['target'] === $home));
        self::assertNull(array_find($collector['volumes'], static fn(array $mount): bool => $mount['target'] === $home . '/vendor'));
    }

    public function testWritingSavedTopologyInstallsCollectorBeforeReadinessSelection(): void
    {
        $instance = $this->instance;
        $instance['compose_file'] = $this->store->directory($instance['id']) . '/compose.json';
        file_put_contents($instance['compose_file'], '{"services":{"app":{"image":"retained-application"}}}');
        self::assertFalse($this->runtime->running($instance));
        $instance = $this->runtime->write($instance, $this->release);
        $compose = json_decode(file_get_contents($instance['compose_file']), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('log-agent', $compose['services']);
        self::assertSame('/var/log/baander/web/' . $instance['log_boot_id'], $compose['services']['app']['environment']['BAANDER_LOG_DIR']);
        $directory = $this->store->directory($instance['id']) . '/log-credentials';
        self::assertSame(0444, fileperms($directory . '/query-token') & 0777);
        self::assertSame(0600, fileperms($directory . '/checkpoint-token') & 0777);
    }

    public function testLogAgentAdmitsOnlyOwnedDeploymentAndGatewayHostAndWebReceivesQueryCredential(): void
    {
        $config = $this->runtime->config($this->instance, $this->release);
        $agent = $config['services']['log-agent'];
        $collection = json_decode($agent['environment']['BAANDER_LOG_AGENT_CONFIG'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('daemon', $collection['expectedDaemonId']);
        self::assertSame($this->instance['project'], $collection['containerGroups'][0]['labels']['com.docker.compose.project']);
        self::assertSame($this->instance['hostname'], $collection['containerGroups'][2]['requestHost']);
        self::assertTrue($agent['volumes'][2]['read_only']);
        $web = $config['services']['app'];
        self::assertStringStartsWith('/var/log/baander/web/', $web['environment']['BAANDER_LOG_DIR']);
        self::assertContains('/run/baander-log-query/token', array_column($web['volumes'], 'target'));
        self::assertNotContains('/run/baander-log-docker.sock', array_column($web['volumes'], 'target'));
        self::assertNotContains('/run/baander-log-agent', array_column($web['volumes'], 'target'));
        self::assertArrayHasKey('logs', $config['volumes']);
        self::assertArrayHasKey('log_index', $config['volumes']);
    }

    public function testEveryMountedVolumeIsDeclaredAndTheAgentReachesDockerOnlyThroughTheProxy(): void
    {
        $preview = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->release['source']]);
        foreach ([$this->instance, $preview] as $instance) {
            $config = $this->runtime->config($instance, $this->release);
            foreach ($config['services'] as $name => $service) {
                foreach ($service['volumes'] ?? [] as $mount) {
                    if ($mount['type'] === 'volume') {
                        self::assertArrayHasKey($mount['source'], $config['volumes'], $instance['kind'] . ' ' . $name . ' mounts ' . $mount['source']);
                    }
                }
            }

            $agent = $config['services']['log-agent'];
            self::assertContains(['type' => 'volume', 'source' => 'docker_proxy', 'target' => LogCollection::PROXY_DIRECTORY, 'read_only' => true], $agent['volumes']);
            self::assertNotContains('/var/run/docker.sock', array_column($agent['volumes'], 'source'));
            self::assertSame(LogCollection::PROXY_SOCKET, json_decode($agent['environment']['BAANDER_LOG_AGENT_CONFIG'], true, flags: JSON_THROW_ON_ERROR)['dockerSocket']);
            self::assertSame(['condition' => 'service_started'], $agent['depends_on'][LogCollection::PROXY_SERVICE] ?? null);

            $proxy = $config['services'][LogCollection::PROXY_SERVICE] ?? null;
            self::assertIsArray($proxy, $instance['kind'] . ' renders the Docker proxy');
            self::assertSame($this->release['images']['nginx_image']['resolvedId'], $proxy['image']);
            self::assertSame('none', $proxy['network_mode']);
            self::assertArrayNotHasKey('networks', $proxy);
            self::assertArrayNotHasKey('ports', $proxy);
            self::assertTrue($proxy['read_only']);
            self::assertSame(['ALL'], $proxy['cap_drop']);
            self::assertArrayNotHasKey('cap_add', $proxy);
            self::assertContains('no-new-privileges:true', $proxy['security_opt']);
            self::assertArrayNotHasKey('depends_on', $proxy);
            $socket = array_find($proxy['volumes'], static fn(array $mount): bool => $mount['source'] === '/var/run/docker.sock');
            self::assertTrue($socket['read_only'] ?? false, 'the proxy alone binds the daemon socket, read-only');
            self::assertContains(['type' => 'volume', 'source' => 'docker_proxy', 'target' => LogCollection::PROXY_DIRECTORY], $proxy['volumes']);
            $configuration = array_find($proxy['volumes'], static fn(array $mount): bool => $mount['target'] === dirname(LogCollection::PROXY_CONFIGURATION));
            self::assertTrue($configuration['read_only'] ?? false, 'the proxy reads its configuration read-only');
            foreach ($config['services'] as $name => $service) {
                if ($name !== LogCollection::PROXY_SERVICE) {
                    self::assertNotContains('/var/run/docker.sock', array_column($service['volumes'] ?? [], 'source'), $name);
                }
            }
        }
    }

    public function testWriteRendersTheProxyConfigurationTheProxyReadsWithoutCapabilities(): void
    {
        $instance = $this->runtime->write($this->instance, $this->release);
        $compose = json_decode(file_get_contents($instance['compose_file']), true, flags: JSON_THROW_ON_ERROR);
        $mount = array_find(
            $compose['services'][LogCollection::PROXY_SERVICE]['volumes'],
            static fn(array $mount): bool => $mount['target'] === dirname(LogCollection::PROXY_CONFIGURATION),
        );
        $file = $mount['source'] . '/' . basename(LogCollection::PROXY_CONFIGURATION);
        self::assertSame(LogCollection::proxyConfiguration(), file_get_contents($file));
        self::assertSame(0644, fileperms($file) & 0777);
        self::assertSame(0755, fileperms($mount['source']) & 0777);
        self::assertSame(hash_file('sha256', $file), $instance['generated_inputs']['files'][$file]);
        self::assertSame(
            hash('xxh3', LogCollection::proxyConfiguration()),
            $compose['services'][LogCollection::PROXY_SERVICE]['labels']['io.baander.docker-proxy.configuration'],
            'a changed configuration changes the service, so Compose recreates the proxy',
        );
    }

    public function testComposePreservesStorageNetworkMapsAndEscapedEnvironment(): void
    {
        $config = $this->runtime->config($this->instance, $this->release);
        $postgres = $config['services']['postgres'];
        self::assertSame('/var/lib/postgresql/data/baanderdev', $postgres['environment']['PGDATA']);
        self::assertSame(['/var/lib/postgresql:rw,noexec,nosuid,size=1m,mode=0755'], $postgres['tmpfs']);
        self::assertSame('secret$$literal', $config['services']['redis']['environment']['REDIS_PASSWORD']);
        self::assertSame('{}', json_encode($config['services']['app']['networks']['private']));
        self::assertArrayNotHasKey('gateway', $config['services']['app']['networks']);
        foreach (['/var/lib', '/var/lib/postgresql'] as $target) {
            $instance = array_replace($this->instance, ['postgres_mount_target' => $target, 'pgdata' => $target . '/retained']);
            $postgres = $this->runtime->config($instance, $this->release)['services']['postgres'];
            self::assertArrayNotHasKey('tmpfs', $postgres);
            self::assertSame($target, $postgres['volumes'][0]['target']);
        }
    }

    public function testPoolerCarriesApplicationAndControlTrafficAfterItsCredentialsStep(): void
    {
        $config = $this->runtime->config($this->instance, $this->release);
        $pooler = $config['services']['pooler'];
        self::assertSame($this->release['images']['pooler_image']['resolvedId'], $pooler['image']);
        self::assertSame(['postgres' => ['condition' => 'service_healthy'], 'pooler-credentials' => ['condition' => 'service_completed_successfully'], 'log-agent' => ['condition' => 'service_started']], $pooler['depends_on']);
        self::assertSame(['database', '20', '7', '8'], [$pooler['environment']['BAANDER_POOLER_SERVER_HOST'], $pooler['environment']['BAANDER_POOLER_APPLICATION_POOL_SIZE'], $pooler['environment']['BAANDER_POOLER_WORKER_POOL_SIZE'], $pooler['environment']['BAANDER_POOLER_CONTROL_POOL_SIZE']]);
        self::assertSame([['type' => 'volume', 'source' => 'pooler_credentials', 'target' => '/etc/baander-pooler/credentials', 'read_only' => true]], $pooler['volumes']);
        $credentials = $config['services']['pooler-credentials'];
        self::assertSame(['baander-pooler-credentials'], $credentials['entrypoint']);
        self::assertSame($pooler['image'], $credentials['image']);
        self::assertSame('no', $credentials['restart']);
        self::assertSame(['type' => 'volume', 'source' => 'pooler_credentials', 'target' => '/credentials'], $credentials['volumes'][0]);
        foreach ($config['services'] as $name => $service) {
            self::assertSame(in_array($name, ['pooler', 'pooler-credentials'], true), in_array('pooler_credentials', array_column($service['volumes'] ?? [], 'source'), true), $name);
        }
        self::assertSame('baander-persistent-pooler_credentials', $config['volumes']['pooler_credentials']['name']);
        self::assertSame('postgresql://baander:baander@pooler:6432/baander?serverVersion=18&charset=utf8', $config['services']['app']['environment']['DATABASE_URL']);
        self::assertSame('postgresql://baander_control:baander@pooler:6432/baander_control?serverVersion=18&charset=utf8', $config['services']['app']['environment']['DATABASE_CONTROL_URL']);
        $worker = ComposeRuntime::workerDatabaseUrls([], $this->release);
        self::assertSame('postgresql://baander:baander@pooler:6432/baander_worker?serverVersion=18&charset=utf8', $worker['DATABASE_URL']);
        self::assertSame($config['services']['app']['environment']['DATABASE_CONTROL_URL'], $worker['DATABASE_CONTROL_URL']);
        $previous = $this->release;
        unset($previous['images']['pooler_image']);
        $config = $this->runtime->config($this->instance, $previous);
        self::assertArrayNotHasKey('pooler', $config['services']);
        self::assertSame([], ComposeRuntime::workerDatabaseUrls([], $previous));
        self::assertArrayNotHasKey('DATABASE_CONTROL_URL', $config['services']['app']['environment']);
    }

    public function testSavedNondefaultLayoutDrivesRuntimeAndFrontend(): void
    {
        $this->release['layout'] = ['version' => 1, 'root' => '/opt/baander'];
        $config = $this->runtime->config($this->instance, $this->release);
        self::assertContains('/opt/baander/var', array_column($config['services']['app']['volumes'], 'target'));
        self::assertContains('/opt/baander/config/secrets', array_column($config['services']['app']['volumes'], 'target'));
        self::assertContains('/opt/baander/public', array_column($config['services']['nginx']['volumes'], 'target'));
        $instance = $this->runtime->write($this->instance, $this->release);
        $mounts = $this->runtime->config($instance, $this->release)['services']['nginx']['volumes'];
        $configuration = array_values(array_filter($mounts, static fn(array $mount): bool => $mount['target'] === '/etc/nginx/templates/default.conf.template'))[0]['source'];
        self::assertSame('/opt/baander', $config['services']['nginx']['environment']['APP_HOME']);
        self::assertSame(str_replace('include /etc/nginx/preview.conf;', '', file_get_contents($this->release['source'] . '/docker/dev/frontend.conf.template')), file_get_contents($configuration));
    }

    public function testApplicationContainerPreservesSavedMountsAndKeepsSecretsOutOfArguments(): void
    {
        mkdir($this->root . '/media$literal');
        // The folder that the user saved for the next release is not that of this one.
        $instance = array_replace($this->instance, [
            'media' => [['source' => $this->root . '/media-of-the-next-release', 'target' => '/media/movies']],
            'volumes' => ['secrets' => 'retained-secrets'],
        ]);
        $release = $this->release;
        $release['effective']['media'] = [['source' => $this->root . '/media$literal', 'target' => '/media/movies']];
        $release['layout'] = ['version' => 1, 'root' => '/opt/baander'];
        $container = $this->runtime->applicationContainer($instance, $release, ['php', 'bin/console', 'cache:warmup']);
        self::assertContains('type=bind,src=' . $this->root . '/media$literal,dst=/media/movies,readonly', $container['arguments']);
        self::assertContains('type=volume,src=retained-secrets,dst=/opt/baander/config/secrets', $container['arguments']);
        self::assertSame('secret$literal', $container['environment']['REDIS_PASSWORD']);
        self::assertNotContains('REDIS_PASSWORD=secret$literal', $container['arguments']);
        self::assertNotContains('secret$literal', $container['arguments']);
        self::assertContains('REDIS_PASSWORD', $container['arguments']);
        self::assertSame(['/opt/baander'], array_slice($container['arguments'], array_search('--workdir', $container['arguments'], true) + 1, 1));
        self::assertSame([$release['images']['app_image']['resolvedId'], 'php', 'bin/console', 'cache:warmup'], array_slice($container['arguments'], -4));
    }

    /** A migration that comes into the worktree during the build is not one of the release that migrates. */
    public function testACommandOfAPreviewRunsTheCodeOfItsReleaseAndNotOfTheWorktree(): void
    {
        $preview = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->release['source']]);
        $command = ['php', 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'];
        $targets = static function (array $container): array {
            $line = implode(' ', $container['arguments']);
            preg_match_all('/,dst=([^, ]+)/', $line, $found);

            return $found[1];
        };
        $home = $this->release['layout']['root'];
        $container = $this->runtime->applicationContainer($preview, $this->release, $command);
        $persistent = $this->runtime->applicationContainer($this->instance, $this->release, $command);

        $served = array_column($this->runtime->config($preview, $this->release)['services']['app']['volumes'], 'target');
        self::assertContains($home, $served, 'The web server of a preview does run the worktree.');
        self::assertEqualsCanonicalizing($targets($persistent), $targets($container), 'It keeps every mount that holds state.');
        self::assertContains($home . '/config/secrets', $targets($container));
        $temporary = array_search('--tmpfs', $container['arguments'], true);
        self::assertIsInt($temporary);
        self::assertSame($home . '/var/cache', $container['arguments'][$temporary + 1]);
        self::assertNotContains('--tmpfs', $persistent['arguments']);
        self::assertSame([$this->release['images']['app_image']['resolvedId'], ...$command], array_slice($container['arguments'], -5));
    }

    public function testPersistentAndPreviewApplicationsCarryTheDevelopmentInstanceMarker(): void
    {
        $preview = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->release['source']]);
        foreach ([$this->instance, $preview] as $instance) {
            $application = $this->runtime->config($instance, $this->release)['services']['app'];
            self::assertSame('1', $application['environment']['BAANDER_DEVELOPMENT_INSTANCE'], $instance['kind']);
        }

        $setup = $this->runtime->applicationContainer($this->instance, $this->release, [
            'php', 'bin/console', 'app:dev:setup', '--origin=https://dev.baander.app', '--no-interaction',
        ]);
        self::assertSame('1', $setup['environment']['BAANDER_DEVELOPMENT_INSTANCE']);
        self::assertContains('BAANDER_DEVELOPMENT_INSTANCE', $setup['arguments']);
    }

    public function testOnlyAPreviewApplicationReachesTheDeveloperHostByName(): void
    {
        $preview = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->release['source']]);

        self::assertSame(
            ['host.docker.internal:host-gateway'],
            $this->runtime->config($preview, $this->release)['services']['app']['extra_hosts'],
        );
        self::assertArrayNotHasKey('extra_hosts', $this->runtime->config($this->instance, $this->release)['services']['app']);
    }

    public function testALoopbackPortPublishesTheWebServerOfAPreviewOnTheHostAloneAndListsItsAddress(): void
    {
        $preview = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->release['source']]);
        $published = static fn(array $config): array => array_filter(array_map(static fn(array $service): array => $service['ports'] ?? [], $config['services']));

        $closed = $this->runtime->config($preview, $this->release);
        $open = $this->runtime->config([...$preview, 'loopback_port' => 18080], $this->release);

        self::assertSame([], $published($closed));
        self::assertArrayNotHasKey('AUTH_EXTRA_ORIGINS', $closed['services']['app']['environment']);
        self::assertSame(['app' => ['127.0.0.1:18080:9501']], $published($open));
        self::assertSame('http://127.0.0.1:18080', $open['services']['app']['environment']['AUTH_EXTRA_ORIGINS']);
        self::assertSame('https://dev.baander.app', $open['services']['app']['environment']['APP_URL']);

        file_put_contents($this->store->directory('persistent') . '/env.json', '{"AUTH_EXTRA_ORIGINS":"https://lan.baander.app"}');
        self::assertSame(
            'https://lan.baander.app,http://127.0.0.1:18080',
            $this->runtime->config([...$preview, 'loopback_port' => 18080], $this->release)['services']['app']['environment']['AUTH_EXTRA_ORIGINS'],
        );
    }

    public function testWritePersistsComposeOwnershipAndInputIdentityBeforeProvisioning(): void
    {
        $instance = $this->runtime->write($this->instance, $this->release);
        $saved = $this->store->load('persistent');
        self::assertEquals($instance, $saved);
        self::assertSame($this->release['sourceDigest'], $saved['generated_inputs']['release']);
        self::assertSame(hash_file('sha256', $instance['compose_file']), $saved['generated_inputs']['files'][$instance['compose_file']]);
        $template = $this->store->directory('persistent') . '/frontend.conf.template';
        self::assertSame(hash_file('sha256', $template), $saved['generated_inputs']['files'][$template]);
        self::assertFalse(array_any($this->runner->calls, static fn(array $arguments): bool => in_array('up', $arguments, true)));
    }

    public function testNetworkOwnershipSurvivesIncompletePreviewSource(): void
    {
        mkdir($this->root . '/checkout');
        $instance = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->root . '/checkout']);
        try {
            $this->runtime->ensureNetworks($instance, $this->release);
            self::fail('Expected incomplete source refusal');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('complete Baander worktree', $error->getMessage());
            $saved = $this->store->load('persistent');
            self::assertSame('baander-persistent', $saved['network']['name']);
            self::assertArrayHasKey('name', $saved['gateway']);
            self::assertFalse(array_any($this->runner->calls, static fn(array $arguments): bool => in_array('create', $arguments, true)));
        }
    }

    public function testSeederFailureRetainsReceiptWhenIndependentCleanupFails(): void
    {
        file_put_contents($this->root . '/runtime-fail-start', '1');
        file_put_contents($this->root . '/runtime-fail-remove', '1');
        try {
            $this->runtime->prepare($this->instance, $this->release);
            self::fail('Expected failed seeder and cleanup');
        } catch (\RuntimeException $error) {
            self::assertSame(7, $error->getCode());
            self::assertStringContainsString('removal denied', $error->getMessage());
            $receipts = glob($this->store->directory('persistent') . '/runtime-seed-public.json');
            self::assertCount(1, $receipts);
            $receipt = AtomicFile::readJson($receipts[0]);
            self::assertEquals($this->instance['docker'], $receipt['target']);
            $resource = $receipt['resources'][0];
            self::assertSame(hash('sha256', $resource['name']), $resource['id']);
            unlink($this->root . '/runtime-fail-start');
            unlink($this->root . '/runtime-fail-remove');
            $report = ResourceLedger::recover($receipts[0], ProcessEnvironment::clean(), 10);
            self::assertTrue($report->successful(), $report->message());
            self::assertFileDoesNotExist($receipts[0]);
            self::assertSame([], glob($this->root . '/runtime-resource-*.json'));
        }
    }

    /** @return iterable<string,array{array<string,string>,bool}> */
    public static function accessTokenSigningModes(): iterable
    {
        yield 'default mode' => [[], true];
        yield 'rsa' => [['OAUTH_ACCESS_TOKEN_SIGNING' => 'rsa'], false];
    }

    /** @param array<string,string> $mode */
    #[DataProvider('accessTokenSigningModes')]
    public function testEachStartGivesASecretsVolumeWithoutAnAccessTokenSecretOneInTheDefaultMode(array $mode, bool $created): void
    {
        file_put_contents($this->store->directory('persistent') . '/env.json', json_encode(['REDIS_PASSWORD' => 'secret$literal'] + $mode, JSON_THROW_ON_ERROR));
        $this->runtime->prepare($this->instance, $this->release);
        $scripts = [];
        foreach ($this->runner->calls as $args) {
            if (in_array('--mount', $args, true)) {
                $scripts[$args[array_search('--mount', $args, true) + 1]] = $args[array_key_last($args)];
            }
        }
        $seed = $this->root . '/seed';
        mkdir($seed . '/oauth', 0700, true);
        file_put_contents($seed . '/oauth/private.key', 'retained private key');
        file_put_contents($seed . '/oauth/public.key', 'retained public key');
        $script = str_replace(
            [ApplicationLayout::fromArray($this->release['layout'])->path('config/secrets'), '/seed'],
            [escapeshellarg($this->root . '/image-secrets'), escapeshellarg($seed)],
            $scripts['type=volume,src=baander-persistent-secrets,dst=/seed'],
        );
        new DevelopmentCommandExecutor()->execute(['/bin/sh', '-ec', 'chown() { :; }; ' . $script]);
        self::assertSame('retained private key', file_get_contents($seed . '/oauth/private.key'));
        if (!$created) {
            self::assertFileDoesNotExist($seed . '/oauth/access-token.secret');

            return;
        }
        $secret = file_get_contents($seed . '/oauth/access-token.secret');
        self::assertIsString($secret);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\n\z/', $secret);
        self::assertSame(0600, fileperms($seed . '/oauth/access-token.secret') & 0777);
        new DevelopmentCommandExecutor()->execute(['/bin/sh', '-ec', 'chown() { :; }; ' . $script]);
        self::assertSame($secret, file_get_contents($seed . '/oauth/access-token.secret'), 'A later start keeps the secret.');
    }

    public function testStartRecordsFrontendAddressBeforeAppAndDownRetainsVolumes(): void
    {
        $instance = $this->runtime->write($this->instance, $this->release);
        $this->runtime->up($instance, $this->release);
        $config = json_decode(file_get_contents($instance['compose_file']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('172.20.0.3', $config['services']['app']['environment']['TRUSTED_PROXIES']);
        self::assertEquals($this->store->load('persistent')['generated_inputs'], $instance['generated_inputs']);
        self::assertSame(hash_file('sha256', $instance['compose_file']), $instance['generated_inputs']['files'][$instance['compose_file']]);
        $starts = array_values(array_filter($this->runner->calls, static fn(array $args): bool => in_array('up', $args, true)));
        self::assertSame(['nginx', 'app'], array_map(static fn(array $args): string => $args[array_key_last($args)], $starts));
        self::assertSame(['up', '-d', '--no-deps', LogCollection::PROXY_SERVICE, 'log-agent', 'app'], array_slice($starts[1], -6));
        $this->runtime->down($instance);
        $command = $this->runner->calls[array_key_last($this->runner->calls)];
        self::assertSame([$this->docker, '--host', 'unix:///var/run/docker.sock', 'compose'], array_slice($command, 0, 4));
        self::assertSame(['down', '--remove-orphans'], array_slice($command, -2));
        self::assertNotContains('--volumes', $command);
    }

    public function testPreviewCreatesEmptyMountpointsAndKeepsWorktreeReadOnly(): void
    {
        mkdir($this->root . '/checkout');
        $instance = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->root . '/checkout']);
        $model = $this->runtime->config($instance, $this->release);
        self::assertTrue($model['services']['app']['volumes'][0]['read_only']);
        self::assertSame($instance['worktree'], $model['services']['vite']['volumes'][0]['source']);
        $this->runtime->prepare($instance, $this->release);
        foreach (['vendor', 'var', 'storage', 'config/secrets', 'ui/web/node_modules'] as $relative) {
            self::assertDirectoryExists($instance['worktree'] . '/' . $relative);
        }
        self::assertSame(['.', '..'], scandir($instance['worktree'] . '/ui/web/node_modules'));
        $installs = array_filter($this->runner->calls, static fn(array $args): bool => in_array('install', $args, true));
        self::assertCount(1, $installs);
        self::assertContains('type=bind,src=' . $instance['worktree'] . ',dst=/var/www/html,readonly', array_values($installs)[0]);
    }

    public function testOwnedMediaVolumeIsWritableWithoutChangingImportedMedia(): void
    {
        $this->runtime->prepare($this->instance, $this->release);
        $calls = file($this->root . '/runtime-resource-calls.jsonl', FILE_IGNORE_NEW_LINES)
            |> (static fn(array $lines): array => array_map(json_decode(...), $lines));
        $mediaSeeds = array_values(array_filter($calls, static fn(array $args): bool
            => in_array('type=volume,src=baander-persistent-media,dst=/seed', $args, true)));
        self::assertCount(1, $mediaSeeds);
        self::assertSame('chown www-data:www-data /seed', $mediaSeeds[0][array_key_last($mediaSeeds[0])]);

        foreach (['bind', 'volume'] as $type) {
            file_put_contents($this->root . '/runtime-resource-calls.jsonl', '');
            $instance = array_replace($this->instance, [
                'state_mounts' => ['media' => ['type' => $type, 'source' => $this->root, 'target' => '/storage/media']],
            ]);
            $this->runtime->prepare($instance, $this->release);
            $calls = file_get_contents($this->root . '/runtime-resource-calls.jsonl');
            self::assertStringNotContainsString('src=baander-persistent-media,dst=', $calls);
        }
    }

    public function testPreviewMountpointSymlinkAndTraversalRefusedBeforeHelpers(): void
    {
        mkdir($this->root . '/checkout');
        mkdir($this->root . '/outside');
        symlink($this->root . '/outside', $this->root . '/checkout/ui');
        $instance = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->root . '/checkout']);
        try {
            $this->runtime->prepare($instance, $this->release);
            self::fail('Expected symlink refusal');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('symlink', $error->getMessage());
        }
        unlink($this->root . '/checkout/ui');
        file_put_contents(
            $this->store->directory('persistent') . '/env.json',
            '{"CONVERT_STORAGE_PATH":"/var/www/html/../outside-preview"}',
        );
        try {
            $this->runtime->prepare($instance, $this->release);
            self::fail('Expected traversal refusal');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('parent', $error->getMessage());
        }
        $createCalls = array_filter($this->runner->calls, static fn(array $args): bool => in_array('create', $args, true));
        self::assertSame([], array_values($createCalls));
        self::assertDirectoryDoesNotExist($this->root . '/outside-preview');
    }

    public function testAnUnresolvedMediaProbeOfTheSameTargetBlocksTheProbe(): void
    {
        mkdir($this->root . '/library');
        $release = $this->release;
        $release['effective']['media'] = [['source' => $this->root . '/library', 'target' => '/storage/media']];
        $receipt = $this->store->directory('persistent') . '/runtime-media-probe-' . hash('xxh128', '/storage/media') . '.json';
        AtomicFile::write($receipt, 'retained unresolved receipt');
        $this->expectExceptionMessage('must be recovered before retrying: ' . $receipt);
        $this->runtime->ensureNetworks($this->instance, $release);
    }

    public function testPreviewDaemonSourceMismatchPreventsStart(): void
    {
        mkdir($this->root . '/checkout/ui/web', 0700, true);
        file_put_contents($this->root . '/checkout/composer.lock', '{}');
        file_put_contents($this->root . '/checkout/ui/web/package.json', '{}');
        $instance = array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->root . '/checkout']);
        $this->expectExceptionMessage('Docker sees different preview source');
        $this->runtime->ensureNetworks($instance, $this->release);
    }

    public function testRefreshRemovesObsoletePublicFilesButRetainsSecretIdentity(): void
    {
        $this->runtime->prepare($this->instance, $this->release);
        $scripts = [];
        foreach ($this->runner->calls as $args) {
            if (in_array('--mount', $args, true)) {
                $scripts[$args[array_search('--mount', $args, true) + 1]] = $args[array_key_last($args)];
            }
        }
        mkdir($this->root . '/seed');
        mkdir($this->root . '/built');
        file_put_contents($this->root . '/seed/obsolete.js', 'old');
        file_put_contents($this->root . '/built/current.js', 'new');
        $script = $scripts['type=volume,src=baander-persistent-public,dst=/seed'];
        $script = str_replace(
            ['/var/www/html/public', '/seed'],
            [escapeshellarg($this->root . '/built'), escapeshellarg($this->root . '/seed')],
            $script,
        );
        new DevelopmentCommandExecutor()->execute(['/bin/sh', '-ec', 'chown() { :; }; ' . $script]);
        self::assertSame(['.', '..', 'current.js'], scandir($this->root . '/seed'));
        file_put_contents($this->root . '/seed/identity.key', 'retain');
        $script = $scripts['type=volume,src=baander-persistent-secrets,dst=/seed'];
        $script = str_replace(
            ['/var/www/html/config/secrets', '/seed'],
            [escapeshellarg($this->root . '/built'), escapeshellarg($this->root . '/seed')],
            $script,
        );
        new DevelopmentCommandExecutor()->execute(['/bin/sh', '-ec', 'chown() { :; }; ' . $script]);
        self::assertSame('retain', file_get_contents($this->root . '/seed/identity.key'));
    }
}
