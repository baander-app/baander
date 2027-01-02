<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Runtime;

use Baander\Configuration\ApplicationLayout;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\EndedContainer;
use Baander\Containers\Docker\Target;
use Baander\Containers\Resources\DisposableContainer;
use Baander\Core\EnvironmentVariable;
use Baander\Deployment\Database\Pooler;
use Baander\Deployment\Observability\LogCollection;
use Baander\DevEnvironment\Host\CapturedConnections;
use Baander\DevEnvironment\Host\Gateway;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\Paths;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessSpec;

class ComposeRuntime
{
    /** One-shot service that gives the database roles and the pooler's auth file one SCRAM verifier each. */
    private const string POOLER_CREDENTIALS = 'pooler-credentials';

    private readonly CapturedConnections $connections;

    /** The site is down without any of these. */
    public const array SITE_SERVICES = ['app', 'nginx', 'postgres', 'redis', Pooler::SERVICE];

    public function __construct(private readonly InstanceStateStore $store, private readonly CommandExecutor $runner, ?CapturedConnections $connections = null)
    {
        $this->connections = $connections ?? new CapturedConnections($runner, ProcessEnvironment::clean());
    }

    /** @param array<string,mixed> $instance
     * @return array<string,string>
     */
    public function environment(array $instance): array
    {
        $path = $this->store->directory($instance['id']) . '/env.json';
        if (is_link($path)) {
            throw new WorkflowError('Refusing symlink environment configuration.');
        }
        try {
            $content = @file_get_contents($path);
            $object = json_decode($content === false ? '' : $content, flags: JSON_THROW_ON_ERROR);
            if (!$object instanceof \stdClass) {
                throw new \UnexpectedValueException('Expected string environment mapping');
            }
            $values = [];
            foreach (get_object_vars($object) as $key => $value) {
                if (!is_string($value)) {
                    throw new \UnexpectedValueException('Expected string environment mapping');
                }
                $values[$key] = $value;
            }
            return $values;
        } catch (\Throwable $error) {
            throw new WorkflowError(
                'Configure private env.json before starting this instance.',
                previous: $error,
            );
        }
    }

    /**
     * A preview's application container bind-mounts the worktree and boots Symfony's Dotenv from it,
     * which cannot start without `.env`. Git ignores that file, so a new linked worktree has none.
     */
    public static function assertPreviewDotenv(string $worktree): void
    {
        $path = $worktree . '/.env';
        if (!is_file($path)) {
            throw new WorkflowError('This worktree has no ' . $path . ', which Git does not track; copy .env.example to .env and start the preview again.');
        }
    }

    /** @return array<string,mixed> */
    public static function bind(string $source, string $target, bool $readOnly = true): array
    {
        return [
            'type' => 'bind',
            'source' => str_replace('$', '$$', $source),
            'target' => $target,
            'read_only' => $readOnly,
            'bind' => ['create_host_path' => false],
        ];
    }

    /** @return array<string,string> */
    public static function volume(string $name, string $target): array
    {
        return [
            'type' => 'volume',
            'source' => $name,
            'target' => $target,
        ];
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @return array<string,mixed>
     */
    public function config(array $instance, array $release): array
    {
        $home = ApplicationLayout::fromArray($release['layout'])->root;
        $project = $instance['project'];
        if (!preg_match('/\A[a-z0-9][a-z0-9_-]*\z/', $project)) {
            throw new WorkflowError('Invalid Compose project name.');
        }
        $environment = $this->environment($instance);
        $origin = 'https://' . $instance['hostname'];
        $database = self::database($environment);
        $pooler = $release['images']['pooler_image']['resolvedId'] ?? null;
        $environment = array_replace($environment, self::databaseUrls($environment, $release), [
            EnvironmentVariable::APP_URL => $origin,
            EnvironmentVariable::DEFAULT_URI => $origin,
            EnvironmentVariable::APP_DOMAIN => $instance['hostname'],
            EnvironmentVariable::TRUSTED_PROXIES => $instance['proxy_ip'] ?? '',
            // Admits the development-only console commands under the persistent instance's prod kernel.
            EnvironmentVariable::BAANDER_DEVELOPMENT_INSTANCE => '1',
            EnvironmentVariable::BAANDER_LOG_DIR => LogCollection::ROOT . '/web/' . ($instance['log_boot_id'] ?? $instance['id']),
            EnvironmentVariable::BAANDER_LOG_NODES => LogCollection::nodes($project, $environment[EnvironmentVariable::BAANDER_LOG_NODES] ?? '[]'),
        ]);
        $mounts = [
            self::volume('var', $home . '/var'),
            self::volume('logs', LogCollection::ROOT),
            self::volume('secrets', $home . '/config/secrets'),
            self::volume('media', $environment[EnvironmentVariable::MEDIA_STORAGE_PATH] ?? '/storage/media'),
            self::volume('storage', $home . '/storage'),
            self::volume('conversions', $environment[EnvironmentVariable::CONVERT_STORAGE_PATH] ?? '/storage/conversions'),
            self::volume('transcode_state', $home . '/var/transcode_state'),
            self::volume('public', $home . '/public'),
        ];
        foreach ($release['effective']['media'] as $media) {
            $source = $media['source'];
            $target = $media['target'];
            if (!str_starts_with($source, '/') || !is_dir($source) || !str_starts_with($target, '/')) {
                throw new WorkflowError('Configure an existing absolute media directory and absolute container path.');
            }
            if (
                $target === $home
                || str_starts_with($target, $home . '/')
                || in_array($target, ['/', '/var/run', '/run', '/etc'], true)
            ) {
                throw new WorkflowError('Media mount overlaps application or system state.');
            }
            if ($target === ($environment[EnvironmentVariable::MEDIA_STORAGE_PATH] ?? '/storage/media')) {
                $mounts = $mounts
                    |> (static fn(array $mounts): array => array_filter(
                        $mounts,
                        static fn(array $mount): bool => $mount['target'] !== $target,
                    ))
                    |> array_values(...);
            }
            $mounts[] = self::bind($source, $target);
        }
        $services = [
            'app' => [
                'image' => $release['images']['app_image']['resolvedId'],
                'environment' => $environment,
                'volumes' => $mounts,
                'stop_grace_period' => '35s',
                'networks' => ['private' => new \stdClass()],
                'init' => true,
            ],
            'postgres' => [
                'image' => $release['images']['postgres_image']['resolvedId'],
                'environment' => [
                    'POSTGRES_USER' => $database[0],
                    'POSTGRES_PASSWORD' => $database[1],
                    'POSTGRES_DB' => $database[2],
                    'PGDATA' => $instance['pgdata'] ?? '/var/lib/postgresql/data/baanderdev',
                ],
                'volumes' => [self::volume(
                    'database',
                    $instance['postgres_mount_target'] ?? '/var/lib/postgresql/data',
                )],
                'networks' => ['private' => ['aliases' => ['database']]],
                'healthcheck' => [
                    'test' => ['CMD-SHELL', 'pg_isready -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"'],
                    'interval' => '5s',
                    'timeout' => '5s',
                    'retries' => 12,
                ],
            ],
            'redis' => [
                'image' => $release['images']['redis_image']['resolvedId'],
                'environment' => [EnvironmentVariable::REDIS_PASSWORD => $environment[EnvironmentVariable::REDIS_PASSWORD] ?? ''],
                'command' => [
                    'sh',
                    '-ec',
                    'exec redis-server --dir /data --appendonly yes --maxmemory-policy noeviction --requirepass "$$REDIS_PASSWORD"',
                ],
                'volumes' => [self::volume('redis', '/data')],
                'networks' => ['private' => new \stdClass()],
            ],
            'nginx' => [
                'image' => $release['images']['nginx_image']['resolvedId'],
                'environment' => [
                    'SERVER_NAME' => $instance['hostname'],
                    EnvironmentVariable::APP_HOME => $home,
                    'GATEWAY_ADDRESS' => $instance['gateway']['ipv4_address'] ?? '',
                ],
                'volumes' => [
                    self::bind(
                        $this->store->directory($instance['id']) . '/frontend.conf.template',
                        '/etc/nginx/templates/default.conf.template',
                    ),
                    [...self::volume('public', $home . '/public'), 'read_only' => true],
                ],
                'networks' => [
                    'private' => new \stdClass(),
                    'gateway' => ['aliases' => [$project . '-frontend']],
                ],
            ],
        ];
        if ($pooler !== null) {
            $services[Pooler::SERVICE] = [
                ...Pooler::service($pooler, Pooler::environment(Pooler::defaultPools(), $database[0], $database[2], 'database'), 'pooler_credentials', 'postgres'),
                'networks' => ['private' => new \stdClass()],
            ];
            $services[Pooler::SERVICE]['depends_on'][self::POOLER_CREDENTIALS] = ['condition' => 'service_completed_successfully'];
            $services[self::POOLER_CREDENTIALS] = [
                'image' => $pooler,
                'restart' => 'no',
                'user' => '0:0',
                'entrypoint' => ['baander-pooler-credentials'],
                'command' => ['/credentials'],
                'environment' => Pooler::credentialsEnvironment($database[0], $database[1], $database[2], 'database'),
                'volumes' => [self::volume('pooler_credentials', '/credentials')],
                'tmpfs' => [Pooler::DATA_TMPFS],
                'depends_on' => ['postgres' => ['condition' => 'service_healthy']],
                'networks' => ['private' => new \stdClass()],
            ];
        }
        $postgresTarget = rtrim($instance['postgres_mount_target'] ?? '/var/lib/postgresql/data', '/');
        if (
            $postgresTarget !== ''
            && $postgresTarget !== '/var/lib/postgresql'
            && !str_starts_with('/var/lib/postgresql', $postgresTarget . '/')
        ) {
            $services['postgres']['tmpfs'] = ['/var/lib/postgresql:rw,noexec,nosuid,size=1m,mode=0755'];
        }
        if ($instance['kind'] === 'preview') {
            $environment = array_replace(
                $environment,
                [EnvironmentVariable::BAANDER_DEV_ORIGIN => $origin, EnvironmentVariable::APP_ENV => 'dev', EnvironmentVariable::APP_DEBUG => '1'],
            );
            if (isset($instance['loopback_port'])) {
                // Past nginx, which admits only the gateway and names every request HTTPS on the preview's hostname.
                $address = '127.0.0.1:' . $instance['loopback_port'];
                $services['app']['ports'] = [$address . ':9501'];
                $environment['AUTH_EXTRA_ORIGINS'] = implode(',', array_filter([$environment['AUTH_EXTRA_ORIGINS'] ?? '', 'http://' . $address]));
            }
            $services['app']['environment'] = $environment;
            // Docker Engine on Linux does not define the name that Xdebug's client_host uses.
            $services['app']['extra_hosts'] = ['host.docker.internal:host-gateway'];
            $source = Paths::resolvedPath($instance['worktree']);
            array_unshift($mounts, self::bind($source, $home));
            $mounts[] = self::volume('vendor', $home . '/vendor');
            $services['app']['volumes'] = $mounts;
            $services['vite'] = [
                'image' => $release['images']['tool_image']['resolvedId'],
                'working_dir' => $home . '/ui/web',
                'entrypoint' => ['yarn'],
                'command' => ['dev', '--host', '0.0.0.0'],
                'environment' => [
                    EnvironmentVariable::BAANDER_DEV_ORIGIN => $origin,
                    'YARN_INSTALL_STATE_PATH' => $home . '/ui/web/node_modules/.yarn-install-state.gz',
                ],
                'volumes' => [
                    self::bind($source, $home),
                    self::volume('node_modules', $home . '/ui/web/node_modules'),
                    self::volume('public', $home . '/public'),
                ],
                'networks' => ['private' => new \stdClass()],
            ];
        }
        $defaults = [
            'var' => $home . '/var',
            'secrets' => $home . '/config/secrets',
            'media' => $environment[EnvironmentVariable::MEDIA_STORAGE_PATH] ?? '/storage/media',
            'storage' => $home . '/storage',
            'conversions' => $environment[EnvironmentVariable::CONVERT_STORAGE_PATH] ?? '/storage/conversions',
            'redis' => '/data',
            'transcode_state' => $home . '/var/transcode_state',
        ];
        foreach ($instance['state_mounts'] ?? [] as $key => $saved) {
            $service = $key === 'redis' ? 'redis' : 'app';
            $services[$service]['volumes'] = $services[$service]['volumes']
                |> (static fn(array $mounts): array => array_filter(
                    $mounts,
                    static fn(array $mount): bool => $mount['target'] !== ($defaults[$key] ?? null),
                ))
                |> array_values(...);
            $services[$service]['volumes'][] = $saved['type'] === 'bind'
                ? self::bind($saved['source'], $saved['target'], $key === 'media')
                : ($key === 'media'
                    ? [...self::volume($key, $saved['target']), 'read_only' => true]
                    : self::volume($key, $saved['target']));
        }
        $credentials = LogCollection::credentials($this->store->directory($instance['id']) . '/log-credentials');
        $services['app']['volumes'][] = self::bind($credentials['query'], LogCollection::QUERY_TOKEN);
        $groups = [
            ['labels' => ['com.docker.compose.project' => $project]],
            ['labels' => ['app.baander.worker.namespace' => $project], 'serviceLabel' => 'app.baander.worker.role'],
            ['labels' => ['com.docker.compose.project' => 'baander-development-gateway-' . $this->store->scope()], 'requestHost' => $instance['hostname']],
        ];
        $target = Target::fromArray($instance['docker']);
        // Preflight can precede preview vendor refresh, so collection uses the
        // prepared image's matching source and dependencies.
        $collectorImage = $instance['kind'] === 'preview'
            ? ($instance['prepared_release']['images']['operator_image']['resolvedId'] ?? $release['images']['operator_image']['resolvedId'])
            : $release['images']['operator_image']['resolvedId'];
        $services['log-agent'] = LogCollection::service($collectorImage, $home, $target, dirname($credentials['query']), LogCollection::configuration($project, $target, $groups));
        $services['log-agent']['networks'] = ['private' => new \stdClass()];
        foreach ($services as $name => &$service) {
            if ($name !== 'log-agent') {
                $service['depends_on']['log-agent'] = ['condition' => 'service_started'];
            }
        }
        unset($service);
        foreach ($services as &$service) {
            $service['environment'] = array_map(
                static fn(string $value): string => str_replace('$', '$$', $value),
                $service['environment'],
            );
        }
        unset($service);
        // The agent's only way to Docker; it joins no network, so web and workers cannot reach it.
        $services[LogCollection::PROXY_SERVICE] = $this->dockerProxy($instance, $release, $target);
        $services['log-agent']['depends_on'][LogCollection::PROXY_SERVICE] = ['condition' => 'service_started'];
        $volumes = [];
        foreach ([
            'database',
            'redis',
            'var',
            'secrets',
            'media',
            'storage',
            'conversions',
            'transcode_state',
            'public',
            'vendor',
            'node_modules',
            'pooler_credentials',
            'logs',
            'log_index',
            'docker_proxy',
        ] as $key) {
            $volumes[$key] = ['name' => $instance['volumes'][$key] ?? $project . '-' . $key];
            if (isset($instance['volumes'][$key])) {
                $volumes[$key]['external'] = true;
            }
        }
        return [
            'name' => $project,
            'services' => $services,
            'networks' => [
                'private' => ['name' => self::networkName($instance), 'external' => true],
                'gateway' => [
                    'external' => true,
                    'name' => $instance['gateway']['name'] ?? 'baander-development-gateway',
                ],
            ],
            'volumes' => $volumes,
        ];
    }

    /**
     * The preset's proxy, but with its configuration bound from the instance state directory:
     * `dependencies()` starts the agent and with it the proxy before `prepare()` seeds volumes,
     * while `write()` renders the file before any start. The label follows the configuration,
     * so Compose recreates a running proxy when a release changes what it admits.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @return array<string,mixed>
     */
    private function dockerProxy(array $instance, array $release, Target $target): array
    {
        $proxy = LogCollection::proxyService($release['images']['nginx_image']['resolvedId'], $target, 'docker_proxy_configuration');
        $directory = $this->proxyConfigurationDirectory($instance);
        $proxy['volumes'] = array_map(
            static fn(array $mount): array => $mount['source'] === 'docker_proxy_configuration' ? self::bind($directory, $mount['target']) : $mount,
            $proxy['volumes'],
        );
        $proxy['labels'] = ['io.baander.docker-proxy.configuration' => hash('xxh3', LogCollection::proxyConfiguration())];

        return $proxy;
    }

    /** @param array<string,mixed> $instance */
    private function proxyConfigurationDirectory(array $instance): string
    {
        return $this->store->directory($instance['id']) . '/docker-proxy';
    }

    /**
     * The proxy runs as root without capabilities, so it reads its configuration with the
     * permissions any other user has.
     *
     * @param array<string,mixed> $instance
     */
    private function writeProxyConfiguration(array $instance): string
    {
        $directory = $this->proxyConfigurationDirectory($instance);
        if (is_link($directory)) {
            throw new WorkflowError('Refusing symlink Docker proxy configuration directory.');
        }
        if ((!is_dir($directory) && !mkdir($directory, 0755)) || !chmod($directory, 0755)) {
            throw new WorkflowError('Cannot prepare the Docker proxy configuration directory.');
        }
        $path = $directory . '/' . basename(LogCollection::PROXY_CONFIGURATION);
        AtomicFile::write($path, LogCollection::proxyConfiguration(), 0644);

        return $path;
    }

    /** @param array<string,string> $environment
     * @return array{string,string,string} user, password and database
     */
    private static function database(array $environment): array
    {
        return [$environment['DB_USERNAME'] ?? 'baander', $environment['DB_PASSWORD'] ?? 'baander', $environment['DB_DATABASE'] ?? 'baander'];
    }

    /**
     * The pooler's application and control DSNs. A release recorded before the pooler existed
     * has no pooler image and keeps the saved direct DATABASE_URL.
     *
     * @param array<string,string> $environment
     * @param array<string,mixed> $release
     * @return array<string,string>
     */
    public static function databaseUrls(array $environment, array $release): array
    {
        return isset($release['images']['pooler_image']['resolvedId']) ? Pooler::urls(...self::database($environment)) : [];
    }

    /**
     * The same for the worker pair, whose DATABASE_URL names the pooler's worker alias.
     *
     * @param array<string,string> $environment
     * @param array<string,mixed> $release
     * @return array<string,string>
     */
    public static function workerDatabaseUrls(array $environment, array $release): array
    {
        $urls = self::databaseUrls($environment, $release);

        return $urls === [] ? [] : array_replace($urls, [EnvironmentVariable::DATABASE_URL => Pooler::workerUrl(...self::database($environment))]);
    }

    /** Whether the instance's generated Compose model runs the pooler.
     * @param array<string,mixed> $instance
     */
    public static function hasPooler(array $instance): bool
    {
        return self::hasService($instance, Pooler::SERVICE);
    }

    /**
     * The seed step that gives the secrets volume an access token secret when it has none. In the
     * default HMAC mode access tokens are tagged with this secret, which an instance created
     * before that mode lacks; in RSA mode the step is empty.
     *
     * @param array<string,mixed> $model
     */
    private static function accessTokenSecretSeed(array $model): string
    {
        return ($model['services']['app']['environment'][EnvironmentVariable::OAUTH_ACCESS_TOKEN_SIGNING] ?? 'hmac') === 'rsa' ? ''
            : 'if [ ! -e /seed/oauth/access-token.secret ] && [ ! -L /seed/oauth/access-token.secret ]; then '
            . '(umask 077; mkdir -p /seed/oauth; openssl rand -hex 32 > /seed/oauth/access-token.secret); fi; ';
    }

    /** @param array<string,mixed> $instance */
    private static function hasService(array $instance, string $service): bool
    {
        $content = is_string($instance['compose_file'] ?? null) ? @file_get_contents($instance['compose_file']) : false;
        $compose = $content === false ? null : json_decode($content, true);

        return isset($compose['services'][$service]);
    }

    /** @param array<string,mixed> $instance */
    public static function networkName(array $instance): string
    {
        $network = $instance['network'] ?? $instance['project'] . '-private';
        return is_array($network) ? $network['name'] : $network;
    }

    /**
     * A container for one command of the application, with the code of the release's image. In a
     * preview's web server the worktree lies over that code, and it can have changed since the build:
     * a migration that came in meanwhile would be applied without the release knowing it. What a
     * kernel compiled for the worktree stays out of it as well.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @param list<string> $command
     * @return array{arguments:list<string>,environment:array<string,string>}
     */
    public function applicationContainer(array $instance, array $release, array $command): array
    {
        $model = $this->config($instance, $release);
        $application = $model['services']['app'];
        $home = ApplicationLayout::fromArray($release['layout'])->root;
        $arguments = ['--init', '--network', self::networkName($instance), '--workdir', $home];
        $worktree = [];
        if ($instance['kind'] === 'preview') {
            $worktree = [$home, $home . '/vendor'];
            array_push($arguments, '--tmpfs', $home . '/var/cache');
        }
        foreach ($application['volumes'] as $mount) {
            if (in_array($mount['target'], $worktree, true)) {
                continue;
            }
            $source = $mount['type'] === 'volume' ? $model['volumes'][$mount['source']]['name'] : str_replace('$$', '$', $mount['source']);
            $arguments[] = '--mount';
            $arguments[] = 'type=' . $mount['type'] . ',src=' . $source . ',dst=' . $mount['target'] . (($mount['read_only'] ?? false) ? ',readonly' : '');
        }
        $environment = [];
        foreach ($application['environment'] as $key => $value) {
            $environment[$key] = str_replace('$$', '$', $value);
            $arguments[] = '--env';
            $arguments[] = $key;
        }
        return ['arguments' => [...$arguments, $release['images']['app_image']['resolvedId'], ...$command], 'environment' => $environment];
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @return array<string,mixed>
     */
    public function ensureNetworks(array $instance, array $release): array
    {
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        $network = Gateway::ownedNetwork($docker, self::networkName($instance), $instance['id']);
        $instance['network'] = $network;
        $this->store->save($instance['id'], $instance);
        $gateway = new Gateway($this->store, $this->runner, $this->connections)->configure($instance, $release);
        $instance['gateway'] = $gateway;
        $this->store->save($instance['id'], $instance);
        if ($instance['kind'] === 'preview') {
            $source = Paths::resolvedPath($instance['worktree']);
            $expected = [];
            foreach (['composer.lock', 'ui/web/package.json'] as $name) {
                $hash = @hash_file('sha256', $source . '/' . $name);
                if ($hash === false) {
                    throw new WorkflowError('Preview source must be a complete Baander worktree.');
                }
                $expected[] = $hash;
            }
            try {
                $result = DisposableContainer::run($docker, $this->store->directory($instance['id']) . '/runtime-source-probe.json', [
                    '--network',
                    'none',
                    '--entrypoint',
                    '/bin/sh',
                    '--mount',
                    'type=bind,src=' . $source . ',dst=/probe,readonly',
                    $release['images']['app_image']['resolvedId'],
                    '-ec',
                    'sha256sum /probe/composer.lock /probe/ui/web/package.json',
                ], $this->connections->environment(), $release['effective']['budgets']['cleanup'] ?? 120);
            } catch (\RuntimeException $error) {
                throw new WorkflowError(
                    'Preview checkout is unavailable to the selected Docker daemon; check daemon path sharing, Unix permissions and SELinux read labels. ' . $error->getMessage(),
                    previous: $error,
                );
            }
            $actual = $result->stdout
                |> trim(...)
                |> (static fn(string $output): array => explode("\n", $output))
                |> (static fn(array $lines): array => array_filter(
                    $lines,
                    static fn(string $line): bool => trim($line) !== '',
                ))
                |> array_values(...)
                |> (static fn(array $lines): array => array_map(
                    static fn(string $line): string => preg_split('/\s+/', trim($line))[0],
                    $lines,
                ));
            if ($actual !== $expected) {
                throw new WorkflowError('Docker sees different preview source at this path; check daemon path sharing, Unix permissions and SELinux read labels.');
            }
        }
        foreach ($release['effective']['media'] as $media) {
            $source = $media['source'];
            if (!str_starts_with($source, '/') || !is_dir($source)) {
                throw new WorkflowError('Configure an existing absolute media directory.');
            }
            DisposableContainer::run($docker, $this->store->directory($instance['id']) . '/runtime-media-probe-' . hash('xxh128', $media['target']) . '.json', [
                '--network',
                'none',
                '--entrypoint',
                '/bin/sh',
                '--mount',
                'type=bind,src=' . $source . ',dst=/probe,readonly',
                $release['images']['app_image']['resolvedId'],
                '-ec',
                'test -d /probe && test -r /probe && test -x /probe',
            ], $this->connections->environment(), $release['effective']['budgets']['cleanup'] ?? 120);
        }
        return $instance;
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @return array<string,mixed>
     */
    public function write(array $instance, array $release): array
    {
        $instance = $this->ensureNetworks($instance, $release);
        $directory = $this->store->directory($instance['id']);
        PrivateDirectory::prepare($directory);
        $content = file_get_contents($release['source'] . '/docker/dev/frontend.conf.template');
        if ($content === false) {
            throw new WorkflowError('Cannot read frontend configuration template.');
        }
        $preview = $instance['kind'] === 'preview' ? 'location /@ { proxy_pass $vite_backend; }
    location /src/ { proxy_pass $vite_backend; }
    location /node_modules/ { proxy_pass $vite_backend; }
    location /__vite_hmr { proxy_pass $vite_backend; }' : '';
        AtomicFile::write(
            $directory . '/frontend.conf.template',
            str_replace('include /etc/nginx/preview.conf;', $preview, $content),
        );
        $proxyConfiguration = $this->writeProxyConfiguration($instance);
        $instance['log_boot_id'] = random_bytes(16) |> bin2hex(...);
        AtomicFile::writeJson($directory . '/compose.json', $this->config($instance, $release));
        $files = [];
        foreach ([$directory . '/compose.json', $directory . '/frontend.conf.template', $proxyConfiguration] as $path) {
            $digest = hash_file('sha256', $path);
            if ($digest === false) {
                throw new WorkflowError('Cannot identify generated runtime input: ' . $path);
            }
            $files[$path] = $digest;
        }
        $instance['compose_file'] = $directory . '/compose.json';
        $instance['generated_inputs'] = ['release' => $release['sourceDigest'], 'files' => $files];
        $this->store->save($instance['id'], $instance);
        return $instance;
    }

    /** @param array<string,mixed> $instance */
    public function running(array $instance): bool
    {
        return $this->missing($instance) === [];
    }

    /**
     * The services that should run and do not, each with how its container ended.
     *
     * @param array<string,mixed> $instance
     * @return array<string,string>|null null for a Compose file from before the services of today, which needs an activation
     */
    public function missing(array $instance): ?array
    {
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        if (!self::hasService($instance, 'log-agent') || !self::hasService($instance, LogCollection::PROXY_SERVICE)) {
            return null;
        }
        $services = ['app', 'nginx', 'postgres', 'redis', 'log-agent', LogCollection::PROXY_SERVICE];
        if (self::hasPooler($instance)) {
            $services[] = Pooler::SERVICE;
        }
        if ($instance['kind'] === 'preview') {
            $services[] = 'vite';
        }
        sort($services);
        $identifiers = preg_split(
            '/\s+/',
            ($docker->compose($instance['project'], $instance['compose_file'], ['ps', '--all', '--quiet', ...$services])->stdout
                |> trim(...)),
            flags: PREG_SPLIT_NO_EMPTY,
        ) ?: [];
        if ($identifiers === []) {
            return array_fill_keys($services, EndedContainer::describe(null));
        }
        $containers = ($docker->run(['inspect', ...$identifiers])->stdout
            |> (static fn(string $output): mixed => json_decode($output, true, flags: JSON_THROW_ON_ERROR)));
        $observed = $missing = [];
        foreach ($containers as $container) {
            $labels = $container['Config']['Labels'];
            $service = $labels['com.docker.compose.service'] ?? null;
            if (
                ($labels['com.docker.compose.project'] ?? null) !== $instance['project']
                || !in_array($service, $services, true)
                || in_array($service, $observed, true)
            ) {
                throw new WorkflowError('Runtime observation does not identify the owned service set.');
            }
            $observed[] = $service;
            $state = $container['State']['Running'];
            if (!is_bool($state)) {
                throw new WorkflowError('Runtime container state was not confirmed.');
            }
            if (!$state) {
                $missing[$service] = EndedContainer::describe($container);
            }
        }
        $missing += array_fill_keys(array_diff($services, $observed), EndedContainer::describe(null));
        ksort($missing);
        return $missing;
    }

    /**
     * Starts services that ended, on the files that the release's code wrote, and leaves every
     * other one as it is. nginx has to come back at the address that the web server trusts.
     *
     * @param array<string,mixed> $instance
     * @param list<string> $services
     */
    public function startMissing(array $instance, array $services): void
    {
        if (array_intersect($services, ['postgres', 'redis', Pooler::SERVICE]) !== []) {
            $this->dependencies($instance);
        }
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        // In the order of a start; the log agent needs its proxy.
        foreach ([LogCollection::PROXY_SERVICE, 'log-agent', 'nginx', 'app'] as $service) {
            if (!in_array($service, $services, true)) {
                continue;
            }
            $docker->compose($instance['project'], $instance['compose_file'], ['up', '-d', '--no-deps', '--no-recreate', $service]);
            if ($service === 'nginx' && $this->proxyAddress($docker, $instance) !== ($instance['proxy_ip'] ?? null)) {
                throw new WorkflowError('The frontend came back at another address, which the running web server does not trust.');
            }
        }
    }

    /** @param array<string,mixed> $instance */
    private function proxyAddress(Client $docker, array $instance): string
    {
        $identifier = trim($docker->compose($instance['project'], $instance['compose_file'], ['ps', '-q', 'nginx'])->stdout);
        if ($identifier === '') {
            throw new WorkflowError('Frontend did not start; inspect this instance logs.');
        }
        $networks = ($docker->run(['inspect', '--format', '{{json .NetworkSettings.Networks}}', $identifier])->stdout
            |> (static fn(string $output): mixed => json_decode($output, true, flags: JSON_THROW_ON_ERROR)));
        return $networks[self::networkName($instance)]['IPAddress'];
    }

    /** @param array<string,mixed> $instance */
    public function dependencies(array $instance): void
    {
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        // Compose treats the network as external, and a prune deletes it while the instance is stopped.
        Gateway::ownedNetwork($docker, self::networkName($instance), $instance['id']);
        $docker->compose($instance['project'], $instance['compose_file'], ['up', '-d', '--wait', 'postgres', 'redis']);
        if (self::hasPooler($instance)) {
            // Compose runs the credentials step to completion before the pooler starts.
            $docker->compose($instance['project'], $instance['compose_file'], ['up', '-d', '--wait', Pooler::SERVICE]);
        }
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    public function prepare(array $instance, array $release): void
    {
        $home = ApplicationLayout::fromArray($release['layout'])->root;
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        $model = $this->config($instance, $release);
        if ($instance['kind'] === 'preview') {
            $root = realpath($instance['worktree']);
            if ($root === false) {
                throw new WorkflowError('Preview source must be a complete Baander worktree.');
            }
            $targets = [];
            foreach ($model['services'] as $service) {
                foreach ($service['volumes'] ?? [] as $mount) {
                    if (
                        $mount['type'] === 'volume'
                        && ($mount['target'] === $home || str_starts_with($mount['target'], $home . '/'))
                    ) {
                        $target = substr($mount['target'], strlen($home . '/'));
                        if (in_array('..', explode('/', $target), true)) {
                            throw new WorkflowError('Preview volume mountpoints must not contain parent segments.');
                        }
                        $current = $root;
                        foreach (explode('/', $target) as $part) {
                            $current .= '/' . $part;
                            if (is_link($current)) {
                                throw new WorkflowError('Preview volume mountpoint contains a symlink; use checkout directories.');
                            }
                        }
                        if (file_exists($root . '/' . $target) && !is_dir($root . '/' . $target)) {
                            throw new WorkflowError('Preview volume mountpoint is not a directory.');
                        }
                        $targets[$target] = true;
                    }
                }
            }
            foreach (array_keys($targets) as $target) {
                if (!is_dir($root . '/' . $target) && !mkdir($root . '/' . $target, 0777, true)) {
                    throw new WorkflowError('Cannot create preview volume mountpoint.');
                }
            }
        }
        $destinations = [
            'public' => $home . '/public',
            'logs' => LogCollection::ROOT,
            'var' => $home . '/var',
            'storage' => $home . '/storage',
            'conversions' => '/storage/conversions',
            'transcode_state' => $home . '/var/transcode_state',
            'secrets' => $home . '/config/secrets',
        ];
        if ($instance['kind'] === 'preview') {
            $destinations['vendor'] = $home . '/vendor';
        }
        foreach ($model['services']['app']['volumes'] as $mount) {
            if ($mount['type'] === 'volume' && $mount['source'] === 'media'
                && !($mount['read_only'] ?? false) && !($model['volumes']['media']['external'] ?? false)) {
                $destinations['media'] = $mount['target'];
            }
        }
        foreach ($destinations as $key => $source) {
            $name = $model['volumes'][$key]['name'];
            $script = match ($key) {
                'public', 'vendor' => 'find /seed -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +; cp -a ' . $source . '/. /seed/; ',
                'secrets' => 'if [ -z "$(ls -A /seed)" ] && [ -d ' . $source . ' ]; then cp -a ' . $source . '/. /seed/; fi; '
                    . self::accessTokenSecretSeed($model),
                'var' => 'rm -rf /seed/cache; mkdir -p /seed/cache /seed/log; ',
                default => '',
            };
            $script .= 'chown '
                . (in_array($key, ['public', 'vendor', 'var', 'secrets'], true) ? '-R ' : '')
                . 'www-data:www-data /seed';
            DisposableContainer::run($docker, $this->store->directory($instance['id']) . '/runtime-seed-' . $key . '.json', [
                '--network',
                'none',
                '--user',
                '0:0',
                '--entrypoint',
                '/bin/sh',
                '--mount',
                'type=volume,src=' . $name . ',dst=/seed',
                $release['images']['app_image']['resolvedId'],
                '-ec',
                $script,
            ], $this->connections->environment(), $release['effective']['budgets']['cleanup'] ?? 120);
        }
        if ($instance['kind'] === 'preview') {
            $source = Paths::resolvedPath($instance['worktree']);
            $modules = $model['volumes']['node_modules']['name'];
            DisposableContainer::run($docker, $this->store->directory($instance['id']) . '/runtime-yarn.json', [
                '--entrypoint',
                'yarn',
                '--workdir',
                $home . '/ui/web',
                '--mount',
                'type=bind,src=' . $source . ',dst=' . $home . ',readonly',
                '--mount',
                'type=volume,src=' . $modules . ',dst=' . $home . '/ui/web/node_modules',
                '--env',
                'YARN_ENABLE_IMMUTABLE_INSTALLS=true',
                '--env',
                'YARN_INSTALL_STATE_PATH=' . $home . '/ui/web/node_modules/.yarn-install-state.gz',
                '--env',
                'YARN_CACHE_FOLDER=' . $home . '/ui/web/node_modules/.yarn-cache',
                $release['images']['tool_image']['resolvedId'],
                'install',
                '--immutable',
            ], $this->connections->environment(), $release['effective']['budgets']['cleanup'] ?? 120, timeout: 900);
        }
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    public function up(array &$instance, array $release): void
    {
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        $this->prepare($instance, $release);
        $docker->compose($instance['project'], $instance['compose_file'], ['up', '-d', '--no-deps', 'nginx']);
        $instance = $this->write(array_replace($instance, ['proxy_ip' => $this->proxyAddress($docker, $instance)]), $release);
        $docker->compose(
            $instance['project'],
            $instance['compose_file'],
            ['up', '-d', '--no-deps', LogCollection::PROXY_SERVICE, 'log-agent', 'app', ...($instance['kind'] === 'preview' ? ['vite'] : [])],
        );
    }

    /** @param array<string,mixed> $instance */
    public function down(array $instance, bool $volumes = false): void
    {
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        $docker->compose($instance['project'], $instance['compose_file'], ['down', ...($volumes ? ['--volumes'] : []), '--remove-orphans']);
    }

    /**
     * Removes every Docker volume whose name carries the instance's project prefix, which is
     * how the Compose model names its volumes and how the worker lifecycle names a boot's IPC
     * store, including the copies an adoption transferred. Media bind mounts are no volumes,
     * and another instance's volumes and the original volumes an adoption copied from carry
     * other names, so they stay.
     *
     * @param array<string,mixed> $instance
     */
    public function removeVolumes(array $instance): void
    {
        $project = $instance['project'] ?? null;
        if ($project !== $this->store->project($instance['id'])) {
            throw new WorkflowError('Saved Compose project does not belong to this instance; no volume was removed.');
        }
        $prefix = $project . '-';
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        foreach (self::volumes($docker, $prefix) as $name) {
            $docker->run(['volume', 'rm', '--', $name]);
        }
        $remaining = self::volumes($docker, $prefix);
        if ($remaining !== []) {
            throw new WorkflowError('Volumes of this instance remain after their removal: ' . implode(', ', $remaining));
        }
    }

    /**
     * Deletes the instance's private network, which the Compose model declares external.
     * A network under that name whose owner label names another instance stays and stops
     * the removal.
     *
     * @param array<string,mixed> $instance
     */
    public function removeNetwork(array $instance): void
    {
        $name = self::networkName($instance);
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        $result = $docker->run(['network', 'inspect', '--', $name], check: false);
        if ($result->exitCode !== 0) {
            if ($result->exitCode === 1 && trim($result->stderr) === 'Error response from daemon: network ' . $name . ' not found') {
                return;
            }
            throw new WorkflowError('Cannot inspect the private network of this instance: ' . trim($result->stderr));
        }
        $owner = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR)[0]['Labels']['app.baander.development.owner'] ?? null;
        if ($owner !== $instance['id']) {
            throw new WorkflowError('Network ' . $name . ' is not owned by this instance; it was kept.');
        }
        $docker->run(['network', 'rm', '--', $name]);
    }

    /** @return list<string> */
    private static function volumes(Client $docker, string $prefix): array
    {
        return ($docker->run(['volume', 'ls', '--quiet'])->stdout
            |> trim(...)
            |> (static fn(string $listing): array => $listing === '' ? [] : explode("\n", $listing))
            |> (static fn(array $names): array => array_values(array_filter(
                $names,
                static fn(string $name): bool => str_starts_with($name, $prefix),
            ))));
    }

    /** @param array<string,mixed> $instance
     * @return array{url:string,web_ready:bool}
     */
    public function ready(array $instance): array
    {
        $origin = 'https://' . $instance['hostname'];
        if ($this->runner->run(new ProcessSpec(['curl', '--fail', '--silent', '--show-error', '--max-time', '15', $origin . '/ready'], processGroup: true), new CompletionPolicy(null))->exitCode !== 0) {
            throw new WorkflowError($origin . ' is not ready; inspect instance logs, DNS and certificate trust.');
        }
        return ['url' => $origin, 'web_ready' => true];
    }
}
