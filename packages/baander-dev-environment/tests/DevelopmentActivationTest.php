<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Release\ReleaseBuilder;
use Baander\DevEnvironment\Release\Updater;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\Runtime\Database;
use Baander\DevEnvironment\Runtime\Libraries;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\Worker\WorkerDeployment;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DevelopmentActivationTest extends TestCase
{
    private string $root;
    private InstanceStateStore $store;
    private Updater $updater;
    /** @var array<string,mixed> */
    private array $instance;
    /** @var array<string,mixed> */
    private array $old;
    /** @var array<string,mixed> */
    private array $new;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-activation-' . bin2hex(random_bytes(8));
        $this->store = new InstanceStateStore($this->root);
        PrivateDirectory::prepare($this->root);
        $executable = $this->root . '/activation-docker';
        file_put_contents($executable, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], "
            . var_export($this->root, true) . ", ...array_slice(\$_SERVER['argv'], 1)];\nrequire "
            . var_export(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/activation-gateway-docker.php', true) . ";\n");
        chmod($executable, 0700);
        $runner = new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
        $this->old = [
            'revision' => 'old',
            'postgres_image' => 'recorded-postgres',
            'redis_image' => 'recorded-redis',
            'nginx_image' => 'nginx',
        ];
        $this->new = [
            'revision' => 'new',
            'postgres_image' => 'candidate-postgres',
            'redis_image' => 'candidate-redis',
            'nginx_image' => 'nginx',
            'app_image' => 'app',
        ];
        $this->instance = [
            'id' => 'persistent',
            'kind' => 'persistent',
            'repository' => '/disposable/remote',
            'project' => 'activation-test',
            'hostname' => 'baander.test',
            'compose_file' => '/disposable/compose.json',
            'docker' => DevelopmentCommandExecutor::target($executable, 'owned', 'daemon'),
            'phase' => 'ready',
            'running_revision' => 'old',
            'release' => $this->old,
            'readiness' => ['web_ready' => true],
            'initialization' => 'complete',
        ];
        $this->old = DevelopmentCommandExecutor::release($this->old, $this->instance);
        $this->new = DevelopmentCommandExecutor::release($this->new, $this->instance);
        $this->instance['release'] = $this->old;
        $this->store->save('persistent', $this->instance);
        $this->store->setEnabled('persistent', true);
        $this->updater = new class ($this->store, $runner) extends Updater {
            public function head(array $instance): string
            {
                return 'new';
            }
        };
        $this->updater->builder = $this->createStub(ReleaseBuilder::class);
        $this->updater->builder->method('prepare')->willReturnCallback(fn(): array => $this->new);
        $this->updater->runtime = $this->createStub(ComposeRuntime::class);
        $this->updater->runtime->method('write')->willReturnCallback(static fn(array $instance, array $release): array => $instance);
        $this->updater->runtime->method('ready')->willReturn(['web_ready' => true]);
        $this->updater->runtime->method('running')->willReturn(true);
        $this->updater->workers = $this->createStub(WorkerDeployment::class);
        $this->updater->workers->method('running')->willReturn(true);
        $this->updater->database = $this->createStub(Database::class);
        $this->updater->database->method('inspect')->willReturn(['fresh' => false, 'pending' => ['next']]);
        $this->updater->database->method('checkpoint')->willReturn(['target_revision' => 'new', 'verified' => false]);
        $this->updater->database->method('rehearse')->willReturn(['target_revision' => 'new', 'verified' => true]);
        $this->updater->gateway->configure($this->instance, $this->new);
        mkdir($this->updater->gateway->directory . "/tls");
        file_put_contents($this->updater->gateway->directory . "/tls/cert.pem", "fixture");
        file_put_contents($this->updater->gateway->directory . "/tls/key.pem", "fixture");
    }

    protected function tearDown(): void
    {
        Collector::remove($this->root);
    }

    public function testExistingDatabaseStartupReconcilesPersistedLibrariesWithoutInitialization(): void
    {
        $this->instance['libraries'] = [[
            'slug' => 'music', 'name' => 'Music', 'type' => 'music',
            'source' => '/host/music', 'target' => '/media/music',
        ]];
        $this->new['effective']['libraries'] = $this->instance['libraries'];
        $this->store->save('persistent', $this->instance);
        $database = $this->createMock(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => []]);
        $database->expects(self::never())->method('migrate');
        $this->updater->database = $database;
        $runner = $this->createMock(DevelopmentCommandExecutor::class);
        $runner->expects(self::exactly(2))->method('run')->willReturnCallback(static function (ProcessSpec $command): ProcessResult {
            $arguments = $command->argv;
            if (in_array('app:library:list', $arguments, true)) {
                return new ProcessResult(0, null, false, false, '[]', '', 0);
            }
            self::assertSame([
                'app:library:create', '--slug', 'music', '--json', '--', 'Music', '/media/music', 'music',
            ], array_slice($arguments, -8));
            return new ProcessResult(0, null, false, false, '{}', '', 0);
        });
        $this->updater->libraries = new Libraries($runner);
        $this->updater->update('persistent');
        $saved = $this->store->load('persistent');
        self::assertSame('ready', $saved['phase']);
        self::assertSame('new', $saved['running_revision']);
        self::assertTrue($saved['readiness']['web_ready']);
        self::assertEquals($this->instance['libraries'], $saved['libraries']);
    }

    public function testLibraryFailureAfterRuntimeReadinessNeverSavesReady(): void
    {
        $this->instance['libraries'] = [[
            'slug' => 'music', 'name' => 'Music', 'type' => 'music',
            'source' => '/host/music', 'target' => '/media/music',
        ]];
        $runtimeReady = false;
        $runtime = $this->createStub(ComposeRuntime::class);
        $runtime->method('ready')->willReturnCallback(static function () use (&$runtimeReady): array {
            $runtimeReady = true;
            return ['web_ready' => true];
        });
        $this->updater->runtime = $runtime;
        $runner = $this->createMock(DevelopmentCommandExecutor::class);
        $runner->expects(self::once())->method('run')->willReturnCallback(static function (ProcessSpec $command) use (&$runtimeReady): ProcessResult {
            $arguments = $command->argv;
            self::assertTrue($runtimeReady);
            self::assertContains('app:library:list', $arguments);
            throw new WorkflowError('library catalog unavailable');
        });
        $this->updater->libraries = new Libraries($runner);
        try {
            $this->updater->startRelease($this->instance, $this->new);
            self::fail('Expected library reconciliation failure');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('list', $error->getMessage());
            $saved = $this->store->load('persistent');
            self::assertSame('activating', $saved['phase']);
            self::assertNull($saved['readiness']);
            self::assertSame('old', $saved['running_revision']);
        }
    }

    public function testIncompatiblePreflightPreservesPriorRuntimeAndStorageImages(): void
    {
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willThrowException(new WorkflowError('incompatible history'));
        $this->updater->database = $database;
        $instance = array_replace($this->instance, ['postgres_image' => 'adopted-postgres', 'redis_image' => 'adopted-redis']);
        $prepared = array_replace($this->new, ['postgres_image' => 'adopted-postgres', 'redis_image' => 'adopted-redis']);
        unset($prepared['effective']);
        $this->new = DevelopmentCommandExecutor::release($prepared, $instance);
        $this->store->save('persistent', $instance);
        try {
            $this->updater->update('persistent');
            self::fail('Expected preflight refusal');
        } catch (WorkflowError $error) {
            self::assertSame('incompatible history', $error->getMessage());
            $saved = $this->store->load('persistent');
            self::assertEquals(['ready', 'old', $this->old], [$saved['phase'], $saved['running_revision'], $saved['release']]);
            self::assertSame('adopted-postgres', $saved['prepared_release']['images']['postgres_image']['resolvedId']);
            self::assertSame('adopted-redis', $saved['prepared_release']['images']['redis_image']['resolvedId']);
            self::assertSame('new', $saved['failed_revision']);
        }
    }

    public function testReplacedStorageImagesBecomeTheInstanceIdentitiesAtActivation(): void
    {
        // The recorded images left the daemon, so the prepared release carries its own
        // images as the effective storage identities.
        $this->store->save('persistent', array_replace($this->instance, ['postgres_image' => 'recorded-postgres', 'redis_image' => 'recorded-redis']));
        self::assertSame('candidate-postgres', $this->new['effective']['postgres_image']);
        self::assertSame('candidate-redis', $this->new['effective']['redis_image']);
        $written = [];
        $runtime = $this->createStub(ComposeRuntime::class);
        $runtime->method('write')->willReturnCallback(static function (array $instance, array $release) use (&$written): array {
            $written[] = $release;
            return $instance;
        });
        $runtime->method('ready')->willReturn(['web_ready' => true]);
        $runtime->method('running')->willReturn(true);
        $this->updater->runtime = $runtime;
        $this->updater->update('persistent');

        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new'], [$saved['phase'], $saved['running_revision']]);
        self::assertSame(['old', 'new'], array_column($written, 'revision'));
        foreach (['postgres_image' => 'candidate-postgres', 'redis_image' => 'candidate-redis'] as $key => $image) {
            self::assertSame($image, $saved[$key]);
            self::assertSame($image, $saved['release']['images'][$key]['resolvedId']);
            // The preflight starts the previous release's data services, which can only
            // run on the replacing images.
            self::assertSame($image, $written[0]['images'][$key]['resolvedId']);
        }
    }

    public function testPreflightRunsFromThePreparedReleaseWhenThePreviousImagesLeftTheDaemon(): void
    {
        // Only the previous release names this application image.
        self::assertSame('fixture-app_image', $this->old['images']['app_image']['resolvedId']);
        file_put_contents($this->root . '/missing-images.json', json_encode(['fixture-app_image'], JSON_THROW_ON_ERROR));
        $written = [];
        $runtime = $this->createStub(ComposeRuntime::class);
        $runtime->method('write')->willReturnCallback(static function (array $instance, array $release) use (&$written): array {
            $written[] = $release['revision'];
            return $instance;
        });
        $runtime->method('ready')->willReturn(['web_ready' => true]);
        $runtime->method('running')->willReturn(true);
        $this->updater->runtime = $runtime;
        $this->updater->update('persistent');

        // A release that cannot run serves no preflight; the prepared one takes its place.
        self::assertSame(['new', 'new'], $written);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new'], [$saved['phase'], $saved['running_revision']]);
    }

    public function testCheckpointFailureDoesNotRestartAPreviousReleaseWhoseImagesLeftTheDaemon(): void
    {
        file_put_contents($this->root . '/missing-images.json', json_encode(['fixture-app_image'], JSON_THROW_ON_ERROR));
        $database = $this->createMock(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => ['next']]);
        $database->method('checkpoint')->willThrowException(new WorkflowError('checkpoint unavailable'));
        $database->expects(self::never())->method('migrate');
        $this->updater->database = $database;
        $written = [];
        $runtime = $this->createMock(ComposeRuntime::class);
        $runtime->method('write')->willReturnCallback(static function (array $instance, array $release) use (&$written): array {
            $written[] = $release['revision'];
            return $instance;
        });
        $runtime->expects(self::never())->method('up');
        $this->updater->runtime = $runtime;
        try {
            $this->updater->update('persistent');
            self::fail('Expected checkpoint failure');
        } catch (WorkflowError $error) {
            self::assertSame('checkpoint unavailable', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertSame('blocked', $saved['phase']);
        self::assertStringContainsString('before any database change', $saved['failure']);
        self::assertStringContainsString('its images are no longer in the Docker daemon', $saved['failure']);
        self::assertEquals($this->old, $saved['release']);
        self::assertSame('new', $saved['prepared_release']['revision']);
        self::assertSame(['new'], $written);
    }

    /** @return array<string,mixed> A ready worker boot whose operator image left the daemon. */
    private function instanceWithLostOperator(): array
    {
        return array_replace($this->instance, ['workers' => ['boot_id' => 'saved-boot', 'operator_image' => 'sha256:lost-operator', 'phase' => 'ready']]);
    }

    public function testWorkersThatCannotBeRetiredAreRefusedBeforeAnythingStarts(): void
    {
        $this->store->save('persistent', $this->instanceWithLostOperator());
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->method('running')->willReturn(true);
        $workers->method('assertRetirable')->willThrowException(new WorkflowError('The worker operator image sha256:lost-operator is no longer in the Docker daemon.'));
        $workers->expects(self::never())->method('retire');
        $this->updater->workers = $workers;
        $runtime = $this->createMock(ComposeRuntime::class);
        $runtime->method('running')->willReturn(true);
        $runtime->expects(self::never())->method('write');
        $runtime->expects(self::never())->method('dependencies');
        $this->updater->runtime = $runtime;
        $database = $this->createMock(Database::class);
        $database->expects(self::never())->method(self::anything());
        $this->updater->database = $database;
        try {
            $this->updater->update('persistent');
            self::fail('Unretirable workers reached activation.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('sha256:lost-operator is no longer in the Docker daemon', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertEquals(['ready', 'old', $this->old], [$saved['phase'], $saved['running_revision'], $saved['release']]);
        self::assertStringContainsString('preflight failed', $saved['failure']);
    }

    /** @return iterable<string,array{int}> */
    public static function workerRegistrations(): iterable
    {
        yield 'still registered' => [1];
        yield 'none' => [0];
    }

    #[DataProvider('workerRegistrations')]
    public function testLostOperatorActivatesOnlyWhenTheDatabaseRegistersNoWorkerBoot(int $remaining): void
    {
        $this->store->save('persistent', $this->instanceWithLostOperator());
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->method('running')->willReturn(true);
        $workers->method('operatorLost')->willReturn(true);
        $workers->expects($remaining === 0 ? self::once() : self::never())->method('retire');
        $this->updater->workers = $workers;
        $database = $this->createMock(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => ['next']]);
        $database->expects(self::once())->method('sql')->willReturn(['remaining' => $remaining]);
        $database->method('checkpoint')->willReturn(['target_revision' => 'new', 'verified' => false]);
        $database->method('rehearse')->willReturn(['target_revision' => 'new', 'verified' => true]);
        $database->expects($remaining === 0 ? self::once() : self::never())->method('migrate');
        $this->updater->database = $database;
        if ($remaining === 0) {
            $this->updater->update('persistent');
            self::assertSame(['ready', 'new'], array_values(array_intersect_key($this->store->load('persistent'), ['phase' => true, 'running_revision' => true])));
            return;
        }
        try {
            $this->updater->update('persistent');
            self::fail('A registered boot without its operator reached quiescence.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('still registers worker boot saved-boot', $error->getMessage());
            self::assertStringContainsString('no longer holds its operator image (sha256:lost-operator)', $error->getMessage());
            // The refusal names what the owner can do.
            self::assertStringContainsString('start the instance with --workers-removed', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertEquals(['ready', 'old', $this->old], [$saved['phase'], $saved['running_revision'], $saved['release']]);
        self::assertStringContainsString('preflight failed', $saved['failure']);
    }

    /** The caller states that the containers were removed, so the new release's operator retires the registration. */
    public function testRemovedWorkersRetireThroughTheOperatorOfTheNewRelease(): void
    {
        $this->store->save('persistent', $this->instanceWithLostOperator());
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->method('operatorLost')->willReturn(true);
        $workers->expects(self::never())->method('retire');
        $workers->expects(self::once())->method('retireRemoved')->with(self::isArray(), $this->new['images']['operator_image']['resolvedId']);
        $this->updater->workers = $workers;
        $database = $this->createMock(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => []]);
        $database->expects(self::never())->method('sql');
        $this->updater->database = $database;
        $this->updater->update('persistent', retry: true, workersRemoved: true);
        self::assertSame(['ready', 'new'], array_values(array_intersect_key($this->store->load('persistent'), ['phase' => true, 'running_revision' => true])));
    }

    public function testDownWithRemovedWorkersStartsTheDatabaseBeforeItRetiresThem(): void
    {
        $steps = [];
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->expects(self::never())->method('retire');
        $workers->expects(self::once())->method('retireRemoved')->with(self::isArray(), $this->old['images']['operator_image']['resolvedId'])
            ->willReturnCallback(static function () use (&$steps): void {
                $steps[] = 'retire';
            });
        $this->updater->workers = $workers;
        $runtime = $this->createStub(ComposeRuntime::class);
        foreach (['dependencies', 'down'] as $step) {
            $runtime->method($step)->willReturnCallback(static function () use (&$steps, $step): void {
                $steps[] = $step;
            });
        }
        $this->updater->runtime = $runtime;
        $this->updater->down('persistent', workersRemoved: true);
        self::assertSame(['dependencies', 'retire', 'down'], $steps);
        self::assertSame('stopped', $this->store->load('persistent')['phase']);
    }

    /** `docker system prune --all` removes the operator image as well, and a stop has no other release. */
    public function testDownWithRemovedWorkersNeedsNoOperatorThatWasPrunedToo(): void
    {
        file_put_contents($this->root . '/missing-images.json', json_encode([$this->old['images']['operator_image']['resolvedId']], JSON_THROW_ON_ERROR));
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->expects(self::never())->method('retireRemoved');
        $workers->expects(self::once())->method('retire');
        $this->updater->workers = $workers;
        $this->updater->down('persistent', workersRemoved: true);
        self::assertSame('stopped', $this->store->load('persistent')['phase']);
    }

    /** @return iterable<string,array{string,array<string,mixed>}> */
    public static function commandsWithRemovedWorkers(): iterable
    {
        yield 'up' => ['update', []];
        yield 'down' => ['down', []];
        yield 'recover' => ['recover', ['phase' => 'blocked', 'database_mutation_started' => true]];
    }

    /** @param array<string,mixed> $state */
    #[DataProvider('commandsWithRemovedWorkers')]
    public function testWorkersThatStillExistRefuseTheFlagBeforeAnythingChanges(string $command, array $state): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['prepared_release' => $this->new], $state));
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->method('running')->willReturn(true);
        $workers->method('assertRemoved')->willThrowException(new WorkflowError('Containers of worker boot saved-boot still exist: control.'));
        $workers->expects(self::never())->method('retireRemoved');
        $this->updater->workers = $workers;
        $runtime = $this->createMock(ComposeRuntime::class);
        $runtime->method('running')->willReturn(true);
        foreach (['write', 'dependencies', 'down'] as $change) {
            $runtime->expects(self::never())->method($change);
        }
        $this->updater->runtime = $runtime;
        try {
            $this->updater->{$command}('persistent', workersRemoved: true);
            self::fail('Workers that exist were taken as removed.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('still exist', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertSame([$state['phase'] ?? 'ready', 'old'], [$saved['phase'], $saved['running_revision']]);
    }

    public function testDownRefusesUnretirableWorkersBeforeChangingTheInstance(): void
    {
        $this->store->save('persistent', $this->instanceWithLostOperator());
        $path = $this->store->directory('persistent') . '/state.json';
        $original = file_get_contents($path);
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->method('assertRetirable')->willThrowException(new WorkflowError('The worker operator image sha256:lost-operator is no longer in the Docker daemon.'));
        $workers->expects(self::never())->method('retire');
        $this->updater->workers = $workers;
        try {
            $this->updater->down('persistent');
            self::fail('Unretirable workers were quiesced.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('sha256:lost-operator', $error->getMessage());
        }
        self::assertSame($original, file_get_contents($path));
    }

    /** @return iterable<string,array{string}> */
    public static function recordedStorageImages(): iterable
    {
        yield 'postgres' => ['postgres_image'];
        yield 'redis' => ['redis_image'];
    }

    #[DataProvider('recordedStorageImages')]
    public function testStoppedInstanceWithALostStorageImageRestartsOnAPreparedRelease(string $lost): void
    {
        $recorded = ['postgres_image' => 'recorded-postgres', 'redis_image' => 'recorded-redis'];
        $this->store->save('persistent', array_replace($this->instance, $recorded));
        file_put_contents($this->root . '/missing-images.json', json_encode([$recorded[$lost]], JSON_THROW_ON_ERROR));
        // The builder keeps the identity the daemon still resolves and replaces the lost one.
        $kept = $lost === 'postgres_image' ? 'redis_image' : 'postgres_image';
        $prepared = array_replace($this->old, ['effective' => array_replace($this->old['effective'], [$lost => 'rebuilt'])]);
        $prepared['images'][$lost]['resolvedId'] = 'rebuilt';
        $builder = $this->createMock(ReleaseBuilder::class);
        $builder->expects(self::once())->method('prepare')->willReturn($prepared);
        $updater = $this->stoppedAtRunningRevision($builder);
        $updater->update('persistent', automatic: true);

        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old'], [$saved['phase'], $saved['running_revision']]);
        self::assertSame('rebuilt', $saved[$lost]);
        self::assertSame('rebuilt', $saved['release']['images'][$lost]['resolvedId']);
        self::assertSame($recorded[$kept], $saved[$kept]);
        self::assertSame($recorded[$kept], $saved['release']['images'][$kept]['resolvedId']);
    }

    public function testStoppedInstanceWithResolvableImagesRestartsItsSavedRelease(): void
    {
        $recorded = ['postgres_image' => 'recorded-postgres', 'redis_image' => 'recorded-redis'];
        $this->store->save('persistent', array_replace($this->instance, $recorded));
        $builder = $this->createMock(ReleaseBuilder::class);
        $builder->expects(self::never())->method('prepare');
        $updater = $this->stoppedAtRunningRevision($builder);
        $updater->update('persistent', automatic: true);

        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old'], [$saved['phase'], $saved['running_revision']]);
        self::assertEquals($this->old, $saved['release']);
        self::assertSame($recorded, array_intersect_key($saved, $recorded));
    }

    /** An updater whose instance is stopped while the remote still stands at its running revision. */
    private function stoppedAtRunningRevision(ReleaseBuilder $builder): Updater
    {
        $updater = new class ($this->store, new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()))) extends Updater {
            public function head(array $instance): string
            {
                return 'old';
            }
        };
        foreach (['gateway', 'database', 'workers'] as $collaborator) {
            $updater->{$collaborator} = $this->updater->{$collaborator};
        }
        $updater->builder = $builder;
        $updater->runtime = $this->createStub(ComposeRuntime::class);
        $updater->runtime->method('write')->willReturnCallback(static fn(array $instance): array => $instance);
        $updater->runtime->method('ready')->willReturn(['web_ready' => true]);
        $updater->runtime->method('running')->willReturn(false);
        return $updater;
    }

    public function testCheckpointAndRehearsalFailureRestartOldWithoutMigration(): void
    {
        foreach (['checkpoint', 'rehearse'] as $boundary) {
            $this->store->save('persistent', $this->instance);
            $database = $this->createMock(Database::class);
            $database->method('inspect')->willReturn(['fresh' => false, 'pending' => ['next']]);
            $database->method('checkpoint')->willReturn(['target_revision' => 'new', 'verified' => false]);
            $database->method($boundary)->willThrowException(new WorkflowError('checkpoint unavailable'));
            $database->expects(self::never())->method('migrate');
            $this->updater->database = $database;
            try {
                $this->updater->update('persistent');
                self::fail('Expected checkpoint failure');
            } catch (WorkflowError) {
                $saved = $this->store->load('persistent');
                self::assertEquals(['ready', 'old', $this->old], [$saved['phase'], $saved['running_revision'], $saved['release']]);
                self::assertSame('new', $saved['failed_revision']);
            }
        }
    }

    public function testLostMigrationConfirmationBlocksAndPreservesCheckpoint(): void
    {
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => ['next']]);
        $database->method('checkpoint')->willReturn(['target_revision' => 'new', 'verified' => false]);
        $database->method('rehearse')->willReturn(['target_revision' => 'new', 'verified' => true]);
        $database->method('migrate')->willReturnCallback(function (array $instance): array {
            $instance['phase'] = 'database_mutating';
            $instance['database_mutation_started'] = true;
            $this->store->save('persistent', $instance);
            throw new WorkflowError('later migration failed');
        });
        $this->updater->database = $database;
        try {
            $this->updater->update('persistent');
            self::fail('Expected migration failure');
        } catch (WorkflowError) {
            $saved = $this->store->load('persistent');
            self::assertSame('blocked', $saved['phase']);
            self::assertNull($saved['running_revision']);
            self::assertTrue($saved['checkpoint']['verified']);
            self::assertEquals($this->old, $saved['release']);
        }
    }

    /** An attempt killed in its preflight leaves the receipt of a probe that the next one runs again. */
    public function testUpdateRemovesTheHelpersOfAKilledAttemptButNotTheVolumeOfTheWorkers(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['phase' => 'preflight']));
        $directory = $this->store->directory('persistent');
        $receipt = ['version' => 1, 'token' => str_repeat('a', 32), 'target' => $this->instance['docker'], 'resources' => []];
        $workers = $directory . '/workers/' . str_repeat('b', 32) . '/ipc-resources.json';
        $source = $directory . '/builds/source/fixtures/receipt.json';
        foreach ([$directory . '/runtime-source-probe.json', $directory . '/builds/source-frontend-resources.json', $workers, $source] as $path) {
            AtomicFile::writeJson($path, $receipt);
        }
        $this->updater->update('persistent');
        self::assertSame('ready', $this->store->load('persistent')['phase']);
        self::assertFileDoesNotExist($directory . '/runtime-source-probe.json');
        self::assertFileDoesNotExist($directory . '/builds/source-frontend-resources.json');
        self::assertFileExists($workers);
        self::assertFileExists($source, 'The source tree of a build is not searched.');
    }

    /** Docker keeps the migration running when only its launcher was killed. */
    public function testRecoveryWaitsForAMigrationThatOutlivedItsLauncher(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['phase' => 'blocked', 'prepared_release' => $this->new, 'database_mutation_started' => true]));
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => [], 'migration_hashes' => ['Version.php' => 'confirmed']]);
        $this->updater->database = $database;
        $receipt = $this->store->directory('persistent') . '/' . Database::MIGRATION_RECEIPT;
        AtomicFile::writeJson($receipt, ['version' => 1, 'token' => str_repeat('a', 32), 'target' => $this->instance['docker'],
            'resources' => [['kind' => 'container', 'name' => 'migration', 'id' => null]]]);
        $container = $this->root . '/fixture-containers/migration-id.json';
        $state = ['Id' => 'migration-id', 'Name' => '/migration', 'Config' => ['Labels' => ['org.baander.tooling.run' => str_repeat('a', 32)]]];
        AtomicFile::writeJson($container, [...$state, 'State' => ['Running' => true]]);
        try {
            $this->updater->recover('persistent');
            self::fail('A running migration was removed.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('still changes the database in container migration', $error->getMessage());
        }
        self::assertFileExists($container);
        self::assertSame('blocked', $this->store->load('persistent')['phase']);

        AtomicFile::writeJson($container, [...$state, 'State' => ['Running' => false]]);
        $this->updater->recover('persistent');
        self::assertSame('ready', $this->store->load('persistent')['phase']);
        self::assertFileDoesNotExist($receipt);
        self::assertFileDoesNotExist($container);
    }

    public function testRecoveryRefusesUncertainPendingMigrationReplay(): void
    {
        $this->store->save(
            'persistent',
            array_replace(
                $this->instance,
                ['phase' => 'blocked', 'prepared_release' => $this->new, 'database_mutation_started' => true],
            ),
        );
        $this->expectExceptionMessage('reconciliation');
        $this->updater->recover('persistent');
    }

    public function testRecoveryRestoresDependenciesBeforeInspectionThenStartsConfirmedRelease(): void
    {
        $this->store->save(
            'persistent',
            array_replace(
                $this->instance,
                ['phase' => 'blocked', 'prepared_release' => $this->new, 'database_mutation_started' => true],
            ),
        );
        $dependencies = 0;
        $runtime = $this->createStub(ComposeRuntime::class);
        $runtime->method('write')->willReturnCallback(static fn(array $instance): array => $instance);
        $runtime->method('dependencies')->willReturnCallback(static function () use (&$dependencies): void {
            ++$dependencies;
        });
        $runtime->method('ready')->willReturn(['web_ready' => true]);
        $this->updater->runtime = $runtime;
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willReturnCallback(static function () use (&$dependencies): array {
            self::assertSame(1, $dependencies);
            return ['fresh' => false, 'pending' => [], 'migration_hashes' => ['Version.php' => 'confirmed']];
        });
        $this->updater->database = $database;
        $this->updater->recover('persistent');
        $saved = $this->store->load('persistent');
        self::assertSame('ready', $saved['phase']);
        self::assertSame('new', $saved['running_revision']);
        self::assertSame(['Version.php' => 'confirmed'], $saved['migration_hashes']);
    }

    /** @return iterable<string,array{bool,string}> */
    public static function attemptsWithLostImages(): iterable
    {
        yield 'before any database change' => [false, 'rebuilt'];
        yield 'after a database change' => [true, 'new'];
    }

    #[DataProvider('attemptsWithLostImages')]
    public function testRecoveryReplacesAnAttemptWhoseImagesLeftTheDaemonOnlyBeforeADatabaseChange(bool $mutated, string $running): void
    {
        $rebuilt = array_replace($this->new, ['revision' => 'rebuilt']);
        $rebuilt['images']['app_image']['resolvedId'] = 'rebuilt-app';
        $this->store->save('persistent', array_replace($this->instance, [
            'phase' => 'blocked', 'prepared_release' => $this->new, 'database_mutation_started' => $mutated,
        ]));
        file_put_contents($this->root . '/missing-images.json', json_encode([$this->new['images']['app_image']['resolvedId']], JSON_THROW_ON_ERROR));
        $builder = $this->createMock(ReleaseBuilder::class);
        $builder->expects($mutated ? self::never() : self::once())->method('prepare')->willReturn($rebuilt);
        $this->updater->builder = $builder;
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => [], 'migration_hashes' => ['confirmed']]);
        $this->updater->database = $database;

        $this->updater->recover('persistent');

        $saved = $this->store->load('persistent');
        self::assertSame(['ready', $running], [$saved['phase'], $saved['running_revision']]);
    }

    /** @return iterable<string,array{bool,bool}> */
    public static function failedRecoveries(): iterable
    {
        yield 'confirmed mutation' => [true, false];
        yield 'activation before mutation' => [false, false];
        yield 'confirmed mutation with failed recording' => [true, true];
        yield 'activation with failed recording' => [false, true];
    }

    #[DataProvider('failedRecoveries')]
    public function testFailedRecoveryRetainsArtifactsAndOriginalErrorAndReleasesLock(bool $mutated, bool $recordingFails): void
    {
        $checkpoint = ['directory' => '/checkpoint/retained', 'verified' => true];
        $this->store->save('persistent', array_replace($this->instance, [
            'phase' => 'blocked', 'prepared_release' => $this->new,
            'database_mutation_started' => $mutated, 'checkpoint' => $checkpoint,
        ]));
        if ($recordingFails) {
            $updater = $this->getMockBuilder(Updater::class)
                ->setConstructorArgs([$this->store, new DevelopmentCommandExecutor()])->onlyMethods(['save'])->getMock();
            foreach (['runtime', 'gateway', 'database', 'bootstrap', 'workers', 'libraries'] as $property) {
                $updater->{$property} = $this->updater->{$property};
            }
            $updater->expects(self::atLeastOnce())->method('save')->willReturnCallback(function (array &$instance, array $values): void {
                if (($values['phase'] ?? null) === 'blocked') {
                    throw new WorkflowError('Recovery recording failed.');
                }
                $instance = array_replace($instance, $values);
                $this->store->save($instance['id'], $instance);
            });
            $this->updater = $updater;
        }
        $database = $this->createMock(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => [], 'migration_hashes' => ['confirmed']]);
        $database->expects(self::never())->method('migrate');
        $this->updater->database = $database;
        $failure = new WorkflowError('Worker preparation failed.');
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->expects(self::once())->method('prepare')->willThrowException($failure);
        $workers->expects(self::never())->method('start');
        $this->updater->workers = $workers;
        try {
            $this->updater->recover('persistent');
            self::fail('Recovery unexpectedly succeeded.');
        } catch (WorkflowError $error) {
            self::assertSame($failure, $error);
        }
        $saved = $this->store->load('persistent');
        if (!$recordingFails) {
            self::assertSame('blocked', $saved['phase']);
        }
        self::assertSame($checkpoint, $saved['checkpoint']);
        foreach (['revision', 'source', 'sourceDigest', 'inputs'] as $field) {
            self::assertEquals($this->new[$field], $saved['prepared_release'][$field]);
        }
        self::assertSame($mutated, $saved['database_mutation_started']);
        $lock = $this->store->lock('persistent', blocking: false);
        $lock->release();
    }

    public function testRecoveryRejectsInvalidAttemptWithoutChangingItsState(): void
    {
        $path = $this->store->directory('persistent') . '/state.json';
        foreach (['ready', 'blocked'] as $phase) {
            $this->store->save('persistent', array_replace($this->instance, ['phase' => $phase]));
            $original = file_get_contents($path);
            try {
                $this->updater->recover('persistent');
                self::fail('Invalid instance was accepted for recovery.');
            } catch (WorkflowError $error) {
                self::assertStringContainsString('Recovery requires a blocked attempt', $error->getMessage());
            }
            self::assertSame($original, file_get_contents($path));
        }
    }

    /** @return iterable<string,array{string}> */
    public static function interruptedPhases(): iterable
    {
        foreach (['blocked', 'database_mutating', 'checkpointing', 'quiescing', 'activating'] as $phase) {
            yield $phase => [$phase];
        }
    }

    #[DataProvider('interruptedPhases')]
    public function testDownRetainsInterruptedEvidenceAndBlocksFutureUpdate(string $phase): void
    {
        $checkpoint = ['directory' => '/checkpoint/recovery-source', 'verified' => true];
        $this->store->save(
            'persistent',
            array_replace($this->instance, ['phase' => $phase, 'checkpoint' => $checkpoint, 'prepared_release' => $this->new]),
        );
        $this->failDown();
        self::assertSame('blocked', $this->store->load('persistent')['phase']);
        $this->assertUpdateDemandsRecovery();

        $this->updater->down('persistent');
        $saved = $this->store->load('persistent');
        self::assertSame('blocked', $saved['phase']);
        self::assertSame($checkpoint, $saved['checkpoint']);
        self::assertEquals($this->new, $saved['prepared_release']);
        self::assertFalse($this->store->enabled('persistent'));
        $this->assertUpdateDemandsRecovery();
    }

    public function testUpStartsAReleaseAfterAFailedDown(): void
    {
        $this->failDown();
        $saved = $this->store->load('persistent');
        self::assertSame('stopping', $saved['phase']);
        self::assertNull($saved['running_revision']);
        self::assertNull($saved['readiness']);

        $this->store->setEnabled('persistent', true);
        $this->updater->update('persistent');
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new'], [$saved['phase'], $saved['running_revision']]);
    }

    public function testUpStartsAReleaseFromTheStoppingPhaseAKilledDownLeaves(): void
    {
        $this->store->save('persistent', $this->stopping());
        $this->updater->update('persistent');
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new'], [$saved['phase'], $saved['running_revision']]);
    }

    public function testAPreflightFailureFromStoppingKeepsStopping(): void
    {
        $this->store->save('persistent', $this->stopping());
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willThrowException(new WorkflowError('incompatible history'));
        $this->updater->database = $database;
        try {
            $this->updater->update('persistent');
            self::fail('Expected preflight refusal');
        } catch (WorkflowError $error) {
            self::assertSame('incompatible history', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertSame('stopping', $saved['phase']);
        self::assertStringContainsString('preflight failed', $saved['failure']);
    }

    public function testDisablingDuringPreparationFromStoppingKeepsStopping(): void
    {
        $this->store->save('persistent', $this->stopping());
        $builder = $this->createStub(ReleaseBuilder::class);
        $builder->method('prepare')->willReturnCallback(function (): array {
            $this->store->setEnabled('persistent', false);
            return $this->new;
        });
        $this->updater->builder = $builder;
        $this->updater->update('persistent');
        $saved = $this->store->load('persistent');
        self::assertSame('stopping', $saved['phase']);
        self::assertSame('new', $saved['prepared_release']['revision']);
    }

    /** @return array<string,mixed> The instance as a down that died after it started stopping leaves it. */
    private function stopping(): array
    {
        return array_replace($this->instance, ['phase' => 'stopping', 'running_revision' => null, 'readiness' => null, 'last_ready_revision' => 'old']);
    }

    /** Runs a down whose `compose stop` fails. */
    private function failDown(): void
    {
        file_put_contents($this->root . '/fail-compose-stop', '1');
        try {
            $this->updater->down('persistent');
            self::fail('A failed stop completed the down.');
        } catch (CommandFailure $error) {
            self::assertStringContainsString('cannot stop container', $error->getMessage());
        } finally {
            unlink($this->root . '/fail-compose-stop');
        }
    }

    private function assertUpdateDemandsRecovery(): void
    {
        $this->store->setEnabled('persistent', true);
        try {
            $this->updater->update('persistent');
            self::fail('Expected recovery requirement');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('explicit recovery', $error->getMessage());
        }
    }
}
