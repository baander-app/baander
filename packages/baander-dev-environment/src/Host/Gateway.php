<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Host;

use Baander\Containers\Docker\Client;
use Baander\Containers\Resources\DisposableContainer;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Deployment\Presets\EdgeSubnet;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\FileLock;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;

final class Gateway
{
    /**
     * OpenSSL 3.5's default group list with X25519MLKEM768 required ("?" dropped) and alone in the
     * first tuple: nginx refuses the configuration on a library without the hybrid group, and picks
     * it whenever a client offers it, also behind X25519. A client without it gets a classical group.
     */
    private const string KEY_EXCHANGE_GROUPS = '*X25519MLKEM768/?*X25519:?secp256r1/?X448:?secp384r1:?secp521r1/?ffdhe2048:?ffdhe3072';

    public readonly string $directory;
    public readonly string $configuration;

    private readonly CapturedConnections $connections;

    public function __construct(private readonly InstanceStateStore $store, CommandExecutor $runner, ?CapturedConnections $connections = null)
    {
        $this->connections = $connections ?? new CapturedConnections($runner, ProcessEnvironment::clean());
        $this->directory = $store->root . '/gateway';
        $this->configuration = $this->directory . '/conf.d/routes.conf';
    }

    public function lock(): FileLock
    {
        PrivateDirectory::prepare($this->directory);
        return FileLock::acquire($this->directory . '/operation.lock', false);
    }

    /** @return array<string,mixed> */
    public static function ownedNetwork(Client $docker, string $name, string $owner, bool $internal = false): array
    {
        return ['name' => $name, 'subnet' => self::ipv4Pool(self::inspectOwned($docker, $name, $owner, $internal))['Subnet']];
    }

    /** @return array<string,mixed> the network, created first when it does not exist */
    private static function inspectOwned(Client $docker, string $name, string $owner, bool $internal = false): array
    {
        $result = $docker->run(['network', 'inspect', $name], check: false);
        if ($result->exitCode !== 0) {
            $docker->run(self::creation($name, $owner, ...($internal ? ['--internal'] : [])));
            $result = $docker->run(['network', 'inspect', $name]);
        }
        return self::owned($result->stdout, $owner);
    }

    /** @return list<string> */
    private static function creation(string $name, string $owner, string ...$options): array
    {
        return ['network', 'create', '--label', 'app.baander.development.owner=' . $owner, ...$options, $name];
    }

    /** @return array<string,mixed> the network `docker network inspect` printed, when its owner label names the owner */
    private static function owned(string $inspection, string $owner): array
    {
        try {
            $network = json_decode($inspection, true, flags: JSON_THROW_ON_ERROR)[0] ?? null;
        } catch (\JsonException $error) {
            throw new WorkflowError('Cannot verify owned Docker network inventory.', previous: $error);
        }
        if (!is_array($network) || ($network['Labels']['app.baander.development.owner'] ?? null) !== $owner) {
            throw new WorkflowError('Network is not owned by this workflow; select a different network name.');
        }
        return $network;
    }

    /**
     * @param array<string,mixed> $network
     * @return array{Subnet:string,Gateway?:string,IPRange?:string} the IPv4 pool, which a dual-stack network may list after its IPv6 pool
     */
    private static function ipv4Pool(array $network): array
    {
        $pools = $network['IPAM']['Config'] ?? null;
        $pool = is_array($pools) ? array_find($pools, static fn(mixed $entry): bool => is_array($entry) && is_string($entry['Subnet'] ?? null)
            && filter_var(explode('/', $entry['Subnet'])[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) : null;
        return $pool ?? throw new WorkflowError('Cannot verify owned Docker network inventory.');
    }

    /**
     * Whether the pool keeps the gateway's address out of Docker's dynamic range: the bridge holds the subnet's
     * first host address, the gateway its second, and Docker assigns every other container an address from the
     * upper half, so a container that starts before the gateway cannot take the gateway's address.
     *
     * @param array{Subnet:string,Gateway?:string,IPRange?:string} $pool
     */
    private static function reserves(array $pool, EdgeSubnet $edge): bool
    {
        return ($pool['Gateway'] ?? null) === $edge->bridgeAddress && ($pool['IPRange'] ?? null) === $edge->dynamicRange;
    }

    /**
     * Every container on the gateway network, running or stopped. Recreating the network detaches them, so each
     * must be this state root's gateway or one of its instances' frontends, which the recreate reattaches.
     *
     * @return list<array{name:string,gateway:bool,running:bool,aliases:list<string>}>
     */
    private function attachedTo(Client $docker, string $network, string $project): array
    {
        $ids = $docker->run(['ps', '--all', '--no-trunc', '--filter', 'network=' . $network, '--format', '{{.ID}}'])->stdout
            |> (static fn(string $listing): array => preg_split('/\s+/', $listing, flags: PREG_SPLIT_NO_EMPTY) ?: []);
        if ($ids === []) {
            return [];
        }
        try {
            $containers = json_decode($docker->run(['container', 'inspect', ...$ids])->stdout, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new WorkflowError('Cannot verify the containers on the gateway network.', previous: $error);
        }
        $frontend = '/\Abaander-(?:persistent|preview-[0-9a-f]{16})-' . preg_quote($this->store->scope(), '/') . '\z/';
        $attached = [];
        foreach (is_array($containers) ? $containers : [] as $container) {
            $name = ltrim((string) ($container['Name'] ?? ''), '/');
            $labels = $container['Config']['Labels'] ?? [];
            $composeProject = (string) ($labels['com.docker.compose.project'] ?? '');
            $service = $labels['com.docker.compose.service'] ?? null;
            $gateway = $composeProject === $project && $service === 'gateway';
            if (!$gateway && ($service !== 'nginx' || preg_match($frontend, $composeProject) !== 1)) {
                throw new WorkflowError(sprintf(
                    'Gateway network %s must be recreated to reserve the gateway address, but container %s on it is neither this gateway nor an instance frontend; disconnect it and run again.',
                    $network,
                    $name,
                ));
            }
            $aliases = $container['NetworkSettings']['Networks'][$network]['Aliases'] ?? [];
            $attached[] = [
                'name' => $name,
                'gateway' => $gateway,
                'running' => ($container['State']['Running'] ?? false) === true,
                'aliases' => array_values(array_filter(is_array($aliases) ? $aliases : [], is_string(...))),
            ];
        }
        return $attached;
    }

    /** @return list<string> the `network create` options that give the gateway network its subnet and reserved range */
    private static function reservation(EdgeSubnet $edge): array
    {
        return ['--subnet', $edge->subnet, '--gateway', $edge->bridgeAddress, '--ip-range', $edge->dynamicRange];
    }

    /** Whether `docker container inspect` lists the container on the network. */
    private static function joined(Client $docker, string $network, string $name): bool
    {
        try {
            $container = json_decode($docker->run(['container', 'inspect', $name])->stdout, true, flags: JSON_THROW_ON_ERROR)[0] ?? null;
        } catch (\JsonException $error) {
            throw new WorkflowError('Cannot verify the containers on the gateway network.', previous: $error);
        }
        return is_array($container) && isset($container['NetworkSettings']['Networks'][$network]);
    }

    /**
     * Recreates the gateway network with its subnet and the reserved range, since Docker cannot change an
     * existing network's address pool and refuses to remove one with running endpoints. The gateway project goes
     * down, which leaves its bind mounts and every volume alone, and each frontend is disconnected. A failing step
     * ends the forward steps and the restoring ones still run. When `network rm` ran and the network is gone, it is
     * created again with the reserved range. The gateway restarts next, so it holds its address before a frontend
     * rejoins a network that may still lack the range, and each frontend rejoins with its aliases. A frontend whose
     * disconnect did not return rejoins only when the daemon lists it off the network: a cancelled disconnect may
     * have taken effect, and one that never ran left the frontend attached.
     *
     * The restoring steps run on an executor of their own, bounded by the cleanup budget and ignoring
     * cancellation: the workflow's executor refuses every command once a signal has arrived or its deadline has
     * passed, which is what ends the forward steps after an interrupt or a lapsed budget.
     *
     * @param list<array{name:string,gateway:bool,running:bool,aliases:list<string>}> $attached
     */
    private function reserve(
        Client $docker,
        string $network,
        string $owner,
        EdgeSubnet $edge,
        array $attached,
        string $project,
        float $cleanupSeconds,
    ): void {
        $file = $this->directory . '/compose.json';
        $gateway = array_find($attached, static fn(array $container): bool => $container['gateway']);
        $frontends = array_filter($attached, static fn(array $container): bool => !$container['gateway']);
        $detached = [];
        $removing = false;
        $failure = null;
        try {
            if ($gateway !== null) {
                $docker->compose($project, $file, ['down']);
            }
            foreach ($frontends as $container) {
                $docker->run(['network', 'disconnect', $network, $container['name']]);
                $detached[] = $container['name'];
            }
            $removing = true;
            $docker->run(['network', 'rm', $network]);
            $docker->run(self::creation($network, $owner, ...self::reservation($edge)));
            $recreated = self::owned($docker->run(['network', 'inspect', $network])->stdout, $owner) |> self::ipv4Pool(...);
            if (!self::reserves($recreated, $edge)) {
                throw new WorkflowError('Docker did not reserve the gateway address on the recreated network.');
            }
        } catch (WorkflowError|CommandFailure $error) {
            $failure = $error;
        }
        $consequences = [];
        $stranded = [];
        $cleanup = new EngineExecutor(ExecutionContext::bounded($cleanupSeconds, $this->connections->environment(), ignoreCancellation: true));
        try {
            $restoring = new Client($cleanup, $docker->target, $this->connections->environment());
            $missing = false;
            if ($removing) {
                try {
                    $missing = $restoring->run(['network', 'inspect', $network], check: false)->exitCode !== 0;
                } catch (WorkflowError|CommandFailure $error) {
                    $failure ??= $error;
                }
            }
            if ($missing) {
                try {
                    $restoring->run(self::creation($network, $owner, ...self::reservation($edge)));
                } catch (WorkflowError|CommandFailure $error) {
                    $failure ??= $error;
                    $consequences[] = 'The network no longer exists.';
                }
            }
            if ($gateway['running'] ?? false) {
                try {
                    $restoring->compose($project, $file, ['up', '-d', '--wait']);
                } catch (WorkflowError|CommandFailure $error) {
                    $failure ??= $error;
                    $consequences[] = 'The gateway container ' . $gateway['name'] . ' did not restart.';
                }
            }
            foreach ($frontends as $container) {
                $aliases = array_merge(...array_map(static fn(string $alias): array => ['--alias', $alias], $container['aliases']));
                try {
                    if (!in_array($container['name'], $detached, true) && self::joined($restoring, $network, $container['name'])) {
                        continue;
                    }
                    $restoring->run(['network', 'connect', ...$aliases, $network, $container['name']]);
                } catch (WorkflowError|CommandFailure $error) {
                    $failure ??= $error;
                    $stranded[] = $container['name'];
                }
            }
        } finally {
            $cleanup->close();
        }
        if ($failure === null) {
            return;
        }
        if ($stranded !== []) {
            $consequences[] = 'Left detached from it: ' . implode(', ', $stranded) . '.';
        }
        $stderr = $failure instanceof CommandFailure ? trim($failure->result->stderr ?? '') : '';
        throw new WorkflowError(
            'Recreating gateway network ' . $network . ' failed: ' . rtrim($stderr === '' ? $failure->getMessage() : $stderr, '. ') . '. ' . implode(' ', $consequences),
            previous: $failure,
        );
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @return array<string,mixed>
     */
    public function configure(array $instance, array $release): array
    {
        $lock = $this->lock();
        try {
            $docker = $this->connections->client($instance['docker']);
            $docker->validateIdentity();
            $saved = $this->directory . '/state.json';
            $image = $release['images']['nginx_image']['resolvedId'];
            if (file_exists($saved)) {
                $record = AtomicFile::readJson($saved);
                if (!CapturedConnections::sameTarget($record['docker'], $instance['docker'])) {
                    throw new WorkflowError('The shared gateway belongs to another Docker target.');
                }
                // The recorded image can be orphaned when its floating tag is pulled newer
                // by another release; keep it only while the daemon still resolves it.
                $recorded = $record['nginx_image'];
                if ($docker->run(['image', 'inspect', '--format', '{{.Id}}', $recorded], check: false)->exitCode === 0) {
                    $image = $recorded;
                }
            }
            $network = 'baander-development-gateway-' . $this->store->scope();
            $owner = 'gateway-' . $this->store->scope();
            $project = 'baander-development-gateway-' . $this->store->scope();
            $pool = self::ipv4Pool(self::inspectOwned($docker, $network, $owner));
            $edge = EdgeSubnet::of($pool['Subnet'], bits: 32) ?? throw new WorkflowError(sprintf(
                'Gateway network subnet %s cannot keep the gateway address out of Docker\'s dynamic range; the gateway needs an IPv4 subnet of eight addresses or more.',
                $pool['Subnet'],
            ));
            // Docker's pool chooses the subnet of a new network; the recreate keeps it and adds the range.
            $attached = self::reserves($pool, $edge) ? null : $this->attachedTo($docker, $network, $project);
            $address = $edge->gatewayAddress;
            $gateway = ['name' => $network, 'subnet' => $edge->subnet, 'ipv4_address' => $address];
            PrivateDirectory::prepare(dirname($this->configuration));
            if (!file_exists($this->configuration)) {
                AtomicFile::write($this->configuration, $this->render([]));
            }
            $compose = [
                'name' => $project,
                'services' => ['gateway' => [
                    'image' => $image,
                    'ports' => ['127.0.0.1:443:443'],
                    'volumes' => [
                        self::bind(dirname($this->configuration), '/etc/nginx/conf.d'),
                        self::bind($this->directory . '/tls', '/etc/nginx/certificates'),
                    ],
                    'networks' => ['gateway' => ['ipv4_address' => $address]],
                ]],
                'networks' => ['gateway' => ['external' => true, 'name' => $network]],
            ];
            AtomicFile::writeJson($this->directory . '/compose.json', $compose);
            $record = [
                'docker' => $instance['docker'],
                'project' => $project,
                'compose_file' => $this->directory . '/compose.json',
                'gateway' => $gateway,
                'nginx_image' => $image,
                'cleanup_budget' => $release['effective']['budgets']['cleanup'] ?? 120.0,
            ];
            AtomicFile::writeJson($saved, $record);
            if ($attached !== null) {
                $this->reserve($docker, $network, $owner, $edge, $attached, $project, $record['cleanup_budget']);
            }
            return $gateway;
        } finally {
            $lock->release();
        }
    }

    /** @return array<string,mixed> */
    private static function bind(string $source, string $target): array
    {
        return [
            'type' => 'bind',
            'source' => str_replace('$', '$$', $source),
            'target' => $target,
            'read_only' => true,
            'bind' => ['create_host_path' => false],
        ];
    }

    /** @param array<string,mixed> $instance the instance that needs the gateway; its Docker target reaches the daemon */
    public function start(array $instance): void
    {
        $lock = $this->lock();
        try {
            $record = $this->record();
            $docker = $this->client($instance, $record);
            foreach (['cert.pem', 'key.pem'] as $name) {
                if (!is_file($this->directory . '/tls/' . $name)) {
                    throw new WorkflowError('Run explicit host certificate setup before starting the gateway.');
                }
            }
            $docker->compose($record['project'], $record['compose_file'], ['up', '-d', '--wait']);
        } finally {
            $lock->release();
        }
    }

    /**
     * A client for the shared gateway's daemon through the calling instance's target. The record's
     * target names the transport snapshot of whichever instance configured the gateway last, and that
     * snapshot is deleted with its instance; the record serves only to check that the caller's target
     * reaches the same daemon.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $record
     */
    private function client(array $instance, array $record): Client
    {
        if (!CapturedConnections::sameTarget($instance['docker'], $record['docker'])) {
            throw new WorkflowError('Route target differs from the shared gateway Docker target.');
        }
        return $this->connections->client($instance['docker']);
    }

    /** @return array<string,mixed> */
    public function record(): array
    {
        try {
            return AtomicFile::readJson($this->directory . '/state.json');
        } catch (\RuntimeException $error) {
            throw new WorkflowError('Configure the shared development gateway first.', previous: $error);
        }
    }

    /** @param array<string,array<string,mixed>> $routes */
    public function render(array $routes): string
    {
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/docker/dev/gateway.conf.template');
        $servers = [];
        ksort($routes);
        foreach ($routes as $hostname => $route) {
            if (preg_match('/\A(?:[a-z0-9-]+\.)?baander\.test\z/', $hostname) !== 1) {
                throw new WorkflowError('Gateway hostname must be baander.test or one preview label below it.');
            }
            $upstream = $route['upstream'];
            if (preg_match('/\A[a-z0-9][a-z0-9_-]*-frontend\z/', $upstream) !== 1) {
                throw new WorkflowError('Invalid gateway upstream alias.');
            }
            $location = $route['maintenance'] ? 'return 503;' : 'set $backend http://' . $upstream . ':80; proxy_pass $backend;';
            $servers[] = str_replace(['${SERVER_NAME}', '${LOCATION}'], [$hostname, $location], $template);
        }
        return 'log_format baander_json escape=json \'{"host":"$host","method":"$request_method","uri":"$uri","status":$status,"bytes":$body_bytes_sent,"tls":"$ssl_protocol","group":"$ssl_curve"}\';' . "\n"
            . "access_log /dev/stdout baander_json;\nerror_log /dev/stderr warn;\n"
            // At http level, so the default server and every routed server share one group list.
            . 'ssl_ecdh_curve ' . self::KEY_EXCHANGE_GROUPS . ";\n"
            . "map \$http_upgrade \$connection_upgrade { default upgrade; '' close; }\n"
            . "resolver 127.0.0.11 valid=5s;\n"
            . 'server { listen 443 ssl default_server; server_name _; ssl_certificate /etc/nginx/certificates/cert.pem; '
            . "ssl_certificate_key /etc/nginx/certificates/key.pem; return 404; }\n" . implode("\n", $servers);
    }

    /** @param array<string,mixed> $instance */
    public function route(array $instance, bool $maintenance = false): void
    {
        $this->change($instance, $maintenance);
    }

    /** @param array<string,mixed> $instance */
    public function remove(array $instance): void
    {
        PrivateDirectory::assertNoSymlinks($this->directory . '/state.json');
        if (!file_exists($this->directory . '/state.json')) {
            return;
        }
        $this->change($instance, null);
    }

    /** @param array<string,mixed> $instance */
    private function change(array $instance, ?bool $maintenance): void
    {
        $lock = $this->lock();
        try {
            $record = $this->record();
            $docker = $this->client($instance, $record);
            $path = $this->directory . '/routes.json';
            $routes = file_exists($path) ? AtomicFile::readJson($path) : [];
            $hostname = $instance['hostname'];
            if (isset($routes[$hostname]) && $routes[$hostname]['owner'] !== $instance['id']) {
                throw new WorkflowError('Hostname is already owned by another instance.');
            }
            if ($maintenance === null) {
                unset($routes[$hostname]);
            } else {
                $routes[$hostname] = ['owner' => $instance['id'], 'upstream' => $instance['project'] . '-frontend', 'maintenance' => $maintenance];
            }
            $candidate = $this->directory . '/candidate.conf';
            AtomicFile::write($candidate, $this->render($routes));
            $docker->validateIdentity();
            // A killed route change leaves the receipt of its check, which would refuse every later one.
            ResourceLedger::recoverInterrupted(ResourceLedger::receipts($this->directory), $this->connections->environment(), $record['cleanup_budget'] ?? 120.0);
            DisposableContainer::run($docker, $this->directory . '/config-probe-resources.json', [
                '--network',
                'none',
                '--mount',
                'type=bind,src=' . $candidate . ',dst=/etc/nginx/conf.d/default.conf,readonly',
                '--mount',
                'type=bind,src=' . $this->directory . '/tls,dst=/etc/nginx/certificates,readonly',
                $record['nginx_image'],
                'nginx',
                '-t',
            ], $this->connections->environment(), $record['cleanup_budget'] ?? 120.0);
            $old = (string) file_get_contents($this->configuration);
            AtomicFile::write($this->configuration, (string) file_get_contents($candidate));
            try {
                $docker->compose($record['project'], $record['compose_file'], ['exec', '-T', 'gateway', 'nginx', '-t']);
                $docker->compose($record['project'], $record['compose_file'], ['exec', '-T', 'gateway', 'nginx', '-s', 'reload']);
            } catch (WorkflowError|CommandFailure $error) {
                AtomicFile::write($this->configuration, $old);
                throw $error;
            }
            // The route document is a hostname-keyed object, including when empty.
            AtomicFile::write($path, json_encode((object) $routes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            unlink($candidate);
        } finally {
            $lock->release();
        }
    }
}
