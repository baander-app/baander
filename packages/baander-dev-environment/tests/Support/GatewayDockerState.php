<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests\Support;

/**
 * A Docker daemon kept in files under the state root: containers in `fixture-containers`, networks in
 * `fixture-networks.json`, and every command it receives in `fixture-docker-calls.jsonl`. Flag files under the
 * root make commands fail: `fail-network-create` every creation with a subnet, `fail-compose-up` every `up` of the
 * gateway project, `fail-compose-stop` every `stop` of any project, and `fail-network-connect` every connect of the
 * container it names.
 */
final class GatewayDockerState
{
    /** The subnet the daemon picks for a network created without one. */
    public const string POOL = '172.29.20.0/24';

    /** @param list<string> $arguments */
    public static function run(array $arguments): void
    {
        $root = $arguments[1];
        $arguments = array_slice($arguments, 4);
        file_put_contents($root . '/fixture-docker-calls.jsonl', json_encode($arguments, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
        $directory = $root . '/fixture-containers';
        is_dir($directory) || mkdir($directory, 0700);
        $files = static fn(): array => glob($directory . '/*.json');
        $find = static function (string $identity) use ($files): ?array {
            foreach ($files() as $file) {
                $resource = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                if ($resource['Id'] === $identity || ltrim($resource['Name'], '/') === $identity) {
                    return $resource;
                }
            }
            return null;
        };
        if (($arguments[0] ?? '') === 'info') {
            echo '{"ID":"daemon"}';
        } elseif (($arguments[0] ?? '') === 'network') {
            self::networkCommand($root, $arguments);
        } elseif (($arguments[0] ?? '') === 'ps') {
            $filter = $arguments[array_search('--filter', $arguments, true) + 1];
            $network = substr($filter, strlen('network='));
            $all = array_intersect(['-a', '--all'], $arguments) !== [];
            $ids = in_array('{{.ID}}', $arguments, true);
            foreach (self::containers($root) as $container) {
                if (isset($container['NetworkSettings']['Networks'][$network]) && ($all || ($container['State']['Running'] ?? false))) {
                    echo ($ids ? $container['Id'] : ltrim($container['Name'], '/')) . "\n";
                }
            }
        } elseif (($arguments[0] ?? '') === 'compose') {
            self::composeCommand($root, $arguments);
        } elseif (($arguments[0] ?? '') === 'create') {
            $name = $arguments[array_search('--name', $arguments, true) + 1];
            [$label, $token] = explode('=', $arguments[array_search('--label', $arguments, true) + 1], 2);
            $receipt = json_decode(file_get_contents($root . '/gateway/config-probe-resources.json'), true, flags: JSON_THROW_ON_ERROR);
            if ($receipt['token'] !== $token || !array_any($receipt['resources'], static fn(array $resource): bool => $resource['name'] === $name && $resource['id'] === null)) {
                fwrite(STDERR, 'Gateway probe creation preceded durable ownership');
                exit(80);
            }
            $id = hash('sha256', $name);
            file_put_contents($directory . '/' . $id . '.json', json_encode(['Id' => $id, 'Name' => '/' . $name,
                'Config' => ['Labels' => [$label => $token]], 'State' => ['ExitCode' => 0, 'Running' => false]], JSON_THROW_ON_ERROR));
            echo $id;
        } elseif (($arguments[0] ?? '') === 'container' && ($arguments[1] ?? '') === 'inspect') {
            $resources = [];
            foreach (array_filter(array_slice($arguments, 2), static fn(string $argument): bool => !str_starts_with($argument, '-')) as $identity) {
                $resource = $find($identity);
                if ($resource === null) {
                    fwrite(STDERR, 'Error: No such container: ' . $identity);
                    exit(1);
                }
                $resources[] = $resource;
            }
            echo json_encode($resources, JSON_THROW_ON_ERROR);
        } elseif (($arguments[0] ?? '') === 'container' && ($arguments[1] ?? '') === 'ls') {
            foreach ($files() as $file) {
                $resource = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                echo json_encode(['ID' => $resource['Id'], 'Names' => ltrim($resource['Name'], '/')], JSON_THROW_ON_ERROR) . "\n";
            }
        } elseif (($arguments[0] ?? '') === 'rm') {
            $resource = $find(end($arguments));
            if ($resource !== null) {
                unlink($directory . '/' . $resource['Id'] . '.json');
            }
        } elseif (($arguments[0] ?? '') === 'inspect') {
            $resource = $find(end($arguments));
            if (in_array('--format', $arguments, true)) {
                echo $resource['State']['ExitCode'] ?? '0';
            } else {
                echo json_encode([$resource], JSON_THROW_ON_ERROR);
            }
        } elseif (($arguments[0] ?? '') === 'image' && ($arguments[1] ?? '') === 'inspect') {
            $missing = $root . '/missing-images.json';
            $list = is_file($missing) ? (json_decode((string) file_get_contents($missing), true) ?: []) : [];
            $images = array_slice($arguments, in_array('--format', $arguments, true) ? 4 : 2);
            $lost = array_intersect($images, $list);
            echo implode("\n", array_diff($images, $lost));
            foreach ($lost as $image) {
                fwrite(STDERR, 'Error: No such image: ' . $image . "\n");
            }
            exit($lost === [] ? 0 : 1);
        } elseif (($arguments[0] ?? '') !== 'start') {
            fwrite(STDERR, 'Unexpected activation gateway fixture command');
            exit(79);
        }
    }

    /** @param array<string,mixed> $document a network as `docker network inspect` lists it */
    public static function seedNetwork(string $root, array $document): void
    {
        is_dir($root) || mkdir($root, 0700, true);
        self::saveNetworks($root, [...self::networks($root), $document['Name'] => $document]);
    }

    /** @return array<string,mixed>|null */
    public static function network(string $root, string $name): ?array
    {
        return self::networks($root)[$name] ?? null;
    }

    /** @return array<string,mixed>|null */
    public static function container(string $root, string $name): ?array
    {
        return array_find(self::containers($root), static fn(array $container): bool => ltrim($container['Name'], '/') === $name);
    }

    /** @param array<string,mixed> $document a container as `docker inspect` lists it */
    public static function seedContainer(string $root, array $document): void
    {
        is_dir($root . '/fixture-containers') || mkdir($root . '/fixture-containers', 0700, true);
        file_put_contents($root . '/fixture-containers/' . $document['Id'] . '.json', json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** @return list<list<string>> every command the daemon received, without its connection options */
    public static function calls(string $root): array
    {
        $path = $root . '/fixture-docker-calls.jsonl';
        $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        return array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines ?: []);
    }

    /** @param list<string> $arguments `network` and its subcommand, then the subcommand's options and operands */
    private static function networkCommand(string $root, array $arguments): void
    {
        $networks = self::networks($root);
        $command = $arguments[1] ?? '';
        $last = array_key_last($arguments);
        // connect and disconnect name the network before the container; the others name it last.
        $name = in_array($command, ['connect', 'disconnect'], true) ? $arguments[$last - 1] : $arguments[$last];
        $option = static fn(string $flag): ?string => ($at = array_search($flag, $arguments, true)) === false ? null : $arguments[$at + 1];
        if ($command !== 'create' && !isset($networks[$name])) {
            echo $command === 'inspect' ? '[]' : '';
            fwrite(STDERR, 'Error response from daemon: network ' . $name . ' not found');
            exit(1);
        }
        if ($command === 'inspect') {
            echo json_encode([$networks[$name]], JSON_THROW_ON_ERROR);
            return;
        }
        if ($command === 'create') {
            // A network whose subnet Docker chose gets that subnet's first host address as gateway, and no range.
            $pool = $option('--subnet') === null
                ? ['Subnet' => self::POOL, 'Gateway' => '172.29.20.1']
                : array_filter(['Subnet' => $option('--subnet'), 'Gateway' => $option('--gateway'), 'IPRange' => $option('--ip-range')]);
            if (isset($networks[$name])) {
                fwrite(STDERR, 'Error response from daemon: network with name ' . $name . ' already exists');
                exit(1);
            }
            if (array_any($networks, static fn(array $network): bool => array_any($network['IPAM']['Config'], static fn(array $taken): bool => $taken['Subnet'] === $pool['Subnet']))) {
                fwrite(STDERR, 'Error response from daemon: invalid pool request: Pool overlaps with other one on this address space');
                exit(1);
            }
            if ($option('--subnet') !== null && is_file($root . '/fail-network-create')) {
                fwrite(STDERR, 'Error response from daemon: invalid pool request: Pool overlaps with other one on this address space');
                exit(1);
            }
            [$label, $owner] = explode('=', (string) $option('--label'), 2);
            $networks[$name] = ['Name' => $name, 'Id' => bin2hex(random_bytes(32)), 'Labels' => [$label => $owner], 'IPAM' => ['Config' => [$pool]]];
            echo $networks[$name]['Id'];
        } elseif ($command === 'rm') {
            if (array_any(self::containers($root), static fn(array $container): bool => ($container['State']['Running'] ?? false) && isset($container['NetworkSettings']['Networks'][$name]))) {
                fwrite(STDERR, 'Error response from daemon: error while removing network: network ' . $name . ' has active endpoints');
                exit(1);
            }
            unset($networks[$name]);
        } elseif ($command === 'connect' || $command === 'disconnect') {
            $identity = $arguments[$last];
            $container = array_find(self::containers($root), static fn(array $container): bool => ltrim($container['Name'], '/') === $identity || $container['Id'] === $identity);
            if ($container === null) {
                fwrite(STDERR, 'Error response from daemon: No such container: ' . $identity);
                exit(1);
            }
            $refused = $root . '/fail-network-connect';
            if ($command === 'connect' && is_file($refused) && trim((string) file_get_contents($refused)) === ltrim($container['Name'], '/')) {
                fwrite(STDERR, 'Error response from daemon: failed to add interface to sandbox: address already in use');
                exit(1);
            }
            if ($command === 'connect') {
                $aliases = array_map(static fn(int $at): string => $arguments[$at + 1], array_keys($arguments, '--alias', true));
                $container['NetworkSettings']['Networks'][$name] = ['Aliases' => $aliases];
            } else {
                unset($container['NetworkSettings']['Networks'][$name]);
            }
            self::seedContainer($root, $container);
        } else {
            fwrite(STDERR, 'Unexpected network fixture command');
            exit(79);
        }
        self::saveNetworks($root, $networks);
    }

    /**
     * `down` removes the project's containers; `up` starts the gateway project's services on the external
     * networks its file names, each at the `ipv4_address` the file gives; other projects and commands change nothing.
     *
     * @param list<string> $arguments
     */
    private static function composeCommand(string $root, array $arguments): void
    {
        $project = $arguments[array_search('--project-name', $arguments, true) + 1];
        $file = $arguments[array_search('--file', $arguments, true) + 1];
        $command = $arguments[array_search('--file', $arguments, true) + 2] ?? '';
        if ($command === 'stop' && is_file($root . '/fail-compose-stop')) {
            fwrite(STDERR, 'Error response from daemon: cannot stop container ' . $project . '-app-1: permission denied');
            exit(1);
        }
        if ($command === 'down') {
            foreach (self::containers($root) as $container) {
                if (($container['Config']['Labels']['com.docker.compose.project'] ?? null) === $project) {
                    unlink($root . '/fixture-containers/' . $container['Id'] . '.json');
                }
            }
            return;
        }
        if ($command !== 'up' || !str_starts_with($project, 'baander-development-gateway-')) {
            return;
        }
        if (is_file($root . '/fail-compose-up')) {
            fwrite(STDERR, 'Error response from daemon: driver failed programming external connectivity on endpoint '
                . $project . '-gateway-1: Bind for 127.0.0.1:443 failed: port is already allocated');
            exit(1);
        }
        $compose = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        foreach ($compose['services'] as $service => $definition) {
            $attachments = [];
            foreach ($definition['networks'] as $key => $attachment) {
                $network = $compose['networks'][$key]['name'];
                if (self::network($root, $network) === null) {
                    fwrite(STDERR, 'network ' . $network . ' declared as external, but could not be found');
                    exit(1);
                }
                $attachments[$network] = ['Aliases' => [$project . '-' . $service . '-1', $service], 'IPAddress' => $attachment['ipv4_address'] ?? ''];
            }
            $name = $project . '-' . $service . '-1';
            self::seedContainer($root, ['Id' => hash('sha256', $name), 'Name' => '/' . $name,
                'Config' => ['Labels' => ['com.docker.compose.project' => $project, 'com.docker.compose.service' => $service]],
                'State' => ['ExitCode' => 0, 'Running' => true], 'NetworkSettings' => ['Networks' => $attachments]]);
        }
    }

    /** @return array<string,array<string,mixed>> */
    private static function networks(string $root): array
    {
        $path = $root . '/fixture-networks.json';
        return is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /** @param array<string,array<string,mixed>> $networks */
    private static function saveNetworks(string $root, array $networks): void
    {
        file_put_contents($root . '/fixture-networks.json', json_encode((object) $networks, JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string,mixed>> */
    private static function containers(string $root): array
    {
        return array_map(static fn(string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), glob($root . '/fixture-containers/*.json') ?: []);
    }
}
