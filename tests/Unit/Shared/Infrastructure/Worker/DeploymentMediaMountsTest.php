<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\DeploymentContainerRecipe;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\DockerWorkerContainment;
use Baander\Core\MediaFolders;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DeploymentMediaMountsTest extends TestCase
{
    public function testUnavailableSourceStillAllowsSavedRecipeFingerprintAndRetirementIsolation(): void
    {
        $source = '/unavailable-media.baander.app';
        $mounts = self::mounts();
        $mounts[0] = ['source' => $source, 'target' => '/media/library', 'readOnly' => true, 'role' => 'source'];
        $recipe = self::recipe($mounts, 'local-development');
        self::assertSame($recipe->fingerprint(), self::recipe($mounts, 'local-development')->fingerprint());
        $containment = new DockerWorkerContainment(static function (array $arguments) use ($source): string {
            if ($arguments[0] === 'container' && $arguments[1] === 'rm') {
                return str_repeat('c', 64);
            }
            $inspection = self::inspection();
            $inspection['mounts'][0] = ['Type' => 'bind', 'Source' => $source, 'Destination' => '/media/library', 'RW' => false, 'Propagation' => 'rprivate'];
            return json_encode($arguments[0] === 'container' ? $inspection : self::volume($arguments[4]), JSON_THROW_ON_ERROR);
        }, $recipe);
        $containment->retire(str_repeat('c', 64), new DeploymentLease('worker.baander.app', str_repeat('a', 32), 1), DeploymentUnit::Control);
        $this->expectException(InvalidArgumentException::class);
        $containment->verifyAdmission(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
    }

    public function testUnavailableSourceCannotBeUsedForCreation(): void
    {
        $recipe = self::recipe([['source' => '/unavailable-media.baander.app', 'target' => '/media/library', 'readOnly' => true, 'role' => 'source']], 'local-development');
        $this->expectException(InvalidArgumentException::class);
        $recipe->createArguments();
    }

    public function testAuthorizedMountsProduceExplicitModesAndStableIdentity(): void
    {
        $mounts = self::mounts();
        $recipe = self::recipe($mounts);
        self::assertContains('type=volume,src=baander-source,dst=/media/library,readonly,volume-nocopy', $recipe->createArguments());
        self::assertContains('type=volume,src=baander-derived,dst=/var/www/html/storage,volume-nocopy', $recipe->createArguments());
        self::assertSame($recipe->fingerprint(), self::recipe(array_reverse($mounts))->fingerprint());
        $mounts[0]['volume'] = 'baander-replacement';
        self::assertNotSame($recipe->fingerprint(), self::recipe($mounts)->fingerprint());
        $mounts = self::mounts();
        $mounts[1]['role'] = 'source';
        $mounts[1]['readOnly'] = true;
        self::assertNotSame($recipe->fingerprint(), self::recipe($mounts)->fingerprint());
        $mounts = self::mounts();
        $mounts[1]['readOnly'] = true;
        $this->expectException(InvalidArgumentException::class);
        self::recipe($mounts);
    }

    /** @return iterable<string,array{string}> */
    public static function sourceMountPolicies(): iterable
    {
        yield 'production' => ['production'];
        yield 'local development' => ['local-development'];
    }

    #[DataProvider('sourceMountPolicies')]
    public function testBindContainmentChecksExactReadOnlySource(string $policy): void
    {
        $recipe = self::recipe(self::folderMounts('/tmp'), $policy);
        $calls = [];
        $containment = self::folderContainment($recipe, '/tmp', calls: $calls);
        $containment->verifyIsolation(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
        self::assertCount(3, $calls);
        self::assertStringContainsString('"mountRequests":{{json (index .HostConfig "Mounts")}}', $calls[0][3]);
        foreach ([['Source', '/var/tmp'], ['RW', true], ['RW', null], ['Type', 'volume'], ['Propagation', 'rshared'], ['Propagation', 'rslave'], ['Propagation', ''], ['Destination', '/media/other']] as [$key, $value]) {
            $containment = self::folderContainment($recipe, '/tmp', mount: [$key => $value]);
            self::assertIsolationRefused($containment, 'Bind substitution accepted: ' . $key . '=' . json_encode($value));
        }
    }

    /** Docker reports each of these binds as read-only and private. */
    #[DataProvider('sourceMountPolicies')]
    public function testBindThatLeavesAnInnerFileSystemWritableIsNeverAdmitted(string $policy): void
    {
        $recipe = self::recipe(self::folderMounts('/tmp'), $policy);
        foreach ([
            'read-only for the folder alone' => ['BindOptions' => ['Propagation' => 'rprivate']],
            'recursion lost where the kernel lacks it' => ['BindOptions' => ['Propagation' => 'rprivate', 'ReadOnlyForceRecursive' => false]],
            'inner file systems left writable' => ['BindOptions' => ['Propagation' => 'rprivate', 'ReadOnlyForceRecursive' => true, 'ReadOnlyNonRecursive' => true]],
            'inner file systems left out' => ['BindOptions' => ['Propagation' => 'rprivate', 'ReadOnlyForceRecursive' => true, 'NonRecursive' => true]],
            'shared propagation' => ['BindOptions' => ['Propagation' => 'rshared', 'ReadOnlyForceRecursive' => true]],
            'no options' => ['BindOptions' => null],
            'writable request' => ['ReadOnly' => false],
            'request for another folder' => ['Source' => '/srv/other'],
            'request for another target' => ['Target' => '/media/other'],
            'request for a volume' => ['Type' => 'volume'],
        ] as $label => $request) {
            self::assertIsolationRefused(self::folderContainment($recipe, '/tmp', request: $request), $label);
        }
        self::assertIsolationRefused(self::folderContainment($recipe, '/tmp', request: null), 'no request');
    }

    public function testAFolderOfTheHostIsAdmittedReadOnlyWithEverythingMountedInside(): void
    {
        $folder = '/tmp/Müsik & Film ' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($folder));
        try {
            $recipe = self::recipe(self::folderMounts($folder));
            self::assertContains('type=bind,src=' . $folder . ',dst=/media/library,readonly,bind-propagation=rprivate,bind-recursive=readonly', $recipe->createArguments());
            self::folderContainment($recipe, $folder)->verifyAdmission(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
        } finally {
            rmdir($folder);
        }
        self::assertNotSame($recipe->fingerprint(), self::recipe(self::folderMounts('/srv/music'))->fingerprint());
        self::assertNotSame($recipe->fingerprint(), self::recipe(self::mounts())->fingerprint());
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function unsafeFolders(): iterable
    {
        yield 'writable' => [['readOnly' => false]];
        yield 'writable derived storage' => [['role' => 'derived', 'readOnly' => false]];
        yield 'read-only derived storage' => [['role' => 'derived']];
        yield 'no path' => [['source' => null]];
        yield 'a second option' => [['propagation' => 'rshared']];
        foreach (['/', '/etc', '/usr/share/music', '/lib', '/proc/1/root', '/dev/shm', '/var', '/run', '/run/docker.sock', '/var/run/docker.sock', '/operator/credentials.json', '/var/www/html', '/var/www/html/storage',
            '/srv/../etc', '/srv//music', '/srv/music/', 'srv/music', '', '/srv/a,dst=/usr', '/srv/a:rw', '/srv/a"b', '/srv/a\\b', "/srv/a\nb", "/srv/a\0b", "/srv/\xff"] as $source) {
            yield 'source ' . json_encode($source, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) => [['source' => $source]];
        }
        foreach (['/media', '/mediathek', '/media/../etc', '/media/a b', '/srv/music', '/lib', '/lib64/music', '/opt/baander', '/storage/media', '/etc/ssl', '/run/secrets/music', '/run/baander-worker', '/tmp/music',
            '/var', '/var/log/baander', '/var/www/html', '/var/www/html/src', '/var/www/html/storage', '/var/www/html/storage/oauth', '/var/www/html/var/transcode_state'] as $target) {
            yield 'target ' . $target => [['target' => $target]];
        }
    }

    /** @param array<string,mixed> $changes */
    #[DataProvider('unsafeFolders')]
    public function testAFolderOfTheHostIsRefusedWritableOutsideMediaAndOverTheRuntime(array $changes): void
    {
        $mount = ['source' => '/srv/music', 'target' => '/media/music', 'readOnly' => true, 'role' => 'source'];
        self::assertSame([$mount], self::recipe([$mount])->mediaMounts);
        $this->expectException(InvalidArgumentException::class);
        self::recipe([array_replace($mount, $changes)]);
    }

    public function testAFolderTargetCannotCoverAnotherMount(): void
    {
        $folder = ['source' => '/srv/music', 'target' => '/media/library/music', 'readOnly' => true, 'role' => 'source'];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot overlap');
        self::recipe([...self::mounts(), $folder]);
    }

    /** The operator sees what Docker mounted at the path, so it tells a folder from what else the host has there. */
    #[DataProvider('sourceMountPolicies')]
    public function testASocketFileOrLinkInPlaceOfAFolderIsNeverMounted(string $policy): void
    {
        $directory = '/tmp/baander-source-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        $socket = stream_socket_server('unix://' . $directory . '/agent.sock');
        self::assertIsResource($socket);
        self::assertTrue(touch($directory . '/file'));
        self::assertTrue(symlink('/tmp', $directory . '/link'));
        try {
            foreach (['agent.sock', 'file', 'link', 'missing'] as $name) {
                $recipe = self::recipe(self::folderMounts($directory . '/' . $name), $policy);
                $containment = self::folderContainment($recipe, $directory . '/' . $name);
                foreach ([
                    'creation' => static fn (): array => $recipe->createArguments(),
                    'admission' => static fn () => $containment->verifyAdmission(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control),
                ] as $step => $attempt) {
                    try {
                        $attempt();
                        self::fail('Mounted at ' . $step . ': ' . $name);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString('existing canonical absolute directory', $error->getMessage());
                    }
                }
            }
        } finally {
            fclose($socket);
            array_map(unlink(...), [$directory . '/agent.sock', $directory . '/file', $directory . '/link']);
            rmdir($directory);
        }
    }

    public function testASavedFolderThatANewConfigurationMayNotNameIsStillRetired(): void
    {
        $folder = '/home/anna';
        self::assertNotNull(MediaFolders::problem($folder, '/var/www/html'));
        $recipe = self::recipe(self::folderMounts($folder));
        self::assertSame($recipe->fingerprint(), self::recipe(self::folderMounts($folder))->fingerprint());
        foreach (['as admitted' => [], 'without the recursion that admission asks for' => ['BindOptions' => ['Propagation' => 'rprivate']]] as $request) {
            $calls = [];
            $containment = self::folderContainment($recipe, $folder, request: $request, calls: $calls);
            $containment->retire(str_repeat('c', 64), new DeploymentLease('worker.baander.app', str_repeat('a', 32), 1), DeploymentUnit::Control);
            self::assertSame(['container', 'rm', '--force', str_repeat('c', 64)], $calls[array_key_last($calls)]);
        }
    }

    /** A saved boot is retired by comparing this identity, so it may gain no field and no change of a value. */
    public function testADeploymentWithoutFoldersKeepsItsIdentity(): void
    {
        $profile = new DeploymentProfile()->toJson();
        $identity = json_encode([
            'namespace' => 'worker.baander.app', 'bootId' => str_repeat('a', 32), 'daemonId' => 'daemon', 'imageId' => 'sha256:' . str_repeat('b', 64),
            'appHome' => '/var/www/html', 'command' => ['/usr/local/bin/php', '/var/www/html/bin/worker-supervisor.php'], 'network' => 'none', 'oomScoreAdj' => -500,
            'unit' => 'control', 'ipcVolume' => 'worker-ipc', 'sourceMountPolicy' => 'production', 'deploymentProfile' => $profile, 'runtimeEnvironment' => [],
            'mediaMounts' => [
                ['volume' => 'baander-source', 'target' => '/media/library', 'readOnly' => true, 'role' => 'source'],
                ['volume' => 'baander-derived', 'target' => '/var/www/html/storage', 'readOnly' => false, 'role' => 'derived'],
            ],
            'devices' => [], 'groups' => [], 'nvidiaGpus' => false, 'logVolume' => null,
        ], JSON_THROW_ON_ERROR);
        self::assertSame(hash('sha256', $identity), self::recipe(self::mounts())->fingerprint());
    }

    public function testDevelopmentBindRejectsWritableDerivedTraversalAndSymlinkSources(): void
    {
        $alias = '/tmp/baander-source-alias-' . bin2hex(random_bytes(8));
        self::assertTrue(symlink('/tmp', $alias));
        try {
            foreach ([['source' => '/tmp', 'readOnly' => false], ['source' => '/tmp', 'role' => 'derived', 'readOnly' => false],
                ['source' => '/tmp/../tmp'], ['source' => '/tmp/'], ['source' => $alias], ['source' => '/does-not-exist.baander.app']] as $changes) {
                $rejected = false;
                try {
                    self::recipe([array_replace(['source' => '/tmp', 'target' => '/media/library', 'readOnly' => true, 'role' => 'source'], $changes)], 'local-development')->createArguments();
                } catch (InvalidArgumentException) {
                    $rejected = true;
                }
                self::assertTrue($rejected);
            }
        } finally {
            unlink($alias);
        }
    }

    /** @param list<array<string,mixed>> $mounts */
    #[DataProvider('unsafeMounts')]
    public function testRejectsUnsafeTopology(array $mounts): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::recipe($mounts);
    }

    /** @return iterable<string,array{list<array<string,mixed>>}> */
    public static function unsafeMounts(): iterable
    {
        foreach ([
            'writable source' => ['readOnly' => false],
            'host path source' => ['volume' => '/srv/media'],
            'socket' => ['target' => '/var/run/docker.sock'],
            'code' => ['target' => '/var/www/html/src'],
            'root' => ['target' => '/'],
            'traversal' => ['target' => '/media/../etc'],
            'driver option' => ['driverOptions' => ['device' => '/srv/media']],
            'bind type' => ['type' => 'bind'],
        ] as $label => $changes) {
            yield $label => [[array_replace(self::mounts()[0], $changes)]];
        }
        yield 'media aliases IPC volume' => [[['volume' => 'worker-ipc', 'target' => '/media/library', 'readOnly' => true, 'role' => 'source']]];
        yield 'media shadows IPC path' => [[['volume' => 'media', 'target' => '/run/baander-worker', 'readOnly' => true, 'role' => 'source']]];
        yield 'overlapping targets' => [[...self::mounts(), ['volume' => 'nested', 'target' => '/media/library/nested', 'readOnly' => true, 'role' => 'source']]];
        yield 'same volume writable alias' => [[...self::mounts(), ['volume' => 'baander-source', 'target' => '/media/alias', 'readOnly' => false, 'role' => 'derived']]];
    }

    public function testIsolationMatchesEveryVolumeAndChecksLocalStorageBeforeAdmission(): void
    {
        $calls = [];
        $containment = new DockerWorkerContainment(static function (array $arguments) use (&$calls): string {
            $calls[] = $arguments;
            return json_encode($arguments[0] === 'container' ? self::inspection() : self::volume($arguments[4]), JSON_THROW_ON_ERROR);
        }, self::recipe(self::mounts()));
        $containment->verifyIsolation(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
        self::assertCount(4, $calls);
        self::assertSame(['volume', 'inspect'], array_slice($calls[1], 0, 2));
        self::assertSame(['volume', 'inspect'], array_slice($calls[2], 0, 2));
    }

    public function testIsolationRequiresTheCompiledContainerCacheTheRecipeNames(): void
    {
        $cache = ['Type' => 'volume', 'Name' => 'preset-kernel-cache', 'Driver' => 'local', 'Source' => '/var/lib/docker/volumes/preset-kernel-cache/_data',
            'Destination' => '/var/www/html/var/cache', 'RW' => true];
        $recipe = new DeploymentContainerRecipe('worker.baander.app', str_repeat('a', 32), 'daemon', 'sha256:' . str_repeat('b', 64), ['/usr/local/bin/php', '/var/www/html/bin/worker-supervisor.php'],
            'none', DeploymentUnit::Control, 'worker-ipc', '/var/www/html', new DeploymentProfile(), mediaMounts: self::mounts(), kernelCacheVolume: 'preset-kernel-cache');
        $docker = static fn (array $mounts): \Closure => static fn (array $arguments): string => json_encode(
            $arguments[0] === 'container' ? ['mounts' => $mounts] + self::inspection() : self::volume($arguments[4]),
            JSON_THROW_ON_ERROR,
        );
        $mounted = [...self::inspection()['mounts'], $cache];
        new DockerWorkerContainment($docker($mounted), $recipe)->verifyIsolation(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Container mounts do not match the admitted media topology.');
        new DockerWorkerContainment($docker(self::inspection()['mounts']), $recipe)->verifyIsolation(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
    }

    #[DataProvider('mismatchedStorage')]
    public function testIsolationRejectsUnadmittedMountsAndUnsafeLocalVolumes(string $kind): void
    {
        $containment = new DockerWorkerContainment(static function (array $arguments) use ($kind): string {
            $inspection = self::inspection();
            if ($arguments[0] === 'container') {
                match ($kind) {
                    'missing IPC mount' => array_pop($inspection['mounts']),
                    'read-only IPC mount' => $inspection['mounts'][2]['RW'] = false,
                    'wrong IPC volume' => $inspection['mounts'][2]['Name'] = 'foreign-ipc',
                    'memory limit' => $inspection['memory'] = 1,
                    'swap limit' => $inspection['memorySwap'] = -1,
                    'CPU limit' => $inspection['nanoCpus'] = 1000000000,
                    'CPU weight' => $inspection['cpuShares'] = 512,
                    'PID limit' => $inspection['pidsLimit'] = 64,
                    'CPU set' => $inspection['cpuSet'] = '1',
                    'default out-of-memory score' => $inspection['oomScoreAdj'] = 0,
                    'writable source' => $inspection['mounts'][0]['RW'] = true,
                    'different volume' => $inspection['mounts'][0]['Name'] = 'unlisted',
                    'bind mount' => $inspection['mounts'][0]['Type'] = 'bind',
                    'missing mount' => array_pop($inspection['mounts']),
                    'extra mount' => $inspection['mounts'][] = $inspection['mounts'][0],
                    'different target' => $inspection['mounts'][0]['Destination'] = '/media/other',
                    'source substitution' => $inspection['mounts'][0]['Source'] = '/srv/other',
                    default => null,
                };
                return json_encode($inspection, JSON_THROW_ON_ERROR);
            }
            $volume = self::volume($arguments[4]);
            match ($kind) {
                'driver options' => $volume['options'] = ['type' => 'none', 'o' => 'bind', 'device' => '/srv/source'],
                'remote driver' => $volume['driver'] = 'nfs',
                'global volume' => $volume['scope'] = 'global',
                default => null,
            };
            return json_encode($volume, JSON_THROW_ON_ERROR);
        }, self::recipe(self::mounts()));
        $this->expectException(RuntimeException::class);
        $containment->verifyIsolation(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
    }

    /** @return iterable<string,array{string}> */
    public static function mismatchedStorage(): iterable
    {
        foreach (['missing IPC mount', 'read-only IPC mount', 'wrong IPC volume', 'memory limit', 'swap limit', 'CPU limit', 'CPU weight', 'PID limit', 'CPU set', 'default out-of-memory score', 'writable source', 'different volume', 'bind mount', 'missing mount', 'extra mount', 'different target', 'source substitution', 'driver options', 'remote driver', 'global volume'] as $kind) {
            yield $kind => [$kind];
        }
    }

    /** @return array<string,mixed> */
    private static function inspection(): array
    {
        return [
            'id' => str_repeat('c', 64), 'namespace' => 'worker.baander.app', 'bootId' => str_repeat('a', 32),
            'role' => 'control', 'memory' => 0, 'memorySwap' => 0, 'nanoCpus' => 0, 'cpuQuota' => 0, 'cpuShares' => 0, 'pidsLimit' => null, 'cpuSet' => '', 'oomScoreAdj' => -500,
            'restart' => 'no', 'retryCount' => 0, 'privileged' => false, 'pidMode' => '', 'cgroupnsMode' => 'private',
            'capDrop' => ['ALL'], 'securityOpt' => ['no-new-privileges'],
            'mountRequests' => null, 'binds' => null, 'tmpfs' => null, 'devices' => null, 'deviceRequests' => null, 'groupAdd' => null, 'capAdd' => null,
            'mounts' => array_map(static fn (array $mount): array => [
                'Type' => 'volume', 'Name' => $mount['volume'], 'Driver' => 'local',
                'Source' => '/var/lib/docker/volumes/' . $mount['volume'] . '/_data',
                'Destination' => $mount['target'], 'RW' => !$mount['readOnly'],
            ], [...self::mounts(), ['volume' => 'worker-ipc', 'target' => '/run/baander-worker', 'readOnly' => false, 'role' => 'ipc']]),
        ];
    }

    /** @return array{name:string,driver:string,options:array<string,string>|null,scope:string,mountpoint:string} */
    private static function volume(string $name): array
    {
        // The lifecycle creates the IPC store on tmpfs; media volumes carry no driver options.
        return ['name' => $name, 'driver' => 'local', 'options' => $name === 'worker-ipc' ? ['device' => 'tmpfs', 'o' => 'size=16m', 'type' => 'tmpfs'] : null, 'scope' => 'local',
            'mountpoint' => '/var/lib/docker/volumes/' . $name . '/_data'];
    }

    /** @return list<array{volume:string,target:string,readOnly:bool,role:string}> */
    public static function mounts(): array
    {
        return [
            ['volume' => 'baander-source', 'target' => '/media/library', 'readOnly' => true, 'role' => 'source'],
            ['volume' => 'baander-derived', 'target' => '/var/www/html/storage', 'readOnly' => false, 'role' => 'derived'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function folderMounts(string $folder): array
    {
        return array_replace(self::mounts(), [['source' => $folder, 'target' => '/media/library', 'readOnly' => true, 'role' => 'source']]);
    }

    /**
     * Containment over a Docker daemon that reports the folder mounted as admitted, but for the given changes.
     *
     * @param array<string,mixed> $mount
     * @param ?array<string,mixed> $request
     * @param list<list<string>> $calls
     */
    private static function folderContainment(DeploymentContainerRecipe $recipe, string $folder, array $mount = [], ?array $request = [], array &$calls = []): DockerWorkerContainment
    {
        $inspection = self::inspection();
        $inspection['mounts'][0] = array_replace(['Type' => 'bind', 'Source' => $folder, 'Destination' => '/media/library', 'Mode' => '', 'RW' => false, 'Propagation' => 'rprivate'], $mount);
        $inspection['mountRequests'] = $request === null ? null : [
            ['Type' => 'volume', 'Source' => 'baander-derived', 'Target' => '/var/www/html/storage', 'VolumeOptions' => ['NoCopy' => true]],
            array_replace(['Type' => 'bind', 'Source' => $folder, 'Target' => '/media/library', 'ReadOnly' => true,
                'BindOptions' => ['Propagation' => 'rprivate', 'ReadOnlyForceRecursive' => true]], $request),
        ];
        return new DockerWorkerContainment(static function (array $arguments) use ($inspection, &$calls): string {
            $calls[] = $arguments;
            return match (true) {
                $arguments[0] === 'volume' => json_encode(self::volume($arguments[4]), JSON_THROW_ON_ERROR),
                $arguments[1] === 'rm' => $arguments[3],
                default => json_encode($inspection, JSON_THROW_ON_ERROR),
            };
        }, $recipe);
    }

    private static function assertIsolationRefused(DockerWorkerContainment $containment, string $label): void
    {
        $refused = false;
        try {
            $containment->verifyIsolation(str_repeat('c', 64), 'worker.baander.app', str_repeat('a', 32), DeploymentUnit::Control);
        } catch (RuntimeException) {
            $refused = true;
        }
        self::assertTrue($refused, 'Admitted: ' . $label);
    }

    /** @param list<array<string,mixed>> $mounts */
    public static function recipe(array $mounts, string $sourceMountPolicy = 'production'): DeploymentContainerRecipe
    {
        return new DeploymentContainerRecipe('worker.baander.app', str_repeat('a', 32), 'daemon', 'sha256:' . str_repeat('b', 64), ['/usr/local/bin/php', '/var/www/html/bin/worker-supervisor.php'], 'none', DeploymentUnit::Control, 'worker-ipc', '/var/www/html', new DeploymentProfile(), mediaMounts: $mounts, sourceMountPolicy: $sourceMountPolicy);
    }
}
