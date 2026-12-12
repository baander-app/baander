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
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\CommandFailure;
use Baander\DevEnvironment\Host\ProcessEnvironment;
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

    public function testGatewayOwnsNetworkAndRestoresConfigurationWhenReloadFails(): void
    {
        $failureFlag = $this->store->root . '/reload-fails';
        $executable = $this->root . '/host-gateway-docker';
        file_put_contents($executable, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], "
            . var_export($this->store->root, true) . ", ...array_slice(\$_SERVER['argv'], 1)];\nrequire "
            . var_export(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/host-gateway-docker.php', true) . ";\n");
        chmod($executable, 0700);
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

    public function testGatewayReachesDockerThroughTheCallersSnapshotAfterTheConfiguringInstanceIsRemoved(): void
    {
        $executable = $this->root . '/host-gateway-docker';
        file_put_contents($executable, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], "
            . var_export($this->store->root, true) . ", ...array_slice(\$_SERVER['argv'], 1)];\nrequire "
            . var_export(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/host-gateway-docker.php', true) . ";\n");
        chmod($executable, 0700);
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
        $executable = $this->root . '/host-gateway-docker';
        file_put_contents($executable, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], "
            . var_export($this->store->root, true) . ", ...array_slice(\$_SERVER['argv'], 1)];\nrequire "
            . var_export(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/host-gateway-docker.php', true) . ";\n");
        chmod($executable, 0700);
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
