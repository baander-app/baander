<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\DeploymentContainerRecipe;
use App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment;
use App\Shared\Infrastructure\Worker\RegisteredDeploymentStart;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeploymentContainerRecipeTest extends TestCase
{
    private const string BOOT = '0123456789abcdef0123456789abcdef';
    private const string IMAGE = 'sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    public function testDedicatedLogVolumePinsServiceAndBootWithoutAliasingMediaOrIpc(): void
    {
        $recipe = $this->recipe(['logVolume' => 'retained-worker-logs']);
        $arguments = $recipe->createArguments();
        self::assertContains('type=volume,src=retained-worker-logs,dst=/var/log/baander,volume-nocopy', $arguments);
        self::assertContains('BAANDER_LOG_DIR=/var/log/baander/control/' . self::BOOT, $arguments);
        self::assertSame([], $recipe->mediaMounts);
        self::assertNotSame($this->recipe()->fingerprint(), $recipe->fingerprint());
        $this->expectException(InvalidArgumentException::class);
        $this->recipe(['logVolume' => 'worker-ipc']);
    }

    public function testMediaCannotMountOverRetainedLogStorage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->recipe(['logVolume' => 'retained-worker-logs', 'mediaMounts' => [
            ['volume' => 'media', 'target' => '/var/log/baander/web', 'role' => 'derived', 'readOnly' => false],
        ]]);
    }

    public function testRelocatedApplicationCodeAndAncestorsCannotBeMountedOver(): void
    {
        foreach (['/opt', '/opt/baander', '/opt/baander/bin', '/opt/baander/vendor', '/opt/baander/var'] as $target) {
            try {
                $this->recipe(['appHome' => '/opt/baander', 'mediaMounts' => [
                    ['volume' => 'media', 'target' => $target, 'readOnly' => false, 'role' => 'derived'],
                ]]);
                self::fail('Application code mount was accepted: ' . $target);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('application code', $exception->getMessage());
            }
        }
    }

    public function testRelocatedWritableStorageIsAdmittedAndHomeParticipatesInFingerprint(): void
    {
        $recipe = $this->recipe(['appHome' => '/opt/baander', 'mediaMounts' => [
            ['volume' => 'media', 'target' => '/opt/baander/storage/audio', 'readOnly' => false, 'role' => 'derived'],
            ['volume' => 'state', 'target' => '/opt/baander/var/transcode_state', 'readOnly' => false, 'role' => 'derived'],
        ]]);
        self::assertCount(2, $recipe->mediaMounts);
        self::assertNotSame($this->recipe()->fingerprint(), $this->recipe(['appHome' => '/opt/baander'])->fingerprint());
    }

    public function testRuntimeConfigurationParticipatesInIdentityWithoutEnteringArgv(): void
    {
        $variables = ['APP_ENV' => 'prod', 'APP_SECRET' => 'test-only-secret'];
        $recipe = $this->recipe(['runtimeEnvironment' => new DeploymentRuntimeEnvironment($variables)]);
        $reordered = $this->recipe(['runtimeEnvironment' => new DeploymentRuntimeEnvironment(array_reverse($variables, true))]);
        self::assertSame($recipe->fingerprint(), $reordered->fingerprint());
        self::assertNotSame($this->recipe()->fingerprint(), $recipe->fingerprint());
        self::assertNotSame($recipe->fingerprint(), $this->recipe(['runtimeEnvironment' => new DeploymentRuntimeEnvironment([
            ...$variables, 'APP_SECRET' => 'rotated-test-only-secret',
        ])])->fingerprint());
        $arguments = $recipe->createArguments('/tmp/baander-private/env');
        self::assertContains('--env-file', $arguments);
        self::assertContains('/tmp/baander-private/env', $arguments);
        self::assertStringNotContainsString('test-only-secret', implode(' ', $arguments));
    }

    #[DataProvider('profileEnvironmentCases')]
    public function testProfileVariableAppearsOnceAcrossArgumentsAndEnvironmentFile(DeploymentProfile $profile, bool $inEnvironmentFile): void
    {
        $variables = ['APP_ENV' => 'prod'];
        if ($inEnvironmentFile) {
            $variables['BAANDER_DEPLOYMENT_PROFILE'] = $profile->toJson();
        }
        $environment = new DeploymentRuntimeEnvironment($variables);
        $recipe = $this->recipe(['runtimeEnvironment' => $environment, 'deploymentProfile' => $profile]);
        $environment->withFile(function (string $path) use ($recipe, $profile): void {
            $arguments = $recipe->createArguments($path);
            $entries = explode("\n", file_get_contents($path)) |> array_filter(...);
            foreach ($arguments as $index => $argument) {
                if ($argument === '--env') {
                    $entries[] = $arguments[$index + 1];
                }
            }
            $matching = array_values(array_filter($entries, static fn(string $entry): bool => str_starts_with($entry, 'BAANDER_DEPLOYMENT_PROFILE')));
            self::assertSame(['BAANDER_DEPLOYMENT_PROFILE=' . $profile->toJson()], $matching);
        });
    }

    /** @return iterable<string,array{DeploymentProfile,bool}> */
    public static function profileEnvironmentCases(): iterable
    {
        yield 'transcode profile in the environment file' => [new DeploymentProfile(), true];
        yield 'remux profile in the environment file' => [new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), true];
        yield 'remux profile from the recipe' => [new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), false];
    }

    public function testFingerprintFollowsTheDeploymentSettings(): void
    {
        $remux = $this->recipe(['deploymentProfile' => new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)]);
        self::assertSame($remux->fingerprint(), $this->recipe(['deploymentProfile' => new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)])->fingerprint());
        self::assertNotSame($remux->fingerprint(), $this->recipe(['deploymentProfile' => new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 3)])->fingerprint());
    }

    public function testPopulatedRuntimeConfigurationCannotSilentlyUseImageDefaults(): void
    {
        $recipe = $this->recipe(['runtimeEnvironment' => new DeploymentRuntimeEnvironment(['APP_ENV' => 'prod'])]);
        $this->expectException(InvalidArgumentException::class);
        $recipe->createArguments();
    }

    public function testRelativeEnvironmentFileIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->recipe()->createArguments('relative.env');
    }

    public function testCreateArgvPreservesCommandBytesAndExplicitIsolation(): void
    {
        $recipe = $this->recipe(['command' => ['/usr/local/bin/php', '/app/bin/worker.php', '--name=literal $(touch /tmp/unsafe);`echo unsafe`']]);
        self::assertSame([
            'container', 'create', '--pull=never', '--name', RegisteredDeploymentStart::containerName('recipe.baander.app', self::BOOT, DeploymentUnit::Control),
            '--network', 'none', '--oom-score-adj', '-500',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--cgroupns', 'private', '--restart', 'no',
            '--log-driver', 'local', '--log-opt', 'max-size=50m', '--log-opt', 'max-file=5',
            '--label', 'app.baander.worker.namespace=recipe.baander.app', '--label', 'app.baander.worker.boot-id=' . self::BOOT,
            '--label', 'app.baander.worker.role=control', '--env', 'BAANDER_WORKER_NAMESPACE=recipe.baander.app',
            '--env', 'BAANDER_WORKER_BOOT_ID=' . self::BOOT, '--env', 'BAANDER_WORKER_UNIT=control',
            '--env', 'BAANDER_DEPLOYMENT_PROFILE=' . (new DeploymentProfile())->toJson(),
            '--mount', 'type=volume,src=worker-ipc,dst=/run/baander-worker,volume-nocopy', '--entrypoint', '/usr/local/bin/php', self::IMAGE,
            '/app/bin/worker.php', '--name=literal $(touch /tmp/unsafe);`echo unsafe`',
        ], $recipe->createArguments());
    }

    public function testFingerprintIsDeterministicAndIncludesEveryConfigurationField(): void
    {
        $original = $this->recipe()->fingerprint();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $original);
        self::assertSame($original, $this->recipe()->fingerprint());
        foreach ([
            'namespace' => 'other.baander.app', 'bootId' => str_repeat('f', 32), 'daemonId' => 'other-daemon',
            'imageId' => 'sha256:' . str_repeat('f', 64), 'command' => ['/usr/local/bin/php', '/app/bin/other.php'],
            'unit' => DeploymentUnit::Execution, 'ipcVolume' => 'other-ipc', 'network' => 'worker-network',
        ] as $field => $value) {
            self::assertNotSame($original, $this->recipe([$field => $value])->fingerprint(), $field . ' must affect durable create identity.');
        }
        self::assertNotSame($this->recipe(['command' => ['/x', 'ab', 'c']])->fingerprint(), $this->recipe(['command' => ['/x', 'a', 'bc']])->fingerprint(), 'Argument boundaries are part of the fingerprint.');
    }

    public function testUnitsStartWithTheirKillOrderScoreAndNoResourceLimit(): void
    {
        foreach ([[DeploymentUnit::Control, '-500'], [DeploymentUnit::Execution, '300']] as [$unit, $score]) {
            $arguments = $this->recipe(['unit' => $unit])->createArguments();
            $position = array_search('--oom-score-adj', $arguments, true);
            self::assertNotFalse($position);
            self::assertSame($score, $arguments[$position + 1]);
            $limits = array_intersect($arguments, ['--memory', '--memory-swap', '--cpus', '--cpuset-cpus', '--cpu-shares', '--pids-limit']);
            self::assertSame([], array_values($limits));
        }
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('inspectedResources')]
    public function testInspectionMatchesOnlyAnUnlimitedContainerWithTheUnitScore(array $overrides, bool $matches): void
    {
        $unlimited = ['memory' => 0, 'memorySwap' => 0, 'nanoCpus' => 0, 'cpuQuota' => 0, 'cpuShares' => 0, 'pidsLimit' => null, 'cpuSet' => '', 'oomScoreAdj' => -500];
        $matched = $this->recipe()->matchesResources(array_replace($unlimited, $overrides));
        self::assertSame($matches, $matched);
    }

    /** @return iterable<string,array{array<string,mixed>,bool}> */
    public static function inspectedResources(): iterable
    {
        yield 'unlimited' => [[], true];
        yield 'zero PID limit' => [['pidsLimit' => 0], true];
        yield 'memory limit' => [['memory' => 67108864], false];
        yield 'swap limit' => [['memorySwap' => 67108864], false];
        yield 'CPU limit' => [['nanoCpus' => 1_000_000_000], false];
        yield 'CPU quota' => [['cpuQuota' => 100000], false];
        yield 'CPU weight' => [['cpuShares' => 512], false];
        yield 'PID limit' => [['pidsLimit' => 32], false];
        yield 'CPU set' => [['cpuSet' => '0'], false];
        yield 'default score' => [['oomScoreAdj' => 0], false];
        yield 'non-numeric PID limit' => [['pidsLimit' => false], false];
    }

    public function testInclusiveCommandBoundariesAreAccepted(): void
    {
        $minimum = $this->recipe(['command' => ['/x']]);
        self::assertSame(['/x'], $minimum->command);
        $maximum = $this->recipe(['command' => ['/' . str_repeat('x', 4095), str_repeat('x', 4096), str_repeat('x', 4096), str_repeat('x', 4096)]]);
        $lengths = array_map(strlen(...), $maximum->command);
        self::assertSame(16384, array_sum($lengths));
        self::assertCount(64, $this->recipe(['command' => ['/x', ...array_fill(0, 63, 'x')]])->command);
        self::assertSame(str_repeat('n', 128), $this->recipe(['network' => str_repeat('n', 128)])->network);
    }

    #[DataProvider('invalidFields')]
    public function testRejectsInvalidIdentityIsolationAndCommandBounds(string $field, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->recipe([$field => $value]);
    }

    /** @return iterable<string,array{string,mixed}> */
    public static function invalidFields(): iterable
    {
        yield 'namespace whitespace' => ['namespace', 'recipe baander.app'];
        yield 'boot uppercase' => ['bootId', str_repeat('A', 32)];
        yield 'relative application home' => ['appHome', 'opt/baander'];
        yield 'root application home' => ['appHome', '/'];
        yield 'traversal application home' => ['appHome', '/opt/../baander'];
        yield 'trailing slash application home' => ['appHome', '/opt/baander/'];
        yield 'empty daemon' => ['daemonId', ''];
        yield 'oversized daemon' => ['daemonId', str_repeat('d', 129)];
        yield 'mutable image tag' => ['imageId', 'baander.app:latest'];
        yield 'short image hash' => ['imageId', 'sha256:abcd'];
        yield 'uppercase image hash' => ['imageId', 'sha256:' . str_repeat('A', 64)];
        yield 'host network' => ['network', 'host'];
        yield 'case host network' => ['network', 'HOST'];
        yield 'container network' => ['network', 'container'];
        yield 'joined network' => ['network', 'container:other'];
        yield 'network option' => ['network', '--host'];
        yield 'oversized network' => ['network', str_repeat('n', 129)];
        yield 'invalid IPC volume' => ['ipcVolume', '/run/host'];
        yield 'no command' => ['command', []];
        yield 'relative executable' => ['command', ['php']];
        yield 'empty argument' => ['command', ['/x', '']];
        yield 'NUL argument' => ['command', ['/x', "bad\0argument"]];
        yield 'nonstring argument' => ['command', ['/x', 1]];
        yield 'unordered command' => ['command', [1 => '/x']];
        yield 'argument over limit' => ['command', ['/x', str_repeat('x', 4097)]];
        yield 'too many arguments' => ['command', ['/x', ...array_fill(0, 64, 'x')]];
        yield 'total over limit' => ['command', ['/' . str_repeat('x', 4095), str_repeat('x', 4096), str_repeat('x', 4096), str_repeat('x', 4096), 'x']];
    }

    /** @param array<string,mixed> $overrides */
    private function recipe(array $overrides = []): DeploymentContainerRecipe
    {
        return new DeploymentContainerRecipe(...array_replace([
            'appHome' => '/var/www/html', 'namespace' => 'recipe.baander.app', 'bootId' => self::BOOT, 'daemonId' => 'docker-daemon', 'imageId' => self::IMAGE,
            'command' => ['/usr/local/bin/php', '/app/bin/worker.php'], 'network' => 'none',
            'unit' => DeploymentUnit::Control, 'ipcVolume' => 'worker-ipc',
            'deploymentProfile' => new DeploymentProfile(),
        ], $overrides));
    }
}
