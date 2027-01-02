<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Resources\ResourceLedger;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Release\ReleaseBuilder;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\Tests\Support\ImageRecordingRunner;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\ProcessResult;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DevelopmentImagePinsTest extends TestCase
{
    private string $root;
    private string $docker;
    private ImageRecordingRunner $runner;
    private ReleaseBuilder $builder;
    /** @var array<string,mixed> */
    private array $instance;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-pins-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/source', 0700, true);
        $runner = new DevelopmentCommandExecutor();
        $runner->execute(['git', 'init', '-b', 'master', $this->root . '/source']);
        file_put_contents($this->root . '/source/code.php', '<?php');
        file_put_contents($this->root . '/source/Dockerfile', 'ARG APP_HOME');
        mkdir($this->root . '/source/packages/baander-configuration/resources', 0700, true);
        file_put_contents($this->root . '/source/packages/baander-configuration/resources/application-layout.json', '{"version":1,"root":"/srv/baander"}');
        $this->docker = $this->root . '/docker';
        copy(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/development-image-docker.php', $this->docker);
        chmod($this->docker, 0700);
        $this->runner = new ImageRecordingRunner($this->docker);
        $store = new InstanceStateStore($this->root . '/state');
        $this->instance = [
            'id' => 'preview-0123456789abcdef',
            'kind' => 'preview',
            'project' => 'owned-project',
            'worktree' => $this->root . '/source',
            'docker' => DevelopmentCommandExecutor::target($this->docker, 'owned', 'daemon'),
        ];
        $store->save($this->instance['id'], $this->instance);
        AtomicFile::writeJson($store->directory($this->instance['id']) . '/env.json', ['APP_SECRET' => 'fixture']);
        $this->builder = new ReleaseBuilder($store, $this->runner, ToolingConfiguration::resolve(['images' => ['developmentRedis' => ['reference' => 'registry.baander.app/redis:new']]]));
    }

    protected function tearDown(): void
    {
        new DevelopmentCommandExecutor()->execute(['rm', '-rf', '--', $this->root]);
    }

    public function testEveryFinalImageAndBuildTagIsUniquePerSnapshot(): void
    {
        $first = $this->builder->prepare($this->instance);
        $second = $this->builder->prepare($this->instance);
        self::assertCount(8, $first['image_pins']);
        foreach ($first['image_pins'] as $key => $pin) {
            self::assertArrayNotHasKey($key, $first);
            self::assertArrayNotHasKey($key, $second);
            self::assertStringContainsString('owned-project-' . basename($first['source']), $pin);
            self::assertNotSame($pin, $second['image_pins'][$key]);
            self::assertContains([$this->docker, '--host', 'unix:///var/run/docker.sock', 'image', 'tag', $first['images'][$key]['resolvedId'], $pin], $this->runner->calls);
        }
        foreach ([$first, $second] as $release) {
            self::assertSame(['version' => 1, 'root' => '/srv/baander'], $release['layout']);
            self::assertContains(
                [$this->docker, '--host', 'unix:///var/run/docker.sock', 'image', 'inspect', '--format', '{{.Id}}', 'baander-development-postgres:' . $release['revision'] . '-' . basename($release['source'])],
                $this->runner->calls,
            );
        }
        self::assertTrue((bool) array_filter(
            $this->runner->calls,
            static fn(array $args): bool => in_array('cp', $args, true) && in_array($first['source'] . '/.', $args, true),
        ));
    }

    /** The release keeps its source and its other images, so what was written for it still holds. */
    public function testLostImagesAreBuiltAgainFromTheSavedSource(): void
    {
        $this->instance['kind'] = 'persistent';
        $this->instance['release'] = DevelopmentCommandExecutor::release(['redis_image' => 'previous-redis'], $this->instance);
        $release = $this->builder->prepare($this->instance, ['revision' => 'built', 'source' => $this->root . '/source']);
        $lost = ['app_image', 'postgres_image', 'pooler_image', 'nginx_image', 'redis_image'];
        $release = [...$release, 'images' => array_map(static fn(array $image): array => [...$image, 'resolvedId' => 'gone-' . $image['resolvedId']], $release['images'])];
        $before = count($this->runner->calls);
        $rebuilt = $this->builder->rebuild($this->instance, $release, $lost);

        $calls = array_map(static fn(array $call): array => array_slice($call, 3), array_slice($this->runner->calls, $before));
        $builds = array_values(array_filter($calls, static fn(array $call): bool => $call[0] === 'build'));
        self::assertCount(2, $builds, 'The data and the pooler share one image.');
        self::assertContains('production', $builds[0]);
        self::assertContains($this->root . '/source/docker/postgres/Dockerfile', $builds[1]);
        self::assertSame([], array_filter($calls, static fn(array $call): bool => $call[0] === 'cp'), 'The saved source has the built assets.');
        foreach ($release['images'] as $key => $image) {
            in_array($key, $lost, true)
                ? self::assertStringStartsWith('sha256:', $rebuilt['images'][$key]['resolvedId'])
                : self::assertSame($image, $rebuilt['images'][$key]);
        }
        foreach ($lost as $key) {
            self::assertContains(['image', 'tag', $rebuilt['images'][$key]['resolvedId'], $rebuilt['image_pins'][$key]], $calls);
        }
        self::assertSame($rebuilt['images']['postgres_image']['resolvedId'], $rebuilt['images']['pooler_image']['resolvedId']);
        self::assertSame(
            [$rebuilt['images']['postgres_image']['resolvedId'], $rebuilt['images']['redis_image']['resolvedId']],
            [$rebuilt['effective']['postgres_image'], $rebuilt['effective']['redis_image']],
        );
        self::assertSame([$release['revision'], $release['source'], $release['sourceDigest']], [$rebuilt['revision'], $rebuilt['source'], $rebuilt['sourceDigest']]);
    }

    public function testDefaultPostgresIsBuiltFromSelectedSourceInsteadOfPulled(): void
    {
        $release = $this->builder->prepare($this->instance);
        self::assertTrue((bool) array_filter($this->runner->calls, static fn(array $args): bool => in_array($release['source'] . '/docker/postgres/Dockerfile', $args, true)));
        self::assertNotContains([$this->docker, '--host', 'unix:///var/run/docker.sock', 'pull', 'baander-database:latest'], $this->runner->calls);
    }

    public function testDefaultPostgresIsBuiltOnceForDatabaseAndPoolerRoles(): void
    {
        $release = $this->builder->prepare($this->instance);
        $builds = array_values(array_filter(
            $this->runner->calls,
            static fn(array $args): bool => in_array('build', $args, true) && in_array($release['source'] . '/docker/postgres/Dockerfile', $args, true),
        ));
        // One export must serve both database roles: every docker build export receives a
        // fresh attestation index digest, so a second build of the shared tag would orphan
        // the identity recorded for the first role before it can be pinned.
        self::assertCount(1, $builds);
        self::assertSame($release['images']['postgres_image']['resolvedId'], $release['images']['pooler_image']['resolvedId']);
        self::assertFalse($release['image_selections']['postgres_image']['retained']);
        self::assertFalse($release['image_selections']['pooler_image']['retained']);
    }

    public function testExplicitPostgresPreferencePullsTheSelectedSource(): void
    {
        $builder = new ReleaseBuilder(new InstanceStateStore($this->root . '/state'), $this->runner, ToolingConfiguration::resolve([
            'images' => ['postgres' => ['reference' => 'registry.baander.app/postgres:qualification']],
        ]));
        $release = $builder->prepare($this->instance);
        self::assertContains([$this->docker, '--host', 'unix:///var/run/docker.sock', 'pull', 'registry.baander.app/postgres:qualification'], $this->runner->calls);
        self::assertSame('registry.baander.app/postgres:qualification', $release['image_selections']['postgres_image']['reference']);
        self::assertFalse((bool) array_filter($this->runner->calls, static fn(array $args): bool => in_array($release['source'] . '/docker/postgres/Dockerfile', $args, true)));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnImagePinnedByDigestIsPulledOnlyWhenTheDaemonDoesNotHoldIt(bool $held): void
    {
        $gateway = 'registry.baander.app/gateway:new@sha256:' . str_repeat('a', 64);
        $this->runner->missing = $held ? [] : [$gateway];
        $builder = new ReleaseBuilder(new InstanceStateStore($this->root . '/state'), $this->runner, ToolingConfiguration::resolve([
            'images' => ['nginx' => ['reference' => $gateway]],
        ]));
        $release = $builder->prepare($this->instance);
        self::assertSame(!$held, in_array([$this->docker, '--host', 'unix:///var/run/docker.sock', 'pull', $gateway], $this->runner->calls, true));
        self::assertSame($gateway, $release['image_selections']['nginx_image']['reference']);
    }

    public function testExistingStorageImagesOverrideNewBuildBeforePinning(): void
    {
        $this->instance['release'] = DevelopmentCommandExecutor::release(['postgres_image' => 'previous-postgres', 'pooler_image' => 'previous-pooler', 'redis_image' => 'previous-redis'], $this->instance);
        $release = $this->builder->prepare($this->instance);
        self::assertSame('previous-postgres', $release['images']['postgres_image']['resolvedId']);
        // The pooler runs from this release's database image while data keeps its retained one.
        self::assertNotSame('previous-pooler', $release['images']['pooler_image']['resolvedId']);
        self::assertFalse($release['image_selections']['pooler_image']['retained']);
        self::assertSame('previous-redis', $release['images']['redis_image']['resolvedId']);
        self::assertSame($release['image_pins']['redis_image'], $release['images']['redis_image']['reference']);
        self::assertTrue($release['image_selections']['redis_image']['retained']);
        self::assertNotContains([$this->docker, '--host', 'unix:///var/run/docker.sock', 'pull', 'registry.baander.app/redis:new'], $this->runner->calls);
        self::assertSame('registry.baander.app/redis:new', $release['image_selections']['redis_image']['reference']);
        $this->instance['postgres_image'] = 'adopted-postgres';
        $this->instance['redis_image'] = 'adopted-redis';
        $release = $this->builder->prepare($this->instance);
        self::assertSame('adopted-postgres', $release['images']['postgres_image']['resolvedId']);
        self::assertSame('adopted-redis', $release['images']['redis_image']['resolvedId']);
        // Both identities were looked up in the daemon before being kept.
        foreach (['adopted-postgres', 'adopted-redis'] as $image) {
            self::assertContains([$this->docker, '--host', 'unix:///var/run/docker.sock', 'image', 'inspect', '--format', '{{.Id}}', $image], $this->runner->calls);
        }
        self::assertTrue($release['image_selections']['postgres_image']['retained']);
        self::assertTrue($release['image_selections']['redis_image']['retained']);
        self::assertSame('adopted-postgres', $release['effective']['postgres_image']);
        self::assertSame('adopted-redis', $release['effective']['redis_image']);
    }

    /** @return iterable<string,array{bool}> */
    public static function lostStorageIdentities(): iterable
    {
        yield 'recorded on the instance' => [true];
        yield 'recorded only on the previous release' => [false];
    }

    #[DataProvider('lostStorageIdentities')]
    public function testStorageImagesTheDaemonLostAreReplacedByTheReleaseImages(bool $onInstance): void
    {
        $this->instance['release'] = DevelopmentCommandExecutor::release(['postgres_image' => 'lost-postgres', 'redis_image' => 'lost-redis'], $this->instance);
        if ($onInstance) {
            $this->instance['postgres_image'] = 'lost-postgres';
            $this->instance['redis_image'] = 'lost-redis';
        }
        // A stopped instance holds no container on its images, so the daemon can lose them.
        $this->runner->missing = ['lost-postgres', 'lost-redis'];
        $release = $this->builder->prepare($this->instance);

        // PostgreSQL continues on the database image this release builds for the pooler.
        self::assertSame($release['images']['pooler_image']['resolvedId'], $release['images']['postgres_image']['resolvedId']);
        self::assertCount(1, array_filter(
            $this->runner->calls,
            static fn(array $args): bool => in_array('build', $args, true) && in_array($release['source'] . '/docker/postgres/Dockerfile', $args, true),
        ));
        // Redis continues on the configured image, pulled as for an instance without data.
        self::assertContains([$this->docker, '--host', 'unix:///var/run/docker.sock', 'pull', 'registry.baander.app/redis:new'], $this->runner->calls);
        self::assertSame('registry.baander.app/redis:new', $release['images']['redis_image']['reference']);
        foreach (['postgres_image' => 'lost-postgres', 'redis_image' => 'lost-redis'] as $key => $lost) {
            self::assertNotSame($lost, $release['images'][$key]['resolvedId']);
            self::assertFalse($release['image_selections'][$key]['retained']);
            self::assertSame($release['images'][$key]['resolvedId'], $release['image_selections'][$key]['id']);
            // Activation records the effective identity on the instance.
            self::assertSame($release['images'][$key]['resolvedId'], $release['effective'][$key]);
            self::assertContains([$this->docker, '--host', 'unix:///var/run/docker.sock', 'image', 'tag', $release['images'][$key]['resolvedId'], $release['image_pins'][$key]], $this->runner->calls);
        }
    }

    public function testOnlyTheStorageImageTheDaemonLostIsReplaced(): void
    {
        $this->instance['postgres_image'] = 'kept-postgres';
        $this->instance['redis_image'] = 'lost-redis';
        $this->runner->missing = ['lost-redis'];
        $release = $this->builder->prepare($this->instance);
        self::assertSame('kept-postgres', $release['images']['postgres_image']['resolvedId']);
        self::assertTrue($release['image_selections']['postgres_image']['retained']);
        self::assertSame('kept-postgres', $release['effective']['postgres_image']);
        self::assertNotSame('lost-redis', $release['images']['redis_image']['resolvedId']);
        self::assertFalse($release['image_selections']['redis_image']['retained']);
        self::assertSame($release['images']['redis_image']['resolvedId'], $release['effective']['redis_image']);
    }

    public function testFailedFrontendIsRemovedAndNeverStartsAppBuild(): void
    {
        $this->runner->frontendExit = '1';
        try {
            $this->builder->prepare($this->instance);
            self::fail('Expected frontend build failure');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('Frontend build failed', $error->getMessage());
            self::assertFileDoesNotExist($this->root . '/resource.json');
            self::assertSame([], glob($this->root . '/state/*/builds/*-frontend-resources.json'));

            self::assertFalse((bool) array_filter($this->runner->calls, static fn(array $args): bool => in_array('dev-runtime', $args, true)));
        }
    }

    public function testInterruptedFrontendCreationStillRemovesNamedContainer(): void
    {
        $this->runner->interruptCreate = true;
        try {
            $this->builder->prepare($this->instance);
            self::fail('Expected interrupted creation');
        } catch (CommandFailure $error) {
            self::assertSame(9, $error->getCode());
            $creates = array_values(array_filter($this->runner->calls, static fn(array $args): bool => in_array('create', $args, true)));
            self::assertCount(1, $creates);
            $name = $creates[0][array_search('--name', $creates[0], true) + 1];
            self::assertFileDoesNotExist($this->root . '/resource.json');
            $calls = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->root . '/resource-calls.jsonl', FILE_IGNORE_NEW_LINES));
            self::assertContains(['rm', '--force', '--volumes', '--', hash('sha256', $name)], $calls);
            self::assertSame([], glob($this->root . '/state/*/builds/*-frontend-resources.json'));

        }
    }

    public function testFailedFrontendCleanupRetainsIdentityForIndependentRecovery(): void
    {
        $this->runner->frontendExit = '1';
        file_put_contents($this->root . '/fail-remove', '1');
        try {
            $this->builder->prepare($this->instance);
            self::fail('Expected frontend and cleanup failure');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Frontend build failed', $error->getMessage());
            self::assertStringContainsString('removal denied', $error->getMessage());
            $receipts = glob($this->root . '/state/*/builds/*-frontend-resources.json');
            self::assertCount(1, $receipts);
            $receipt = AtomicFile::readJson($receipts[0]);
            $resource = $receipt['resources'][0];
            self::assertSame(hash('sha256', $resource['name']), $resource['id']);
            self::assertEquals($this->instance['docker'], $receipt['target']);
            self::assertFileExists($this->root . '/resource.json');
            unlink($this->root . '/fail-remove');
            $report = ResourceLedger::recover($receipts[0], ProcessEnvironment::clean(), 10);
            self::assertTrue($report->successful(), $report->message());
            self::assertFileDoesNotExist($this->root . '/resource.json');
            self::assertFileDoesNotExist($receipts[0]);
        }
    }
}
