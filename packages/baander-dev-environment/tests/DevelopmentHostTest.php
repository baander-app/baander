<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Tests\Tooling\Support\HostCommandExecutor;
use Baander\DevEnvironment\Host\HostSetup;
use Baander\Containers\Docker\Target;
use Baander\Containers\Docker\Client;
use Baander\DevEnvironment\Host\Gateway;
use Baander\DevEnvironment\Host\HostSystem;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Tests\Support\GatewayDockerState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DevelopmentHostTest extends TestCase
{
    private string $root;
    private InstanceStateStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-dev-host-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->store = new InstanceStateStore($this->root . '/state');
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function system(bool $selinux = false, bool $occupied = false): HostSystem
    {
        return new class ($selinux, $occupied) extends HostSystem {
            public function __construct(private bool $selinux, private bool $occupied) {}
            public function executable(string $name): string
            {
                return '/fake/' . $name;
            }
            public function selinuxEnabled(): bool
            {
                return $this->selinux;
            }
            public function resolverOwned(): bool
            {
                return true;
            }
            public function assertPortAvailable(): void
            {
                if ($this->occupied) {
                    throw new WorkflowError('Loopback port 443 is occupied; stop its owner before first gateway startup.');
                }
            }
        };
    }

    private function runner(): HostCommandExecutor
    {
        return new HostCommandExecutor(static function (array $arguments): ?ProcessResult {
            if ($arguments[0] === 'mkcert' && in_array('-key-file', $arguments, true)) {
                file_put_contents($arguments[array_search('-key-file', $arguments, true) + 1], 'private-key');
                file_put_contents($arguments[array_search('-cert-file', $arguments, true) + 1], 'certificate');
            }
            return null;
        });
    }

    public function testInspectionChecksHostWithoutCreatingState(): void
    {
        self::assertSame(
            ['resolver' => 'NetworkManager', 'port' => 443, 'hostname' => 'baander.test'],
            new HostSetup($this->store, $this->runner(), $this->system())->inspect(),
        );
        self::assertDirectoryDoesNotExist($this->store->root);
    }

    public function testPrivilegedPortWithoutBindPermissionIsAvailableWhenConnectionIsRefused(): void
    {
        $system = new class extends HostSystem {
            protected function bindPort(): int
            {
                return 13;
            }
            protected function connectPort(): int
            {
                return 111;
            }
        };
        $system->assertPortAvailable();
        $this->addToAssertionCount(1);
    }

    public function testPrivilegedPortWithExistingListenerIsRefused(): void
    {
        $system = new class extends HostSystem {
            protected function bindPort(): int
            {
                return 13;
            }
            protected function connectPort(): int
            {
                return 0;
            }
        };
        $this->expectExceptionMessage('occupied');
        $system->assertPortAvailable();
    }

    public function testAddressInUseIsRefusedWithoutFallbackConnection(): void
    {
        $system = new class extends HostSystem {
            protected function bindPort(): int
            {
                return 98;
            }
            protected function connectPort(): int
            {
                throw new \LogicException('Unexpected connection probe');
            }
        };
        $this->expectExceptionMessage('occupied');
        $system->assertPortAvailable();
    }

    public function testOccupiedPortRefusesBeforeMutation(): void
    {
        try {
            new HostSetup($this->store, $this->runner(), $this->system(occupied: true))->inspect();
            self::fail('Occupied port accepted');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('occupied', $error->getMessage());
            self::assertDirectoryDoesNotExist($this->store->root);
        }
    }

    public function testSelectedPathsExcludePrivateCaAndParentsEvenWithoutSelinux(): void
    {
        mkdir($this->store->root . '/host-setup/ca', 0700, true);
        $runner = $this->runner();
        foreach ([$this->store->root . '/host-setup/ca', $this->store->root, $this->root] as $path) {
            try {
                new HostSetup($this->store, $runner, $this->system())->sharePaths([$path]);
                self::fail('CA exposing path accepted');
            } catch (WorkflowError $error) {
                self::assertStringContainsString('private certificate authority', $error->getMessage());
            }
        }
        self::assertSame([], $runner->calls);
    }

    public function testSelinuxRelabelingIsLimitedAndPrivateCaSurvives(): void
    {
        mkdir($this->store->root . '/host-setup/ca', 0700, true);
        file_put_contents($this->store->root . '/host-setup/ca/rootCA-key.pem', 'private-ca');
        mkdir($this->root . '/checkout');
        $this->store->save('persistent', ['id' => 'persistent']);
        $runner = $this->runner();
        new HostSetup($this->store, $runner, $this->system(selinux: true))->sharePaths([$this->root . '/checkout']);
        $recursive = [];
        foreach ($runner->calls as $call) {
            if (in_array('-R', $call['arguments'], true)) {
                self::assertNull($call['timeout']);
                self::assertContains('--no-dereference', $call['arguments']);
                $recursive[] = $call['arguments'][array_key_last($call['arguments'])];
            }
        }
        self::assertEqualsCanonicalizing(
            [$this->root . '/checkout', $this->store->root . '/gateway', $this->store->root . '/persistent'],
            $recursive,
        );
        self::assertSame('private-ca', file_get_contents($this->store->root . '/host-setup/ca/rootCA-key.pem'));
    }

    public function testSymlinkInstanceCannotBeRelabeled(): void
    {
        mkdir($this->root . '/checkout');
        mkdir($this->store->root);
        symlink($this->root . '/checkout', $this->store->root . '/persistent');
        $this->expectException(WorkflowError::class);
        new HostSetup($this->store, $this->runner(), $this->system(selinux: true))->sharePaths([$this->root . '/checkout']);
    }

    public function testCertificateTrustIsExplicitAndKeysArePrivate(): void
    {
        $runner = $this->runner();
        $host = new HostSetup($this->store, $runner, $this->system());
        $directory = $host->certificates();
        self::assertCount(1, $runner->calls);
        self::assertSame(['CAROOT' => $this->store->root . '/host-setup/ca'], $runner->calls[0]['env']);
        self::assertSame(0600, fileperms($directory . '/key.pem') & 0777);
        self::assertSame(0700, fileperms($this->store->root . '/host-setup/ca') & 0777);
        $host->certificates(true);
        self::assertSame(['mkcert', '-install'], $runner->calls[1]['arguments']);
        self::assertTrue($runner->calls[1]['interactive']);
    }

    public function testHostInstructionsAreCopiedWithoutApplicationBootstrap(): void
    {
        $directory = new HostSetup($this->store, $this->runner(), $this->system())->instructions();
        self::assertFileEquals(
            dirname(__DIR__, 3) . '/docker/dev/host-setup/10-baander-dns.conf',
            $directory . '/10-baander-dns.conf',
        );
    }

    /** The stateful fake daemon, which keeps its containers, networks and received commands under the state root. */
    private function gatewayDocker(): string
    {
        $executable = $this->root . '/host-gateway-docker';
        file_put_contents($executable, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], "
            . var_export($this->store->root, true) . ", ...array_slice(\$_SERVER['argv'], 1)];\nrequire "
            . var_export(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/host-gateway-docker.php', true) . ";\n");
        chmod($executable, 0700);
        return $executable;
    }

    /** @return array{Gateway, array<string,mixed>} */
    private function fakeGateway(?CommandExecutor $runner = null): array
    {
        $runner ??= new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
        return [new Gateway($this->store, $runner), [
            'id' => 'persistent',
            'hostname' => 'baander.test',
            'project' => 'owned',
            'docker' => new Target($this->gatewayDocker(), 'unix:///tmp/host-fixture-docker.sock', 'daemon', 'selected', null)->toArray(),
        ]];
    }

    /** @return list<list<string>> the network commands that changed the fake daemon */
    private function networkChanges(): array
    {
        return GatewayDockerState::calls($this->store->root)
            |> (static fn(array $calls): array => array_filter($calls, static fn(array $call): bool => $call[0] === 'network' && $call[1] !== 'inspect'))
            |> array_values(...);
    }

    /** @param list<array<string,string>> $pools */
    private function seedGatewayNetwork(array $pools, ?string $owner = null): string
    {
        $name = 'baander-development-gateway-' . $this->store->scope();
        GatewayDockerState::seedNetwork($this->store->root, ['Name' => $name, 'Id' => hash('sha256', $name),
            'Labels' => ['app.baander.development.owner' => $owner ?? 'gateway-' . $this->store->scope()], 'IPAM' => ['Config' => $pools]]);
        return $name;
    }

    public function testGatewayRecreatesANewNetworkOnceSoDockerNeverAssignsTheGatewayAddress(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $release = ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]];
        $name = 'baander-development-gateway-' . $this->store->scope();
        $label = 'app.baander.development.owner=gateway-' . $this->store->scope();

        $network = $gateway->configure($instance, $release);

        self::assertSame(['name' => $name, 'subnet' => GatewayDockerState::POOL, 'ipv4_address' => '172.29.20.2'], $network);
        // Docker's pool picks the subnet; the second creation keeps it and holds the lower half out of the dynamic range.
        self::assertSame([
            ['network', 'create', '--label', $label, $name],
            ['network', 'rm', $name],
            ['network', 'create', '--label', $label, '--subnet', '172.29.20.0/24', '--gateway', '172.29.20.1', '--ip-range', '172.29.20.128/25', $name],
        ], $this->networkChanges());
        self::assertSame(
            [['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1', 'IPRange' => '172.29.20.128/25']],
            GatewayDockerState::network($this->store->root, $name)['IPAM']['Config'] ?? null,
        );
        $compose = json_decode((string) file_get_contents($gateway->directory . '/compose.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['gateway' => ['ipv4_address' => '172.29.20.2']], $compose['services']['gateway']['networks']);

        $gateway->configure($instance, $release);
        self::assertCount(3, $this->networkChanges());
    }

    public function testGatewayReadsTheIpv4PoolOfADualStackNetworkWhereverIpamListsIt(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $this->seedGatewayNetwork([
            ['Subnet' => 'fd00:baa:20::/64', 'Gateway' => 'fd00:baa:20::1'],
            ['Subnet' => '10.231.4.0/24', 'Gateway' => '10.231.4.1', 'IPRange' => '10.231.4.128/25'],
        ]);

        $network = $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);

        self::assertSame('10.231.4.0/24', $network['subnet']);
        self::assertSame('10.231.4.2', $network['ipv4_address']);
        self::assertSame([], $this->networkChanges());
    }

    public function testGatewayRefusesASubnetTooSmallToReserveItsAddressBeforeAnyChange(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $name = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/30', 'Gateway' => '172.29.20.1']]);
        $before = GatewayDockerState::network($this->store->root, $name);
        try {
            $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
            self::fail('A /30 gateway network was accepted');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('172.29.20.0/30', $error->getMessage());
            self::assertStringContainsString('eight addresses', $error->getMessage());
        }
        self::assertSame([], $this->networkChanges());
        self::assertSame($before, GatewayDockerState::network($this->store->root, $name));
        self::assertFileDoesNotExist($gateway->directory . '/state.json');
    }

    public function testGatewayRefusesANetworkOwnedByAnotherWorkflowBeforeAnyChange(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $name = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']], owner: 'foreign');
        try {
            $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
            self::fail('A foreign gateway network was accepted');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('not owned', $error->getMessage());
        }
        self::assertSame([], $this->networkChanges());
        self::assertSame('foreign', GatewayDockerState::network($this->store->root, $name)['Labels']['app.baander.development.owner'] ?? null);
    }

    /** @param array<string,array<string,mixed>> $networks */
    private function seedContainer(string $name, string $project, string $service, bool $running, array $networks): void
    {
        GatewayDockerState::seedContainer($this->store->root, ['Id' => hash('sha256', $name), 'Name' => '/' . $name,
            'Config' => ['Labels' => ['com.docker.compose.project' => $project, 'com.docker.compose.service' => $service]],
            'State' => ['ExitCode' => 0, 'Running' => $running], 'NetworkSettings' => ['Networks' => $networks]]);
    }

    /**
     * The persistent instance's running frontend and a preview's stopped one on the gateway network, each also on
     * its instance's private network, and the gateway.
     *
     * @return array<string,array{list<string>,bool}> each frontend's aliases on the gateway network and whether it runs
     */
    private function seedAttachedContainers(string $network, bool $gatewayRunning): array
    {
        $frontends = [];
        foreach (['persistent' => true, 'preview-0123456789abcdef' => false] as $id => $running) {
            $project = $this->store->project($id);
            $name = $project . '-nginx-1';
            $frontends[$name] = [[$name, 'nginx', $project . '-frontend'], $running];
            $this->seedContainer($name, $project, 'nginx', $running, [
                $network => ['Aliases' => $frontends[$name][0], 'IPAddress' => $running ? '172.29.20.2' : ''],
                $project => ['Aliases' => [$name, 'nginx']],
            ]);
        }
        $this->seedContainer($network . '-gateway-1', $network, 'gateway', $gatewayRunning, [$network => ['Aliases' => [$network . '-gateway-1', 'gateway']]]);
        return $frontends;
    }

    /** @return list<list<string>> */
    private function callsAfter(string ...$command): array
    {
        $calls = GatewayDockerState::calls($this->store->root);
        $at = array_find_key($calls, static fn(array $call): bool => array_slice($call, 0, count($command)) === $command);
        return $at === null ? [] : array_slice($calls, $at + 1);
    }

    public function testGatewayRecreatesAnUnreservedNetworkInPlaceAndReattachesEveryContainer(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);

        $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);

        self::assertSame(
            [['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1', 'IPRange' => '172.29.20.128/25']],
            GatewayDockerState::network($this->store->root, $network)['IPAM']['Config'] ?? null,
        );
        foreach ($frontends as $name => [$aliases, $running]) {
            $container = GatewayDockerState::container($this->store->root, $name) ?? [];
            self::assertSame(['Aliases' => $aliases], $container['NetworkSettings']['Networks'][$network] ?? null);
            self::assertCount(2, $container['NetworkSettings']['Networks']);
            self::assertSame($running, $container['State']['Running']);
        }
        $restarted = GatewayDockerState::container($this->store->root, $network . '-gateway-1') ?? [];
        self::assertTrue($restarted['State']['Running'] ?? null);
        self::assertSame('172.29.20.2', $restarted['NetworkSettings']['Networks'][$network]['IPAddress'] ?? null);
        self::assertFalse(array_any(
            GatewayDockerState::calls($this->store->root),
            static fn(array $call): bool => $call[0] === 'volume' || array_intersect(['--volumes', '-v'], $call) !== [],
        ));
    }

    public function testGatewayStaysDownAfterTheRecreateWhenItWasStopped(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: false);

        $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);

        self::assertFalse(array_any(GatewayDockerState::calls($this->store->root), static fn(array $call): bool => $call[0] === 'compose' && in_array('up', $call, true)));
        self::assertNull(GatewayDockerState::container($this->store->root, $network . '-gateway-1'));
        foreach ($frontends as $name => [$aliases]) {
            self::assertSame($aliases, GatewayDockerState::container($this->store->root, $name)['NetworkSettings']['Networks'][$network]['Aliases'] ?? null);
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function foreignContainers(): iterable
    {
        yield 'a container no instance owns' => ['neighbour', 'neighbour'];
        yield 'a frontend of another state root' => ['baander-persistent-000000000000-nginx-1', 'baander-persistent-000000000000'];
    }

    #[DataProvider('foreignContainers')]
    public function testGatewayRefusesToRecreateANetworkWithAForeignContainerBeforeAnyChange(string $name, string $project): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $this->seedAttachedContainers($network, gatewayRunning: true);
        $this->seedContainer($name, $project, 'nginx', true, [$network => ['Aliases' => [$name]]]);
        $before = GatewayDockerState::network($this->store->root, $network);
        try {
            $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
            self::fail('A foreign container on the gateway network was detached');
        } catch (WorkflowError $error) {
            self::assertStringContainsString($name, $error->getMessage());
        }
        self::assertSame([], $this->networkChanges());
        self::assertFalse(array_any(GatewayDockerState::calls($this->store->root), static fn(array $call): bool => $call[0] === 'compose'));
        self::assertSame($before, GatewayDockerState::network($this->store->root, $network));
        self::assertFileDoesNotExist($gateway->directory . '/state.json');
    }

    public function testGatewayRecreateFailureStillRestoresAndNamesWhatStaysDetached(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);
        touch($this->store->root . '/fail-network-create');
        try {
            $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
            self::fail('A failed network creation was ignored');
        } catch (WorkflowError $error) {
            foreach ([...array_keys($frontends), $network . '-gateway-1'] as $name) {
                self::assertStringContainsString($name, $error->getMessage());
            }
            self::assertStringContainsString('Pool overlaps', $error->getMessage());
            self::assertStringContainsString('The network no longer exists.', $error->getMessage());
        }
        $restoring = $this->callsAfter('network', 'create', '--label');
        self::assertTrue(array_any($restoring, static fn(array $call): bool => $call[0] === 'compose' && in_array('up', $call, true)));
        foreach (array_keys($frontends) as $name) {
            self::assertContains(['network', 'connect', '--alias', $name, '--alias', 'nginx', '--alias', str_replace('-nginx-1', '-frontend', $name), $network, $name], $restoring);
        }
        self::assertNull(GatewayDockerState::network($this->store->root, $network));
    }

    /** @param array<string,array{list<string>,bool}> $frontends */
    private function assertRejoined(string $network, array $frontends): void
    {
        foreach ($frontends as $name => [$aliases]) {
            self::assertSame(
                $aliases,
                GatewayDockerState::container($this->store->root, $name)['NetworkSettings']['Networks'][$network]['Aliases'] ?? null,
                $name . ' did not rejoin the gateway network.',
            );
        }
    }

    private function assertGatewayRestarted(string $network): void
    {
        $gateway = GatewayDockerState::container($this->store->root, $network . '-gateway-1') ?? [];
        self::assertTrue($gateway['State']['Running'] ?? null, 'The gateway did not restart.');
        self::assertSame('172.29.20.2', $gateway['NetworkSettings']['Networks'][$network]['IPAddress'] ?? null);
    }

    private function assertReserved(string $network): void
    {
        self::assertSame(
            [['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1', 'IPRange' => '172.29.20.128/25']],
            GatewayDockerState::network($this->store->root, $network)['IPAM']['Config'] ?? null,
        );
    }

    /**
     * Configures the gateway in a workflow process of its own, which the fake daemon sends SIGINT during each of
     * the commands, after the command has taken effect.
     *
     * @return array{code:int,message:?string}
     */
    private function configureInterrupted(string ...$commands): array
    {
        file_put_contents($this->store->root . '/interrupt-commands', implode("\n", $commands) . "\n");
        $runner = new EngineExecutor(ExecutionContext::bounded(60, ProcessEnvironment::clean()));
        try {
            return $runner->run(new ProcessSpec([
                PHP_BINARY,
                dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/gateway-configure.php',
                $this->store->root,
                $this->gatewayDocker(),
                $this->store->root . '/interrupt-workflow',
            ]))->stdout
                |> (static fn(string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        } finally {
            $runner->close();
        }
    }

    /** @param array{code:int,message:?string} $outcome */
    private static function assertInterruptedWithoutLoss(string $network, array $outcome): void
    {
        self::assertSame(130, $outcome['code'], (string) $outcome['message']);
        self::assertStringContainsString('Recreating gateway network ' . $network . ' failed', (string) $outcome['message']);
        foreach (['no longer exists', 'did not restart', 'Left detached'] as $loss) {
            self::assertStringNotContainsString($loss, (string) $outcome['message']);
        }
    }

    public function testGatewayRestoresWhatItDetachedWhenAnInterruptEndsTheRecreate(): void
    {
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);

        // A second SIGINT arrives while the restore restarts the gateway.
        self::assertInterruptedWithoutLoss($network, $this->configureInterrupted('network create', 'compose up'));

        $this->assertReserved($network);
        $this->assertGatewayRestarted($network);
        $this->assertRejoined($network, $frontends);
    }

    public function testGatewayRecreatesTheNetworkWhenAnInterruptFollowsItsRemoval(): void
    {
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);

        self::assertInterruptedWithoutLoss($network, $this->configureInterrupted('network rm'));

        self::assertSame(
            [['network', 'create', '--label', 'app.baander.development.owner=gateway-' . $this->store->scope(), '--subnet', '172.29.20.0/24', '--gateway', '172.29.20.1', '--ip-range', '172.29.20.128/25', $network]],
            array_values(array_filter($this->callsAfter('network', 'rm'), static fn(array $call): bool => array_slice($call, 0, 2) === ['network', 'create'])),
        );
        $this->assertReserved($network);
        $this->assertGatewayRestarted($network);
        $this->assertRejoined($network, $frontends);
    }

    public function testGatewayRejoinsAFrontendWhoseCancelledDisconnectTookEffectAndLeavesTheOthersAlone(): void
    {
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);

        self::assertInterruptedWithoutLoss($network, $this->configureInterrupted('network disconnect'));

        $calls = GatewayDockerState::calls($this->store->root);
        $disconnected = array_values(array_filter($calls, static fn(array $call): bool => array_slice($call, 0, 2) === ['network', 'disconnect']));
        $connected = array_values(array_filter($calls, static fn(array $call): bool => array_slice($call, 0, 2) === ['network', 'connect']));
        // The interrupt ends the forward steps at the first disconnect, so the network keeps its pool, and only the
        // frontend that left it rejoins; the other one, still attached, gets no connect for the daemon to refuse.
        self::assertCount(1, $disconnected);
        self::assertCount(1, $connected);
        self::assertSame(array_last($disconnected[0]), array_last($connected[0]));
        self::assertFalse(array_any($calls, static fn(array $call): bool => array_slice($call, 0, 2) === ['network', 'rm']));
        self::assertSame(
            [['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']],
            GatewayDockerState::network($this->store->root, $network)['IPAM']['Config'] ?? null,
        );
        $this->assertGatewayRestarted($network);
        $this->assertRejoined($network, $frontends);
    }

    /**
     * The workflow's executor until `network rm` returns, then one whose deadline has passed, so every later
     * command meets the expired budget that the workflow's own executor reports once its deadline lapses.
     */
    private static function lapsingAfterNetworkRemoval(CommandExecutor $workflow, CommandExecutor $lapsed): CommandExecutor
    {
        return new class ($workflow, $lapsed) implements CommandExecutor {
            private bool $removed = false;

            public function __construct(private readonly CommandExecutor $workflow, private readonly CommandExecutor $lapsed) {}

            public function run(ProcessSpec $command, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
            {
                $result = $this->current()->run($command, $policy);
                $this->removed = $this->removed || array_slice($command->argv, -3, 2) === ['network', 'rm'];
                return $result;
            }

            public function start(ProcessSpec $command): RunningProcess
            {
                return $this->current()->start($command);
            }

            public function wait(RunningProcess $process, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
            {
                return $this->current()->wait($process, $policy);
            }

            public function stop(RunningProcess $process, int $signal = 15): ProcessResult
            {
                return $this->current()->stop($process, $signal);
            }

            private function current(): CommandExecutor
            {
                return $this->removed ? $this->lapsed : $this->workflow;
            }
        };
    }

    public function testGatewayStillRestoresEverythingAfterTheWorkflowBudgetLapses(): void
    {
        $workflow = new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
        $lapsed = new EngineExecutor(new ExecutionContext(ProcessEnvironment::clean(), deadline: hrtime(true) / 1_000_000_000 - 1));
        [$gateway, $instance] = $this->fakeGateway(self::lapsingAfterNetworkRemoval($workflow, $lapsed));
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);
        try {
            $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
            self::fail('A lapsed budget was ignored');
        } catch (WorkflowError $error) {
            self::assertSame(124, $error->getCode());
            self::assertStringContainsString('Execution budget expired', $error->getMessage());
            foreach (['no longer exists', 'did not restart', 'Left detached'] as $loss) {
                self::assertStringNotContainsString($loss, $error->getMessage());
            }
        } finally {
            $workflow->close();
            $lapsed->close();
        }
        $this->assertReserved($network);
        $this->assertGatewayRestarted($network);
        $this->assertRejoined($network, $frontends);
    }

    public function testGatewayThatCannotRestartStillReconnectsEveryFrontend(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);
        touch($this->store->root . '/fail-compose-up');
        try {
            $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
            self::fail('A gateway that did not restart was ignored');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('port is already allocated', $error->getMessage());
            self::assertStringEndsWith('The gateway container ' . $network . '-gateway-1 did not restart.', $error->getMessage());
        }
        self::assertNull(GatewayDockerState::container($this->store->root, $network . '-gateway-1'));
        $this->assertRejoined($network, $frontends);
    }

    public function testGatewayNamesOnlyTheFrontendThatCouldNotRejoin(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $network = $this->seedGatewayNetwork([['Subnet' => '172.29.20.0/24', 'Gateway' => '172.29.20.1']]);
        $frontends = $this->seedAttachedContainers($network, gatewayRunning: true);
        $refused = $this->store->project('persistent') . '-nginx-1';
        file_put_contents($this->store->root . '/fail-network-connect', $refused);
        try {
            $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
            self::fail('A frontend left off the gateway network was ignored');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('address already in use', $error->getMessage());
            self::assertStringEndsWith('Left detached from it: ' . $refused . '.', $error->getMessage());
            self::assertStringNotContainsString('did not restart', $error->getMessage());
        }
        self::assertArrayNotHasKey($network, GatewayDockerState::container($this->store->root, $refused)['NetworkSettings']['Networks'] ?? []);
        unset($frontends[$refused]);
        $this->assertGatewayRestarted($network);
        $this->assertRejoined($network, $frontends);
    }

    public function testGatewayOwnsNetworkAndRestoresConfigurationWhenReloadFails(): void
    {
        $failureFlag = $this->store->root . '/reload-fails';
        $executable = $this->gatewayDocker();
        $runner = new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
        $gateway = new Gateway($this->store, $runner);
        $instance = [
            'id' => 'persistent',
            'hostname' => 'baander.test',
            'project' => 'owned',
            'docker' => new Target($executable, 'unix:///tmp/host-fixture-docker.sock', 'daemon', 'selected', null)->toArray(),
        ];
        $network = $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
        self::assertSame('172.29.20.2', $network['ipv4_address']);
        $gateway->route($instance);
        $original = file_get_contents($gateway->configuration);
        $routes = file_get_contents($gateway->directory . '/routes.json');
        touch($failureFlag);
        try {
            $gateway->route($instance, true);
            self::fail('Reload failure ignored');
        } catch (WorkflowError|CommandFailure $error) {
            self::assertSame(17, $error->getCode());
            self::assertSame($original, file_get_contents($gateway->configuration));
            self::assertSame($routes, file_get_contents($gateway->directory . '/routes.json'));
        }
        unlink($failureFlag);
        $gateway->remove($instance);
        self::assertSame('{}', trim((string) file_get_contents($gateway->directory . '/routes.json')));
        $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:new']]]);
        self::assertSame('nginx@sha256:original', $gateway->record()['nginx_image']);
    }

    /** The gateway serves every instance, so a leftover receipt would stop the route changes of all of them. */
    public function testARouteChangeThatWasKilledDoesNotStopTheNextOne(): void
    {
        [$gateway, $instance] = $this->fakeGateway();
        $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
        $receipt = $gateway->directory . '/config-probe-resources.json';
        AtomicFile::writeJson($receipt, ['version' => 1, 'token' => str_repeat('a', 32), 'target' => $instance['docker'],
            'resources' => [['kind' => 'container', 'name' => 'baander-container-' . str_repeat('b', 32), 'id' => null]]]);
        $gateway->route($instance);
        self::assertFileDoesNotExist($receipt);
        self::assertStringContainsString($instance['hostname'], (string) file_get_contents($gateway->directory . '/routes.json'));
    }

    public function testGatewayReachesDockerThroughTheCallersSnapshotAfterTheConfiguringInstanceIsRemoved(): void
    {
        $executable = $this->gatewayDocker();
        $runner = new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
        $gateway = new Gateway($this->store, $runner);
        $instance = function (string $id) use ($executable): array {
            $snapshot = $this->root . '/' . $id . '/transport';
            mkdir($snapshot, 0700, true);
            return [
                'id' => $id,
                'hostname' => $id . '.baander.test',
                'project' => 'baander-' . $id,
                'docker' => new Target($executable, 'unix:///tmp/host-fixture-docker.sock', 'daemon', 'selected', $snapshot)->toArray(),
            ];
        };
        $configuring = $instance('preview-configuring');
        $remaining = $instance('preview-remaining');
        $gateway->configure($configuring, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
        mkdir($gateway->directory . '/tls', 0700, true);
        file_put_contents($gateway->directory . '/tls/cert.pem', 'certificate');
        file_put_contents($gateway->directory . '/tls/key.pem', 'private-key');
        // Removing a preview deletes its state directory, which holds its transport snapshot.
        rmdir($configuring['docker']['snapshotDirectory']);

        $gateway->start($remaining);
        $gateway->route($remaining, true);
        $routes = (string) file_get_contents($gateway->directory . '/routes.json')
            |> (static fn(string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(['preview-remaining.baander.test'], array_keys($routes));
        $gateway->remove($remaining);
        self::assertSame('{}', trim((string) file_get_contents($gateway->directory . '/routes.json')));
    }

    public function testGatewayRepinsItsImageWhenTheRecordedIdentityIsGone(): void
    {
        $executable = $this->gatewayDocker();
        $runner = new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
        $gateway = new Gateway($this->store, $runner);
        $instance = [
            'id' => 'persistent',
            'hostname' => 'baander.test',
            'project' => 'owned',
            'docker' => new Target($executable, 'unix:///tmp/host-fixture-docker.sock', 'daemon', 'selected', null)->toArray(),
        ];
        $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
        // A floating nginx tag pulled newer by another release orphans the recorded digest
        // and the daemon removes the unreferenced identity.
        file_put_contents($this->store->root . '/missing-images.json', json_encode(['nginx@sha256:original'], JSON_THROW_ON_ERROR));
        $gateway->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:replacement']]]);

        $record = $gateway->record();
        self::assertSame('nginx@sha256:replacement', $record['nginx_image']);
        $compose = json_decode((string) file_get_contents($gateway->directory . '/compose.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('nginx@sha256:replacement', $compose['services']['gateway']['image']);
    }

    public function testGatewayAccessLogRecordsTheNegotiatedTlsVersionAndGroup(): void
    {
        $configuration = new Gateway($this->store, $this->runner())
            ->render(['feature.baander.test' => ['upstream' => 'preview-frontend', 'maintenance' => false]]);
        self::assertSame(1, preg_match('/^log_format baander_json [^\n]+$/m', $configuration, $format));
        // nginx fills both variables from the handshake of the connection that carried the request.
        self::assertStringContainsString('"tls":"$ssl_protocol"', $format[0]);
        self::assertStringContainsString('"group":"$ssl_curve"', $format[0]);
        self::assertMatchesRegularExpression(
            '/server_name feature\.baander\.test;[^}]*access_log \/dev\/stdout baander_json;/',
            $configuration,
        );
    }

    public function testGatewayRequiresTheHybridKeyExchangeGroupForEveryServer(): void
    {
        $configuration = new Gateway($this->store, $this->runner())
            ->render(['feature.baander.test' => ['upstream' => 'preview-frontend', 'maintenance' => false]]);
        // Without "?" OpenSSL rejects a group it does not know, so nginx refuses the configuration
        // on a library that lacks the hybrid group instead of offering classical groups alone.
        $httpLevel = (string) strstr($configuration, 'server {', true);
        self::assertSame(1, preg_match_all('/^ssl_ecdh_curve (\S+);$/m', $httpLevel, $groupLists));
        self::assertStringStartsWith('*X25519MLKEM768/', $groupLists[1][0]);
        self::assertSame(
            1,
            substr_count($configuration, 'ssl_ecdh_curve'),
            'No server block overrides the http-level group list.',
        );
    }

    public function testGatewayRejectsForeignNetworkAndInvalidRoute(): void
    {
        $gateway = new Gateway($this->store, $this->runner());
        try {
            $gateway->render(['foreign.baander.app' => ['upstream' => 'owned-frontend', 'maintenance' => false]]);
            self::fail('Foreign hostname accepted');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('hostname', $error->getMessage());
        }
        $runner = new HostCommandExecutor(static fn(array $arguments): ProcessResult => new ProcessResult(
            0,
            null,
            false,
            false,
            '[{"Labels":{"app.baander.development.owner":"foreign"},"IPAM":{"Config":[{"Subnet":"172.20.0.0/24"}]}}]',
            '',
            0,
        ));
        $this->expectExceptionMessage('not owned');
        Gateway::ownedNetwork(
            new Client($runner, new Target('/fake/docker', 'unix:///tmp/host-fixture-docker.sock', 'daemon', 'selected', null), []),
            'network',
            'owned',
        );
    }
}
