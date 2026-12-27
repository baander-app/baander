<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\DeploymentContainerRecipe;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\DockerWorkerContainment;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DockerWorkerContainmentTest extends TestCase
{
    private const string ID = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const string BOOT = '0123456789abcdef0123456789abcdef';

    public function testRetirementStopsAndCheckpointsTheExactContainerBeforeRemoval(): void
    {
        $recipe = new DeploymentContainerRecipe(
            namespace: 'worker.baander.app', bootId: self::BOOT, daemonId: 'daemon', imageId: 'sha256:' . str_repeat('a', 64),
            command: ['/usr/local/bin/php', '/app/bin/worker-supervisor.php'], network: 'private', unit: DeploymentUnit::Control,
            ipcVolume: 'private-ipc', appHome: '/app', deploymentProfile: new DeploymentProfile(), logVolume: 'retained-logs',
        );
        $inspection = self::inspection();
        $inspection['mounts'] = array_map(static fn(array $item): array => [
            'Type' => 'volume', 'Name' => $item[0], 'Driver' => 'local', 'Source' => '/volumes/' . $item[0], 'Destination' => $item[1], 'RW' => true,
        ], [['private-ipc', '/run/baander-worker'], ['retained-logs', '/var/log/baander']]);
        $calls = [];
        $agentId = str_repeat('f', 64);
        $containment = new DockerWorkerContainment(static function (array $arguments) use (&$calls, $inspection, $agentId): string {
            $calls[] = $arguments;
            if ($arguments[0] === 'volume') {
                $name = $arguments[4];
                // The lifecycle creates the IPC store tmpfs-backed; the retained log volume stays plain.
                // {{json .Options}} serializes Go maps with sorted keys, so the daemon reports the
                // tmpfs options in this order regardless of the creation argument order.
                $options = $name === 'private-ipc' ? ['device' => 'tmpfs', 'o' => 'size=16m', 'type' => 'tmpfs'] : null;
                return json_encode(['name' => $name, 'driver' => 'local', 'options' => $options, 'scope' => 'local', 'mountpoint' => '/volumes/' . $name], JSON_THROW_ON_ERROR);
            }
            return match ($arguments[1]) {
                'inspect' => json_encode($inspection, JSON_THROW_ON_ERROR),
                'ls' => $agentId,
                'exec' => '{"complete":true}',
                default => self::ID,
            };
        }, $recipe);
        $containment->retire(self::ID, $this->lease(), DeploymentUnit::Control);
        $containerCalls = array_values(array_filter($calls, static fn(array $arguments): bool => $arguments[0] === 'container'));
        self::assertSame(['inspect', 'stop', 'ls', 'exec', 'rm'], array_column($containerCalls, 1));
        // The checkpoint client starts from the agent's role ini, as the agent does.
        self::assertSame(['container', 'exec', $agentId, 'php', '-n', '-c', '/usr/local/etc/php/roles/log-agent.ini', '/app/bin/log-agent.php', '--checkpoint', self::ID, '--timeout=5'], $containerCalls[3]);
        self::assertContains('label=io.baander.log-namespace=worker.baander.app', $containerCalls[2]);
    }

    public function testMatchingSafeDeploymentRequiresSuccessfulExactIdRemoval(): void
    {
        $calls = [];
        $containment = new DockerWorkerContainment(static function (array $argv) use (&$calls): string {
            $calls[] = $argv;
            return count($calls) === 1 ? json_encode(self::inspection(), JSON_THROW_ON_ERROR) : self::ID . "\n";
        });
        $containment->retire(self::ID, $this->lease(), DeploymentUnit::Control);
        self::assertCount(2, $calls);
        self::assertSame(['container', 'inspect', '--format'], array_slice($calls[0], 0, 3));
        self::assertSame(self::ID, $calls[0][4]);
        self::assertStringContainsString('app.baander.worker.role', $calls[0][3]);
        self::assertStringNotContainsString('{{json .}}', $calls[0][3], 'Inspection must not expose the full environment or configuration.');
        self::assertSame(['container', 'rm', '--force', self::ID], $calls[1]);
    }

    public function testPrestartIsolationVerificationInspectsWithoutRemovalOrLease(): void
    {
        $calls = [];
        $containment = new DockerWorkerContainment(static function (array $argv) use (&$calls): string {
            $calls[] = $argv;
            self::assertSame('inspect', $argv[1], 'Verification cannot start or remove a container.');
            return json_encode(self::inspection(), JSON_THROW_ON_ERROR);
        });
        $containment->verifyIsolation(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
        self::assertCount(1, $calls);
        self::assertSame(self::ID, $calls[0][4]);
    }

    public function testDurableRemovalReconciliationAcceptsSuccessfulEmptyListing(): void
    {
        $calls = [];
        $containment = new DockerWorkerContainment(static function (array $argv) use (&$calls): string {
            $calls[] = $argv;
            return '';
        });
        $containment->reconcileRemoval(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
        self::assertSame([[
            'container', 'ls', '--all', '--no-trunc', '--filter', 'id=' . self::ID, '--format', '{{.ID}}',
        ]], $calls);
    }

    public function testDurableRemovalReconciliationRechecksIsolationAndRemovesRemainingContainer(): void
    {
        $calls = [];
        $containment = new DockerWorkerContainment(static function (array $argv) use (&$calls): string {
            $calls[] = $argv;
            return count($calls) === 2 ? json_encode(self::inspection(), JSON_THROW_ON_ERROR) : self::ID . "\n";
        });
        $containment->reconcileRemoval(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
        self::assertCount(3, $calls);
        self::assertSame('ls', $calls[0][1]);
        self::assertSame('inspect', $calls[1][1]);
        self::assertSame(self::ID, $calls[1][4]);
        self::assertSame(['container', 'rm', '--force', self::ID], $calls[2]);
    }

    #[DataProvider('invalidReconciliationListings')]
    public function testDurableRemovalReconciliationRejectsAmbiguousListingWithoutInspection(string $output): void
    {
        $calls = 0;
        $containment = new DockerWorkerContainment(static function (array $argv) use ($output, &$calls): string {
            ++$calls;
            self::assertSame('ls', $argv[1], 'Untrusted listing cannot progress to inspection or removal.');
            return $output;
        });
        try {
            $containment->reconcileRemoval(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
            self::fail('Ambiguous listing cannot reconcile removal.');
        } catch (RuntimeException) {
            self::assertSame(1, $calls);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function invalidReconciliationListings(): iterable
    {
        yield 'other ID' => [str_repeat('f', 64)];
        yield 'truncated ID' => [substr(self::ID, 0, 12)];
        yield 'multiple matching IDs' => [self::ID . "\n" . self::ID];
        yield 'extra ID' => [self::ID . "\n" . str_repeat('f', 64)];
        yield 'diagnostic text' => ['Cannot connect to the Docker daemon'];
    }

    #[DataProvider('reconciliationFailureSteps')]
    public function testDurableRemovalReconciliationTransportFailureStopsAtFailedStep(int $step): void
    {
        $original = new RuntimeException('pinned daemon command failed');
        $calls = 0;
        $containment = new DockerWorkerContainment(static function () use ($step, $original, &$calls): string {
            if (++$calls === $step) {
                throw $original;
            }
            return $calls === 2 ? json_encode(self::inspection(), JSON_THROW_ON_ERROR) : self::ID;
        });
        try {
            $containment->reconcileRemoval(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
            self::fail('Transport failure cannot reconcile removal.');
        } catch (RuntimeException $error) {
            self::assertSame($original, $error);
            self::assertSame($step, $calls);
        }
    }

    /** @return iterable<string,array{int}> */
    public static function reconciliationFailureSteps(): iterable
    {
        yield 'listing fails' => [1];
        yield 'inspection fails' => [2];
        yield 'removal fails' => [3];
    }

    #[DataProvider('unsafeInspections')]
    public function testDurableRemovalReconciliationNeverRemovesUnsafeRemainingContainer(string $field, mixed $value): void
    {
        $inspection = self::inspection();
        $inspection[$field] = $value;
        $calls = 0;
        $containment = new DockerWorkerContainment(static function (array $argv) use ($inspection, &$calls): string {
            ++$calls;
            self::assertNotSame('rm', $argv[1]);
            return $calls === 1 ? self::ID : json_encode($inspection, JSON_THROW_ON_ERROR);
        });
        try {
            $containment->reconcileRemoval(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
            self::fail('Unsafe remaining container cannot reconcile removal.');
        } catch (RuntimeException) {
            self::assertSame(2, $calls);
        }
    }

    #[DataProvider('unconfirmedRemovalOutputs')]
    public function testDurableRemovalReconciliationRequiresExactRemovalReceipt(string $output): void
    {
        $calls = 0;
        $containment = new DockerWorkerContainment(static function () use ($output, &$calls): string {
            return match (++$calls) {
                1 => self::ID,
                2 => json_encode(self::inspection(), JSON_THROW_ON_ERROR),
                default => $output,
            };
        });
        $this->expectException(RuntimeException::class);
        $containment->reconcileRemoval(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
    }

    #[DataProvider('invalidReconciliationIdentities')]
    public function testInvalidReconciliationIdentityNeverReachesDocker(string $containerId, string $namespace, string $bootId): void
    {
        $containment = new DockerWorkerContainment(static function (): string {
            self::fail('Invalid identity must not reach Docker.');
        });
        $this->expectException(InvalidArgumentException::class);
        $containment->reconcileRemoval($containerId, $namespace, $bootId, DeploymentUnit::Control);
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function invalidReconciliationIdentities(): iterable
    {
        yield 'unsafe ID' => ['--all', 'worker.baander.app', self::BOOT];
        yield 'unsafe namespace' => [self::ID, 'unsafe namespace', self::BOOT];
        yield 'unsafe boot ID' => [self::ID, 'worker.baander.app', 'unsafe'];
    }

    public function testPrestartIsolationVerificationRejectsWrongBoot(): void
    {
        $calls = 0;
        $containment = new DockerWorkerContainment(static function (array $argv) use (&$calls): string {
            ++$calls;
            self::assertSame('inspect', $argv[1]);
            return json_encode(self::inspection(), JSON_THROW_ON_ERROR);
        });
        try {
            $containment->verifyIsolation(self::ID, 'worker.baander.app', str_repeat('f', 32), DeploymentUnit::Control);
            self::fail('Wrong boot cannot pass prestart verification.');
        } catch (RuntimeException) {
            self::assertSame(1, $calls);
        }
    }

    public function testInvalidPrestartIdentityNeverReachesDocker(): void
    {
        $containment = new DockerWorkerContainment(static function (): string {
            self::fail('Invalid identity must be rejected before inspection.');
        });
        $this->expectException(InvalidArgumentException::class);
        $containment->verifyIsolation(self::ID, 'unsafe namespace', self::BOOT, DeploymentUnit::Control);
    }

    #[DataProvider('unsafeInspections')]
    public function testUnsafeIdentityOrIsolationNeverAttemptsRemoval(string $field, mixed $value): void
    {
        $inspection = self::inspection();
        $inspection[$field] = $value;
        $calls = 0;
        $containment = new DockerWorkerContainment(static function (array $argv) use ($inspection, &$calls): string {
            ++$calls;
            self::assertSame('inspect', $argv[1], 'Unsafe inspection must never progress to removal.');
            return json_encode($inspection, JSON_THROW_ON_ERROR);
        });
        try {
            $containment->retire(self::ID, $this->lease(), DeploymentUnit::Control);
            self::fail('Unsafe containment evidence must be rejected.');
        } catch (RuntimeException) {
            self::assertSame(1, $calls);
        }
    }

    /** @return iterable<string,array{string,mixed}> */
    public static function unsafeInspections(): iterable
    {
        yield 'wrong fixed unit' => ['role', 'execution'];
        yield 'restart enabled' => ['restart', 'always'];
        yield 'restart attempts' => ['retryCount', 1];
        yield 'other immutable ID' => ['id', str_repeat('f', 64)];
        yield 'other deployment' => ['namespace', 'other.baander.app'];
        yield 'other boot' => ['bootId', str_repeat('f', 32)];
        yield 'individual child role' => ['role', 'worker'];
        yield 'missing deployment role' => ['role', null];
        yield 'privileged' => ['privileged', true];
        yield 'untyped privilege' => ['privileged', 'false'];
        yield 'host PID namespace' => ['pidMode', 'host'];
        yield 'joined PID namespace' => ['pidMode', 'container:' . self::ID];
        yield 'host cgroup namespace' => ['cgroupnsMode', 'host'];
        yield 'unspecified cgroup namespace' => ['cgroupnsMode', ''];
        yield 'bind mount' => ['mounts', [['Type' => 'bind', 'Source' => '/var/run/docker.sock']]];
        yield 'configured binds' => ['binds', ['/var/run/docker.sock:/var/run/docker.sock']];
        yield 'tmpfs mount' => ['tmpfs', ['/run' => 'rw']];
        yield 'device' => ['devices', [['PathOnHost' => '/dev/sda']]];
        yield 'GPU device request' => ['deviceRequests', [['Driver' => 'nvidia']]];
        yield 'supplementary group' => ['groupAdd', ['485']];
        yield 'added capability' => ['capAdd', ['SYS_ADMIN']];
        yield 'no drops' => ['capDrop', []];
        yield 'partial drops' => ['capDrop', ['NET_ADMIN']];
        yield 'no privilege restriction' => ['securityOpt', []];
        yield 'disabled restriction' => ['securityOpt', ['no-new-privileges:false']];
        yield 'unconfined seccomp' => ['securityOpt', ['no-new-privileges', 'seccomp=unconfined']];
        yield 'unexpected field' => ['state', 'stopped'];
    }

    #[DataProvider('invalidInspectionOutputs')]
    public function testMalformedOrMissingInspectionCannotCountAsContainment(string $output): void
    {
        $calls = 0;
        $containment = new DockerWorkerContainment(static function (array $argv) use ($output, &$calls): string {
            ++$calls;
            self::assertSame('inspect', $argv[1]);
            return $output;
        });
        try {
            $containment->retire(self::ID, $this->lease(), DeploymentUnit::Control);
            self::fail('Malformed or absent evidence cannot prove containment.');
        } catch (RuntimeException) {
            self::assertSame(1, $calls);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function invalidInspectionOutputs(): iterable
    {
        yield 'absent container' => [''];
        yield 'invalid JSON' => ['{'];
        yield 'null' => ['null'];
        yield 'multiple containers' => ['[]'];
        $missing = self::inspection();
        unset($missing['devices']);
        yield 'missing policy field' => [json_encode($missing, JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('unconfirmedRemovalOutputs')]
    public function testRemovalMustConfirmExactlyTheKnownImmutableId(string $output): void
    {
        $calls = 0;
        $containment = new DockerWorkerContainment(static function () use ($output, &$calls): string {
            return ++$calls === 1 ? json_encode(self::inspection(), JSON_THROW_ON_ERROR) : $output;
        });
        $this->expectException(RuntimeException::class);
        $containment->retire(self::ID, $this->lease(), DeploymentUnit::Control);
    }

    /** @return iterable<string,array{string}> */
    public static function unconfirmedRemovalOutputs(): iterable
    {
        yield 'already absent' => [''];
        yield 'other container' => [str_repeat('f', 64)];
        yield 'short identifier' => [substr(self::ID, 0, 12)];
        yield 'additional output' => [self::ID . "\nother-container\n"];
    }

    #[DataProvider('failureSteps')]
    public function testExecutorFailurePropagatesOriginalException(int $step): void
    {
        $original = new RuntimeException('trusted command failed');
        $calls = 0;
        $containment = new DockerWorkerContainment(static function () use ($step, $original, &$calls): string {
            if (++$calls === $step) {
                throw $original;
            }
            return json_encode(self::inspection(), JSON_THROW_ON_ERROR);
        });
        try {
            $containment->retire(self::ID, $this->lease(), DeploymentUnit::Control);
            self::fail('Command failure cannot supply containment proof.');
        } catch (RuntimeException $error) {
            self::assertSame($original, $error);
            self::assertSame($step, $calls);
        }
    }

    /** @return iterable<string,array{int}> */
    public static function failureSteps(): iterable
    {
        yield 'inspect fails' => [1];
        yield 'removal fails' => [2];
    }

    public function testShortOrUserControlledIdNeverReachesExecutor(): void
    {
        $containment = new DockerWorkerContainment(static function (): string {
            self::fail('Invalid ID must not reach Docker.');
        });
        $this->expectException(InvalidArgumentException::class);
        $containment->retire('--all', $this->lease(), DeploymentUnit::Control);
    }

    public function testNullEmptyResourcesAndExplicitPrivilegeFlagAreAccepted(): void
    {
        $inspection = self::inspection();
        foreach (['mounts', 'binds', 'tmpfs', 'devices', 'deviceRequests', 'capAdd'] as $field) {
            $inspection[$field] = null;
        }
        $inspection['securityOpt'] = ['no-new-privileges:true'];
        $calls = 0;
        $containment = new DockerWorkerContainment(static function () use ($inspection, &$calls): string {
            return ++$calls === 1 ? json_encode($inspection, JSON_THROW_ON_ERROR) : self::ID;
        });
        $containment->retire(self::ID, $this->lease(), DeploymentUnit::Control);
        self::assertSame(2, $calls);
    }

    public function testTheIpcStoreMustBeTheAdmittedTmpfsVolumeWhileMediaVolumesStayPlain(): void
    {
        $recipe = new DeploymentContainerRecipe(
            namespace: 'worker.baander.app', bootId: self::BOOT, daemonId: 'daemon', imageId: 'sha256:' . str_repeat('a', 64),
            command: ['/usr/local/bin/php', '/app/bin/worker-supervisor.php'], network: 'private', unit: DeploymentUnit::Control,
            ipcVolume: 'private-ipc', appHome: '/app', deploymentProfile: new DeploymentProfile(), logVolume: 'retained-logs',
        );
        $inspection = self::inspection();
        $inspection['mounts'] = array_map(static fn(array $item): array => [
            'Type' => 'volume', 'Name' => $item[0], 'Driver' => 'local', 'Source' => '/volumes/' . $item[0], 'Destination' => $item[1], 'RW' => true,
        ], [['private-ipc', '/run/baander-worker'], ['retained-logs', '/var/log/baander']]);

        $isolate = static function (?array $ipcOptions, ?array $logOptions) use ($inspection, $recipe): DockerWorkerContainment {
            return new DockerWorkerContainment(static function (array $arguments) use ($inspection, $ipcOptions, $logOptions): string {
                if ($arguments[0] === 'volume') {
                    $name = $arguments[4];
                    $options = $name === 'private-ipc' ? $ipcOptions : $logOptions;
                    return json_encode(['name' => $name, 'driver' => 'local', 'options' => $options, 'scope' => 'local', 'mountpoint' => '/volumes/' . $name], JSON_THROW_ON_ERROR);
                }
                return json_encode($inspection, JSON_THROW_ON_ERROR);
            }, $recipe);
        };

        // The daemon reports options as a sorted-key Go map; the admitted set may be written
        // in creation order. Both orders identify the same tmpfs-backed store.
        $daemonOrder = ['device' => 'tmpfs', 'o' => 'size=16m', 'type' => 'tmpfs'];
        $creationOrder = ['type' => 'tmpfs', 'device' => 'tmpfs', 'o' => 'size=16m'];
        $isolate($daemonOrder, null)->verifyIsolation(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
        $isolate($creationOrder, null)->verifyIsolation(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);

        try {
            $isolate(null, null)->verifyIsolation(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
            self::fail('A disk-backed IPC store is not the admitted store.');
        } catch (RuntimeException $error) {
            self::assertSame('The worker IPC store requires its admitted tmpfs-backed local volume.', $error->getMessage());
        }

        try {
            $isolate($daemonOrder, ['type' => 'tmpfs'])->verifyIsolation(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control);
            self::fail('A media or log volume with driver options is not admitted.');
        } catch (RuntimeException $error) {
            self::assertSame('Media storage requires the admitted local volume without driver options.', $error->getMessage());
        }

        // A pre-tmpfs boot keeps its plain IPC store; retirement must still reconcile it.
        $isolate(null, null)->verifyIsolation(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control, retirement: true);
        $isolate($daemonOrder, null)->verifyIsolation(self::ID, 'worker.baander.app', self::BOOT, DeploymentUnit::Control, retirement: true);
    }

    /** @return array<string,mixed> */
    private static function inspection(): array
    {
        return ['id' => self::ID, 'namespace' => 'worker.baander.app', 'bootId' => self::BOOT, 'role' => 'control',
            'memory' => 0, 'memorySwap' => 0, 'nanoCpus' => 0, 'cpuQuota' => 0, 'cpuShares' => 0, 'pidsLimit' => null, 'cpuSet' => '', 'oomScoreAdj' => -500, 'restart' => 'no', 'retryCount' => 0,
            'privileged' => false, 'pidMode' => '', 'cgroupnsMode' => 'private', 'mounts' => [], 'mountRequests' => null, 'binds' => [], 'tmpfs' => [],
            'devices' => [], 'deviceRequests' => [], 'groupAdd' => null, 'capAdd' => [], 'capDrop' => ['ALL'], 'securityOpt' => ['no-new-privileges']];
    }

    private function lease(): DeploymentLease
    {
        return new DeploymentLease('worker.baander.app', self::BOOT, 7);
    }
}
