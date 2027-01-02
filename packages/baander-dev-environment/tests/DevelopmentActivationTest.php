<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\DevEnvironment\Controller\ControllerPayload;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Release\ReleaseBuilder;
use Baander\DevEnvironment\Release\ReleaseHandover;
use Baander\DevEnvironment\Release\ReleaseNotTried;
use Baander\DevEnvironment\Release\Updater;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\Runtime\Database;
use Baander\DevEnvironment\Runtime\Libraries;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\Worker\WorkerDeployment;
use Baander\DevEnvironment\Tests\Support\GatewayDockerState;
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
use Swoole\Process;
use Swoole\Timer;

final class DevelopmentActivationTest extends TestCase
{
    private string $root;
    private InstanceStateStore $store;
    private Updater $updater;
    private EngineExecutor $runner;
    /** @var array<string,mixed> */
    private array $instance;
    /** @var array<string,mixed> */
    private array $old;
    /** @var array<string,mixed> */
    private array $new;
    /** @var list<string> */
    private array $notices = [];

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
        $runner = $this->runner = new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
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
        $this->updater = new class ($this->store, $runner, notice: function (string $line): void {
            $this->notices[] = $line;
        }) extends Updater {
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
        $this->new['effective']['libraries'] = $this->instance['libraries'];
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
            self::assertTrue($this->servesMaintenance(), 'A start that failed does not go on serving.');
        }
    }

    private function servesMaintenance(): bool
    {
        return AtomicFile::readJson($this->updater->gateway->directory . '/routes.json')['baander.test']['maintenance'];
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
        self::assertSame(['new', 'new'], array_column($written, 'revision'));
        foreach (['postgres_image' => 'candidate-postgres', 'redis_image' => 'candidate-redis'] as $key => $image) {
            self::assertSame($image, $saved[$key]);
            self::assertSame($image, $saved['release']['images'][$key]['resolvedId']);
            // The preflight starts the data services on the replacing images as well.
            self::assertSame($image, $written[0]['images'][$key]['resolvedId']);
        }
    }

    /** @return iterable<string,array{array<string,mixed>,list<string>,2?:string}> */
    public static function preflightFiles(): iterable
    {
        yield 'the previous release serves on files of its own code' => [[], ['new']];
        yield 'the previous release does not serve' => [['readiness' => null], ['new', 'new']];
        yield 'another release wrote the files' => [['generated_inputs' => ['release' => str_repeat('a', 32), 'files' => []]], ['new', 'new']];
        yield 'somebody changed the files' => [[], ['new', 'new'], '{"services": {}}'];
    }

    /**
     * Files that this release's code writes for the previous one can replace its data services while
     * it serves, or ask its images for what they do not know.
     *
     * @param array<string,mixed> $state
     * @param list<string> $expected
     */
    #[DataProvider('preflightFiles')]
    public function testThePreflightLeavesARunningReleaseOnTheFilesOfItsOwnCode(array $state, array $expected, string $content = '{}'): void
    {
        file_put_contents($this->new['source'] . '/Dockerfile', 'FROM scratch');
        $this->new = DevelopmentCommandExecutor::release($this->new, $this->instance);
        $compose = $this->root . '/compose.json';
        file_put_contents($compose, '{}');
        $this->store->save('persistent', array_replace($this->instance, [
            'generated_inputs' => ['release' => $this->old['sourceDigest'], 'files' => [$compose => hash_file('sha256', $compose)]],
        ], $state));
        file_put_contents($compose, $content);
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
        self::assertSame($expected, $written);
        self::assertSame('new', $this->store->load('persistent')['running_revision']);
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
        self::assertSame([], $written, 'Nothing could start again in place of the new release.');
        self::assertStringStartsWith('Release new waits, because the Docker daemon lost app_image of release old', end($this->notices));
        $this->updater->update('persistent', retry: true);

        // A release that cannot run serves no preflight; the prepared one takes its place.
        self::assertSame(['new', 'new'], $written);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new'], [$saved['phase'], $saved['running_revision']]);
    }

    /** @return iterable<string,array{\Closure(array<string,mixed>):array<string,mixed>,list<string>,string}> */
    public static function rebuildsOfAPreviousRelease(): iterable
    {
        yield 'its source builds them' => [static function (array $release): array {
            $release['images']['app_image']['resolvedId'] = 'built-again';
            return $release;
        }, ['new', 'old'], 'built-again'];
        yield 'its source does not build any more' => [static fn(): never => throw new WorkflowError('The base image is gone.'), ['new'], 'fixture-app_image'];
    }

    /**
     * @param \Closure(array<string,mixed>):array<string,mixed> $rebuild
     * @param list<string> $files
     */
    #[DataProvider('rebuildsOfAPreviousRelease')]
    public function testAPreviousReleaseWhoseImagesLeftTheDaemonIsBuiltAgainBeforeItRestarts(\Closure $rebuild, array $files, string $image): void
    {
        $builder = $this->createMock(ReleaseBuilder::class);
        $builder->method('prepare')->willReturnCallback(function (): array {
            // As when somebody prunes the daemon during the build.
            file_put_contents($this->root . '/missing-images.json', json_encode(['fixture-app_image'], JSON_THROW_ON_ERROR));
            return $this->new;
        });
        $builder->expects(self::once())->method('rebuild')->willReturnCallback(static function (array $instance, array $release, array $missing) use ($rebuild): array {
            self::assertSame(['old', ['app_image']], [$release['revision'], $missing]);
            return $rebuild($release);
        });
        $this->updater->builder = $builder;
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
        $runtime->method('running')->willReturn(true);
        $runtime->method('ready')->willReturn(['web_ready' => true]);
        $runtime->expects(self::exactly(count($files) - 1))->method('up');
        $this->updater->runtime = $runtime;
        try {
            $this->updater->update('persistent', retry: true);
            self::fail('Expected checkpoint failure');
        } catch (WorkflowError $error) {
            self::assertSame('checkpoint unavailable', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        $serves = count($files) === 2;
        self::assertSame($serves ? ['ready', 'old'] : ['blocked', null], [$saved['phase'], $saved['running_revision']]);
        self::assertSame([$image, 'new'], [$saved['release']['images']['app_image']['resolvedId'], $saved['failed_revision'] ?? 'new']);
        self::assertSame('new', $saved['prepared_release']['revision']);
        self::assertSame($files, $written);
        self::assertContains($serves ? 'The previous release old serves again.' : 'The previous release old did not start: The base image is gone.', $this->notices);
    }

    /** @return iterable<string,array{string,string}> */
    public static function imagesLostDuringABuild(): iterable
    {
        yield 'of the next release' => ['app', 'app_image (app) of release new'];
        yield 'of the one that serves' => ['fixture-app_image', 'app_image (fixture-app_image) of release old'];
    }

    /** A build takes long enough for somebody to prune the daemon, and what is stopped then stays down. */
    #[DataProvider('imagesLostDuringABuild')]
    public function testNothingIsStoppedForAReleaseWhenAnImageIsMissing(string $image, string $reason): void
    {
        $this->withoutPendingMigrations();
        $this->updater->builder = $this->createStub(ReleaseBuilder::class);
        $this->updater->builder->method('prepare')->willReturnCallback(function () use ($image): array {
            file_put_contents($this->root . '/missing-images.json', json_encode([$image], JSON_THROW_ON_ERROR));
            return $this->new;
        });
        $this->updater->runtime = $this->runtime(static fn(): never => self::fail('A release without its images was started.'));
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->method('running')->willReturn(true);
        $workers->expects(self::never())->method('retire');
        $this->updater->workers = $workers;
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('The missing image was not reported.');
        } catch (ReleaseNotTried $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old', ['web_ready' => true]], [$saved['phase'], $saved['running_revision'], $saved['readiness']]);
        self::assertArrayNotHasKey('failed_revision', $saved, 'The next check takes the release again.');
    }

    /** What the daemon lacks is no fault of the release, and the controller that waits has to hear that. */
    public function testTheCodeOfAReleaseSaysThatItWasNotTried(): void
    {
        $this->withoutPendingMigrations();
        file_put_contents($this->root . '/missing-images.json', json_encode(['fixture-app_image'], JSON_THROW_ON_ERROR));
        foreach ([false, true] as $withoutFallback) {
            try {
                $this->updater->carryOut($this->handover(ReleaseHandover::START, details: ['without_fallback' => $withoutFallback]));
                self::assertTrue($withoutFallback);
                self::assertSame(['ready', 'new'], [$this->store->load('persistent')['phase'], $this->store->load('persistent')['running_revision']]);
            } catch (ReleaseNotTried) {
                self::assertFalse($withoutFallback);
                self::assertTrue($this->store->load('persistent')['handover']['untried']);
            }
        }
    }

    public function testTheCodeOfAReleaseBuildsItsLostImagesAgainWhileItServes(): void
    {
        $rebuilt = $this->old;
        $rebuilt['images']['worker_image']['resolvedId'] = 'built-again';
        $rebuilt['effective']['redis_image'] = 'pulled-again';
        $builder = $this->createMock(ReleaseBuilder::class);
        $builder->expects(self::once())->method('rebuild')->with(self::anything(), $this->old, ['worker_image', 'redis_image'])->willReturn($rebuilt);
        $this->updater->builder = $builder;
        $runtime = $this->createMock(ComposeRuntime::class);
        $runtime->expects(self::once())->method('write')->with(self::anything(), $rebuilt)->willReturnCallback(static fn(array $instance): array => [...$instance, 'log_boot_id' => 'written']);
        foreach (['up', 'down', 'dependencies', 'startMissing'] as $step) {
            $runtime->expects(self::never())->method($step);
        }
        $this->updater->runtime = $runtime;
        $workers = $this->createMock(WorkerDeployment::class);
        foreach (['retire', 'prepare', 'start'] as $step) {
            $workers->expects(self::never())->method($step);
        }
        $this->updater->workers = $workers;
        $this->updater->carryOut($this->handover(ReleaseHandover::REBUILD, ['phase' => 'ready'], ['revision' => 'old', 'missing' => ['worker_image', 'redis_image']]));
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old', 'written', 'pulled-again'], [$saved['phase'], $saved['running_revision'], $saved['log_boot_id'], $saved['redis_image']]);
        self::assertEquals($rebuilt, $saved['release']);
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

    /** The worktree can have got a migration during the build, which was applied before the release refused it. */
    public function testARecoveredPreviewIsBuiltAnewWhenItsDatabaseIsAheadOfItsRelease(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->root, 'phase' => 'blocked',
            'prepared_release' => $this->new, 'database_mutation_started' => true, 'running_revision' => null, 'readiness' => null]));
        $database = $this->createMock(Database::class);
        $database->expects(self::never())->method('migrate');
        $database->method('inspect')->willReturnCallback(static fn(array $instance, array $release): array => $release['revision'] === 'newer'
            ? ['fresh' => false, 'pending' => [], 'migration_hashes' => []]
            : throw new WorkflowError('Unknown, former, ahead-of-target or incomplete migration history.'));
        $this->updater->database = $database;
        $builder = $this->createMock(ReleaseBuilder::class);
        $builder->expects(self::once())->method('prepare')->willReturn([...$this->new, 'revision' => 'newer']);
        $this->updater->builder = $builder;
        $this->updater->recover('persistent');
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'newer', false], [$saved['phase'], $saved['running_revision'], $saved['database_mutation_started']]);
    }

    /** Its data is worth more than a quick way out. */
    public function testThePersistentInstanceWithAnUnknownMigrationWaitsForAPerson(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['phase' => 'blocked', 'prepared_release' => $this->new, 'database_mutation_started' => true]));
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willThrowException(new WorkflowError('Unknown, former, ahead-of-target or incomplete migration history.'));
        $this->updater->database = $database;
        $this->updater->builder = $this->createMock(ReleaseBuilder::class);
        $this->updater->builder->expects(self::never())->method('prepare');
        try {
            $this->updater->recover('persistent');
            self::fail('The unknown migration was not reported.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('migration history', $error->getMessage());
        }
        self::assertSame('blocked', $this->store->load('persistent')['phase']);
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
        // With the database as it was, the previous release is started next, and it fails here as well.
        $workers->expects(self::exactly($mutated ? 1 : 2))->method('prepare')->willReturnOnConsecutiveCalls(
            $this->throwException($failure),
            $this->throwException(new WorkflowError('The previous release failed too.')),
        );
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

    /** @return iterable<string,array{string,list<string>}> */
    public static function failuresBeforeADatabaseChange(): iterable
    {
        yield 'the old workers do not retire' => ['retire', ['old']];
        yield 'the new workers are not created' => ['start', ['new', 'old']];
        yield 'the new workers do not become ready' => ['ready', ['new', 'old']];
    }

    /** @param list<string> $started */
    #[DataProvider('failuresBeforeADatabaseChange')]
    public function testAnActivationThatFailsBeforeADatabaseChangeRestartsThePreviousRelease(string $step, array $started): void
    {
        $this->withoutPendingMigrations();
        $failure = new WorkflowError('Worker ' . $step . ' was not confirmed.');
        $workers = $this->createStub(WorkerDeployment::class);
        $workers->method('running')->willReturn(true);
        $workers->method($step)->willReturnOnConsecutiveCalls($this->throwException($failure), null);
        $this->updater->workers = $workers;
        $runtime = $this->createStub(ComposeRuntime::class);
        $runtime->method('write')->willReturnCallback(static fn(array $instance): array => $instance);
        $runtime->method('ready')->willReturn(['web_ready' => true]);
        $runtime->method('running')->willReturn(true);
        $observed = [];
        $runtime->method('up')->willReturnCallback(static function (array &$instance, array $release) use (&$observed): void {
            $observed[] = $release['revision'];
        });
        $this->updater->runtime = $runtime;
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('The failed activation was not reported.');
        } catch (WorkflowError $error) {
            self::assertSame($failure, $error);
        }

        self::assertSame($started, $observed);
        $saved = $this->store->load('persistent');
        self::assertEquals(['ready', 'old', $this->old, 'new'], [$saved['phase'], $saved['running_revision'], $saved['release'], $saved['failed_revision']]);
        self::assertStringContainsString('the previous release was restarted without database changes', $saved['failure']);
        self::assertSame($failure->getMessage(), $saved['failure_cause']);
        self::assertCount(2, $this->notices);
        self::assertFalse($this->servesMaintenance());

        // The failed revision waits for a person or for the next one, as a failed build does.
        $this->updater->update('persistent', automatic: true);
        self::assertSame($started, $observed);
    }

    /** The pair of the failed release has to be gone before the former one gets a pair of its own. */
    public function testTheFailedPairRetiresBeforeTheFormerReleaseStartsItsOwn(): void
    {
        $this->withoutPendingMigrations();
        $steps = [];
        $workers = $this->createStub(WorkerDeployment::class);
        $workers->method('running')->willReturn(true);
        foreach (['retire', 'prepare', 'start', 'ready'] as $step) {
            $workers->method($step)->willReturnCallback(static function () use (&$steps, $step): void {
                $steps[] = $step;
                if ($steps === ['retire', 'prepare', 'start', 'ready']) {
                    throw new WorkflowError('The new pair did not become ready.');
                }
            });
        }
        $this->updater->workers = $workers;
        $this->failUpdate();
        self::assertSame(['retire', 'prepare', 'start', 'ready', 'retire', 'prepare', 'start', 'ready'], $steps);
        self::assertSame('old', $this->store->load('persistent')['running_revision']);
    }

    /** A helper that the failed attempt left behind refuses every later one of its name. */
    public function testTheFormerReleaseStartsWithoutTheReceiptsOfTheFailedAttempt(): void
    {
        $this->withoutPendingMigrations();
        $receipt = $this->store->directory('persistent') . '/runtime-seed-public.json';
        $observed = [];
        $this->updater->runtime = $this->runtime(static function (array $instance, array $release) use ($receipt, &$observed): void {
            $observed[$release['revision']] = is_file($receipt);
            if ($release['revision'] === 'new') {
                AtomicFile::writeJson($receipt, ['version' => 1, 'token' => str_repeat('a', 32), 'target' => $instance['docker'], 'resources' => []]);
                throw new WorkflowError('Docker did not remove the seed container.');
            }
        });
        $this->failUpdate();
        self::assertSame(['new' => false, 'old' => false], $observed);
    }

    /** What the user configured for the new release stays saved for the next one. */
    public function testTheFormerReleaseRunsWithItsOwnLibrariesAndTheUserKeepsTheNewOnes(): void
    {
        $this->withoutPendingMigrations();
        $libraries = [['slug' => 'music', 'name' => 'Music', 'type' => 'music', 'source' => '/host/music', 'target' => '/media/music']];
        $media = [['source' => '/host/music', 'target' => '/media/music']];
        $this->new['effective']['libraries'] = $libraries;
        $this->new['effective']['media'] = $media;
        $this->store->save('persistent', array_replace($this->instance, ['libraries' => $libraries]));
        $ensured = [];
        $this->updater->libraries = $this->createStub(Libraries::class);
        $this->updater->libraries->method('ensure')->willReturnCallback(static function (array $instance) use (&$ensured): void {
            $ensured[] = $instance['libraries'];
            if ($instance['libraries'] !== []) {
                throw new WorkflowError('Development library "music" has a conflicting type.');
            }
        });
        $this->failUpdate();

        self::assertEquals([$libraries, []], $ensured);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old'], [$saved['phase'], $saved['running_revision']]);
        self::assertEquals($libraries, $saved['libraries']);
        self::assertEquals([], $saved['release']['effective']['libraries']);
    }

    /** A preview serves the worktree as it is, so the image of its former release brings no former code. */
    public function testAPreviewIsNotPutBackOnItsFormerRelease(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['kind' => 'preview', 'worktree' => $this->root]));
        $this->withoutPendingMigrations();
        $started = [];
        $this->updater->runtime = $this->runtime(static function (array $instance, array $release) use (&$started): void {
            $started[] = $release['revision'];
            throw new WorkflowError('The web server did not start.');
        });
        $this->failUpdate(automatic: false);
        self::assertSame(['new'], $started);
        self::assertSame('blocked', $this->store->load('persistent')['phase']);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function phasesOfAFailedRevision(): iterable
    {
        yield 'after a fallback' => [['phase' => 'ready']];
        yield 'after a failed build' => [['phase' => 'preparation_failed']];
        yield 'after a retry that was killed during its build' => [['phase' => 'preparing']];
        yield 'after a start that was killed in its preflight' => [['phase' => 'preflight', 'readiness' => null]];
        yield 'after a retry of a stopped instance that was killed' => [['phase' => 'preparing', 'running_revision' => null, 'readiness' => null]];
    }

    /**
     * Docker starts no container of the instance again after a restart of the host.
     *
     * @param array<string,mixed> $state
     */
    #[DataProvider('phasesOfAFailedRevision')]
    public function testTheReleaseThatServesInPlaceOfAFailedOneStartsAgainAfterARestart(array $state): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['failed_revision' => 'new', 'failure_cause' => 'The new pair did not become ready.'], $state));
        $this->updater->builder = $this->createMock(ReleaseBuilder::class);
        $this->updater->builder->expects(self::never())->method('prepare');
        $this->withoutPendingMigrations();
        $started = [];
        $running = false;
        $this->updater->runtime = $this->runtime(static function (array $instance, array $release) use (&$started, &$running): void {
            $started[] = $release['revision'];
            $running = true;
        }, static function () use (&$running): bool {
            return $running;
        });
        foreach ([1, 2] as $tick) {
            $this->updater->update('persistent', automatic: true);
            self::assertSame(['old'], $started, 'tick ' . $tick);
            $saved = $this->store->load('persistent');
            self::assertSame(['ready', 'old', 'new'], [$saved['phase'], $saved['running_revision'], $saved['failed_revision']]);
            self::assertSame('Release new failed; release old serves in its place.', $saved['failure']);
            self::assertSame('The new pair did not become ready.', $saved['failure_cause']);
        }
    }

    /** A terminal that closes during `make dev-update OPTIONS=--retry` kills it while the former release serves. */
    public function testAKilledRetryLeavesTheFormerReleaseServing(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['phase' => 'preparing', 'failed_revision' => 'new', 'failure' => null]));
        $this->updater->runtime = $this->runtime(static fn(): never => self::fail('A release that serves was started again.'));
        $this->updater->update('persistent', automatic: true);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old', 'Release new failed; release old serves in its place.'], [$saved['phase'], $saved['running_revision'], $saved['failure']]);
        self::assertSame(['web_ready' => true], $saved['readiness']);
    }

    /** Containers alone say nothing about a start that was killed before its checks. */
    public function testAStartThatWasKilledBeforeItsReadinessIsRepeatedBesideRunningContainers(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['phase' => 'preflight', 'failed_revision' => 'new', 'readiness' => null]));
        $this->withoutPendingMigrations();
        $started = [];
        $this->updater->runtime = $this->runtime(static function (array $instance, array $release) use (&$started): void {
            $started[] = $release['revision'];
        });
        $this->updater->update('persistent', automatic: true);
        self::assertSame(['old'], $started);
        self::assertSame('ready', $this->store->load('persistent')['phase']);
    }

    /** @return iterable<string,array{string}> */
    public static function phasesOfAStop(): iterable
    {
        yield 'stopped' => ['stopped'];
        yield 'stopping' => ['stopping'];
    }

    #[DataProvider('phasesOfAStop')]
    public function testAStopIsNotUndoneForTheSakeOfAFailedRevision(string $phase): void
    {
        $this->store->save('persistent', array_replace($this->stopping(), ['phase' => $phase, 'failed_revision' => 'new']));
        $this->updater->runtime = $this->runtime(static fn(): never => self::fail('A stopped instance was started.'), static fn(): bool => false);
        $this->updater->update('persistent', automatic: true);
        self::assertSame($phase, $this->store->load('persistent')['phase']);
    }

    /** @return iterable<string,array{array<string,mixed>,list<string>,string,list<string>}> */
    public static function failedRevisionsWithoutAFormerRelease(): iterable
    {
        yield 'its images are gone' => [[], ['fixture-app_image'], 'the images of the release that served before it are no longer in the Docker daemon',
            ['Release old runs without services (the Compose file is older than the services of today). It has to start as a whole.']];
        yield 'there was none' => [['phase' => 'preparing', 'release' => null, 'running_revision' => null, 'readiness' => null], [], 'no release served before it', []];
    }

    /**
     * @param array<string,mixed> $state
     * @param list<string> $missing
     * @param list<string> $found
     */
    #[DataProvider('failedRevisionsWithoutAFormerRelease')]
    public function testAFailedRevisionIsNotBuiltAgainWithoutAFormerReleaseButReported(array $state, array $missing, string $reason, array $found): void
    {
        file_put_contents($this->root . '/missing-images.json', json_encode($missing, JSON_THROW_ON_ERROR));
        $this->store->save('persistent', array_replace($this->instance, ['failed_revision' => 'new'], $state));
        $this->updater->builder = $this->createMock(ReleaseBuilder::class);
        $this->updater->builder->expects(self::never())->method('prepare');
        $this->updater->runtime = $this->runtime(static fn(): never => self::fail('A release without images was started.'), static fn(): bool => false);
        foreach ([1, 2] as $tick) {
            $this->updater->update('persistent', automatic: true);
            $saved = $this->store->load('persistent');
            self::assertSame(['preparation_failed', 'new'], [$saved['phase'], $saved['failed_revision']]);
            self::assertSame('Release new failed before, and ' . $reason . '. Run make dev-update OPTIONS=--retry.', $saved['failure']);
            self::assertSame([...$found, ...array_fill(0, $tick, $saved['failure'])], $this->notices, 'The journal says once what was found, and at each check why the instance is down.');
        }
    }

    /** A stop goes on once it has begun, so the signal counts only for the wait, from its first line on. */
    public function testCtrlCAtTheFirstLineOfAWaitEndsIt(): void
    {
        $lock = $this->store->lock('persistent');
        $runner = new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean(), ignoreCancellation: true));
        $updater = new Updater($this->store, $runner, notice: static function (): void {
            Process::kill((int) getmypid(), SIGINT);
        });
        // A wait that misses the signal ends when the lock is free.
        $timer = Timer::after(3000, $lock->release(...));
        try {
            $updater->down('persistent');
            self::fail('The stop went on.');
        } catch (CommandFailure $error) {
            self::assertSame([130, 'Stopped while waiting for another operation on this instance.'], [$error->getCode(), $error->getMessage()]);
        } finally {
            Timer::clear($timer);
            $lock->release();
            $runner->close();
        }
    }

    /** A migration has no time limit, so a stop beside it can wait for hours. */
    public function testAStopSaysWhatItWaitsForAndTheWaitCostsNoneOfItsBudget(): void
    {
        $this->store->save('persistent', array_replace($this->instance, ['phase' => 'preparing']));
        $ready = $this->root . '/lock-is-held';
        $holder = $this->runner->start(new ProcessSpec(['flock', $this->store->directory('persistent') . '/operation.lock', 'sh', '-c', 'touch "$1"; sleep 2', 'holder', $ready]));
        while (!is_file($ready)) {
            $this->runner->pump();
            usleep(1000);
        }
        $deadline = $this->runner->context->deadline;
        $this->updater->down('persistent');
        $this->runner->wait($holder);
        self::assertCount(1, $this->notices);
        self::assertMatchesRegularExpression('/^Waiting for another operation on this instance to end: it builds a release\. Process \d+ does it\.$/', $this->notices[0]);
        self::assertGreaterThan($deadline + 1, $this->runner->context->deadline);
        self::assertSame('stopped', $this->store->load('persistent')['phase']);
    }

    /** Recovering the restart of a former release must not lead back to the revision that failed. */
    public function testARecoveredRestartOfTheFormerReleaseStillKnowsTheFailedRevision(): void
    {
        $this->interrupt(['prepared_release' => $this->old, 'failed_revision' => 'new']);
        $this->withoutPendingMigrations();
        $this->updater->update('persistent', automatic: true);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old', 'new'], [$saved['phase'], $saved['running_revision'], $saved['failed_revision']]);
    }

    /** @return iterable<string,array{bool}> */
    public static function startsOfTheSavedRelease(): iterable
    {
        yield 'an update' => [false];
        yield 'a recovery' => [true];
    }

    #[DataProvider('startsOfTheSavedRelease')]
    public function testAReleaseThatFailsIsNotStartedASecondTimeAsItsOwnPredecessor(bool $recovery): void
    {
        $updater = $this->stoppedAtRunningRevision($this->createStub(ReleaseBuilder::class));
        $started = [];
        $updater->runtime = $this->runtime(static function (array $instance, array $release) use (&$started): void {
            $started[] = $release['revision'];
            throw new WorkflowError('The web server did not start.');
        }, static fn(): bool => false);
        $this->updater = $updater;
        $this->withoutPendingMigrations();
        if ($recovery) {
            $this->interrupt(['prepared_release' => $this->old]);
        }
        $this->failUpdate();
        self::assertSame(['old'], $started);
        self::assertSame('blocked', $this->store->load('persistent')['phase']);
    }

    private function failUpdate(bool $automatic = true): void
    {
        try {
            $this->updater->update('persistent', automatic: $automatic);
        } catch (WorkflowError) {
            return;
        }
        self::fail('The failed start was not reported.');
    }

    /**
     * @param \Closure(array<string,mixed>, array<string,mixed>): void $up
     * @param (\Closure(): bool)|null $running
     */
    private function runtime(\Closure $up, ?\Closure $running = null): ComposeRuntime
    {
        $runtime = $this->createStub(ComposeRuntime::class);
        $runtime->method('write')->willReturnCallback(static fn(array $instance): array => $instance);
        $runtime->method('ready')->willReturn(['web_ready' => true]);
        $runtime->method('running')->willReturnCallback($running ?? static fn(): bool => true);
        $runtime->method('up')->willReturnCallback(static function (array &$instance, array $release) use ($up): void {
            $up($instance, $release);
        });
        return $runtime;
    }

    /** The former code does not run on a schema that a later release has changed. */
    public function testAnActivationThatFailsAfterAMigrationDoesNotRestartThePreviousRelease(): void
    {
        $this->migrate(static fn(array $instance): array => [
            ...$instance, 'database_mutation_started' => true, 'database_mutation_confirmed' => true,
        ]);
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->method('running')->willReturn(true);
        $workers->expects(self::once())->method('start')->willThrowException(new WorkflowError('Worker create was not confirmed.'));
        $this->updater->workers = $workers;
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('The failed activation was not reported.');
        } catch (WorkflowError $error) {
            self::assertSame('Worker create was not confirmed.', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertSame(['blocked', null, true], [$saved['phase'], $saved['running_revision'], $saved['database_mutation_started']]);
        $this->assertAutomaticUpdateNeedsAPerson();
        self::assertSame([], $this->notices);
    }

    public function testTheCodeOfAReleaseBuildsTheSourceItWasGivenAndStartsIt(): void
    {
        $this->withoutPendingMigrations();
        $builder = $this->createMock(ReleaseBuilder::class);
        $builder->expects(self::never())->method('checkout');
        $builder->expects(self::once())->method('prepare')->with(self::anything(), ['revision' => 'new', 'source' => $this->new['source']])->willReturn($this->new);
        $this->updater->builder = $builder;
        $this->updater->carryOut($this->handover(ReleaseHandover::START));
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new', 'new'], [$saved['phase'], $saved['running_revision'], $saved['prepared_release']['revision']]);
        self::assertArrayNotHasKey('error', $saved['handover']);
    }

    public function testTheCodeOfAReleaseReportsAFailureAndLeavesTheFormerReleaseToOthers(): void
    {
        $this->withoutPendingMigrations();
        $started = [];
        $this->updater->runtime = $this->runtime(static function (array $instance, array $release) use (&$started): never {
            $started[] = $release['revision'];
            throw new WorkflowError("The pooler ended with status 64.\nIts log is in the daemon.");
        });
        try {
            $this->updater->carryOut($this->handover(ReleaseHandover::START));
            self::fail('The failed start was not reported.');
        } catch (WorkflowError) {
            $saved = $this->store->load('persistent');
            self::assertSame(['activating', null, ['new']], [$saved['phase'], $saved['running_revision'], $started]);
            self::assertSame('The pooler ended with status 64.', $saved['handover']['error']);
            self::assertArrayNotHasKey('failed_revision', $saved);
        }
    }

    public function testTheCodeOfAReleaseStartsNothingOnceTheInstanceWasStoppedDuringItsBuild(): void
    {
        $this->store->setEnabled('persistent', false);
        $this->updater->runtime = $this->runtime(static fn(): never => self::fail('A stopped instance was started.'));
        $this->updater->carryOut($this->handover(ReleaseHandover::START));
        $saved = $this->store->load('persistent');
        self::assertSame(['preparing', true], [$saved['phase'], $saved['handover']['declined']]);
    }

    public function testTheCodeOfTheFormerReleaseStartsItInPlaceOfTheFailedOne(): void
    {
        $started = [];
        $this->updater->runtime = $this->runtime(static function (array $instance, array $release) use (&$started): void {
            $started[] = $release['revision'];
        });
        $this->updater->carryOut($this->handover(ReleaseHandover::RESTORE, ['phase' => 'activating', 'database_mutation_started' => false], ['failed_revision' => 'new']));
        $saved = $this->store->load('persistent');
        self::assertSame([['old'], 'ready', 'old', 'new'], [$started, $saved['phase'], $saved['running_revision'], $saved['failed_revision']]);
    }

    public function testAReleaseBringsItsControllerToTheAutomaticUpdatesOnceItIsReady(): void
    {
        $this->withoutPendingMigrations();
        $payload = new ControllerPayload($this->store->root);
        $payload->publish(ReleaseHandover::ownSource());
        $installed = $payload->selectedGeneration();
        self::assertNull($payload->selectedRevision());

        // The source of this release has no controller that could be installed, which is no fault of the start.
        $this->updater->carryOut($this->handover(ReleaseHandover::START));
        self::assertSame([$installed, 'ready'], [$payload->selectedGeneration(), $this->store->load('persistent')['phase']]);
        self::assertStringStartsWith('The automatic updates keep their former controller: ', $this->notices[0]);

        $this->updater->carryOut($this->handover(ReleaseHandover::START, details: ['source' => ReleaseHandover::ownSource(), 'retained' => true]));
        self::assertSame([$installed, 'old'], [$payload->selectedGeneration(), $this->store->load('persistent')['running_revision']], 'A saved release can be older than the controller.');

        $this->updater->carryOut($this->handover(ReleaseHandover::START, details: ['source' => ReleaseHandover::ownSource()]));
        self::assertSame('new', $payload->selectedRevision());
        $this->updater->carryOut($this->handover(ReleaseHandover::RESTORE, ['phase' => 'activating'], ['revision' => 'old', 'source' => ReleaseHandover::ownSource(), 'failed_revision' => 'new']));
        self::assertSame('new', $payload->selectedRevision(), 'A former release does not bring its former controller back.');
    }

    /** @return iterable<string,array{list<string>,list<string>}> */
    public static function missingParts(): iterable
    {
        yield 'the pair' => [['workers'], ['services ', 'retire', 'prepare', 'start', 'ready']];
        yield 'the log agent' => [['log-agent'], ['services log-agent']];
        yield 'the database and the pair that lost it' => [['postgres', 'workers'], ['services postgres', 'web answers', 'retire', 'prepare', 'start', 'ready']];
    }

    /**
     * @param list<string> $missing
     * @param list<string> $expected
     */
    #[DataProvider('missingParts')]
    public function testTheCodeOfAReleaseStartsOnlyWhatIsMissingOfIt(array $missing, array $expected): void
    {
        $steps = [];
        $runtime = $this->createMock(ComposeRuntime::class);
        $runtime->expects(self::once())->method('startMissing')->willReturnCallback(static function (array $instance, array $services) use (&$steps): void {
            $steps[] = 'services ' . implode(',', $services);
        });
        foreach (['write', 'up', 'prepare', 'down'] as $step) {
            $runtime->expects(self::never())->method($step);
        }
        $runtime->method('ready')->willReturnCallback(static function () use (&$steps): array {
            $steps[] = 'web answers';
            return ['web_ready' => true];
        });
        $this->updater->runtime = $runtime;
        $workers = $this->createStub(WorkerDeployment::class);
        foreach (['retire', 'prepare', 'start', 'ready'] as $step) {
            $workers->method($step)->willReturnCallback(static function () use (&$steps, $step): void {
                $steps[] = $step;
            });
        }
        $this->updater->workers = $workers;
        $this->updater->carryOut($this->handover(ReleaseHandover::REPAIR, ['phase' => 'ready'], ['missing' => $missing]));
        self::assertSame($expected, $steps);
        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'old', true], [$saved['phase'], $saved['running_revision'], $saved['readiness']['workers_ready']]);
        self::assertFileDoesNotExist($this->updater->gateway->directory . '/routes.json', 'The gateway was not told to do anything else.');
        // After a restart of the host the shared gateway is gone as well.
        $starts = array_filter(GatewayDockerState::calls($this->root), static fn(array $call): bool => array_slice($call, -3) === ['up', '-d', '--wait']);
        self::assertCount(in_array('postgres', $missing, true) ? 1 : 0, $starts);
    }

    /**
     * @param array<string,mixed> $state
     * @param array<string,mixed> $details
     * @return array<string,mixed> the record with a handover of the new release
     */
    private function handover(string $step, array $state = ['phase' => 'preparing'], array $details = []): array
    {
        $this->store->save('persistent', array_replace($this->instance, $state, ['handover' => [
            'id' => 'given', 'step' => $step, 'revision' => 'new', 'source' => $this->new['source'],
            'retained' => false, 'workers_removed' => false, 'while_enabled' => true, 'without_fallback' => false, ...$details,
        ]]));
        return $this->store->load('persistent') ?? [];
    }

    /** @return iterable<string,array{string}> */
    public static function phasesBeforeADatabaseChange(): iterable
    {
        foreach (['blocked', 'quiescing', 'checkpointing', 'activating'] as $phase) {
            yield $phase => [$phase];
        }
    }

    #[DataProvider('phasesBeforeADatabaseChange')]
    public function testAnAutomaticUpdateRecoversAnAttemptThatLeftTheDatabaseAsItWas(string $phase): void
    {
        $this->interrupt(['phase' => $phase, 'failure_cause' => 'Worker create was not confirmed.']);
        $this->withoutPendingMigrations();
        $this->updater->update('persistent', automatic: true);

        $saved = $this->store->load('persistent');
        self::assertSame(['ready', 'new', null], [$saved['phase'], $saved['running_revision'], $saved['failure_cause']]);
        $recovery = $saved['automatic_recovery'];
        self::assertSame(['new', 1, 'Worker create was not confirmed.'], [$recovery['revision'], $recovery['attempts'], $recovery['cause']]);
        self::assertLessThanOrEqual(time(), strtotime($recovery['succeeded_at']));
        self::assertStringStartsWith('Automatic recovery 1 of 4 for release new starts', $this->notices[0]);
        self::assertSame('Automatic recovery 1 of 4 for release new succeeded.', $this->notices[1]);
        $this->store->lock('persistent', blocking: false)->release();
    }

    public function testAutomaticRecoveriesPauseLongerEachTimeAndEndAfterTheFourth(): void
    {
        $this->interrupt();
        $tries = 0;
        $runtime = $this->createStub(ComposeRuntime::class);
        $runtime->method('write')->willReturnCallback(static function () use (&$tries): never {
            ++$tries;
            throw new WorkflowError('The network is gone.');
        });
        $this->updater->runtime = $runtime;
        foreach ([300, 900, 2700, null] as $index => $pause) {
            $before = time();
            try {
                $this->updater->update('persistent', automatic: true);
                self::fail('The failed recovery was not reported.');
            } catch (WorkflowError $error) {
                self::assertSame('The network is gone.', $error->getMessage());
            }
            $saved = $this->store->load('persistent');
            $recovery = $saved['automatic_recovery'];
            self::assertSame(['blocked', 'new', $index + 1, 4], [$saved['phase'], $recovery['revision'], $recovery['attempts'], $recovery['limit']]);
            self::assertStringContainsString('recovery ' . ($index + 1) . ' of 4 for release new failed', $saved['failure']);
            self::assertSame($saved['failure'], $this->notices[array_key_last($this->notices)]);
            self::assertSame('The network is gone.', $saved['failure_cause']);
            if ($pause === null) {
                self::assertNull($recovery['next_at']);
                break;
            }
            $next = strtotime($recovery['next_at']);
            self::assertGreaterThanOrEqual($before + $pause, $next);
            self::assertLessThanOrEqual(time() + $pause, $next);

            $observed = $tries;
            $this->updater->update('persistent', automatic: true);
            self::assertSame($observed, $tries, 'A tick within the pause tries nothing.');
            $saved['automatic_recovery']['next_at'] = date(DATE_ATOM, time() - 1);
            $this->store->save('persistent', $saved);
        }
        $observed = $tries;
        $this->assertAutomaticUpdateNeedsAPerson();
        self::assertSame($observed, $tries);
        self::assertSame(4, $this->store->load('persistent')['automatic_recovery']['attempts']);
    }

    /** A recovery that is killed never reports its failure, so it counts from its start. */
    public function testAnAutomaticRecoveryIsCountedBeforeItStarts(): void
    {
        $this->interrupt();
        $observed = null;
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willReturnCallback(function () use (&$observed): array {
            $observed ??= $this->store->load('persistent')['automatic_recovery'];
            return ['fresh' => false, 'pending' => []];
        });
        $this->updater->database = $database;
        $this->updater->update('persistent', automatic: true);
        self::assertSame(1, $observed['attempts']);
        self::assertGreaterThan(time(), strtotime($observed['next_at']));
    }

    public function testTriesOfAnEarlierRecoveryThatSucceededDoNotCount(): void
    {
        $this->interrupt(['automatic_recovery' => ['revision' => 'new', 'attempts' => 4, 'limit' => 4, 'succeeded_at' => date(DATE_ATOM), 'cause' => 'The network is gone.']]);
        $this->withoutPendingMigrations();
        $this->updater->update('persistent', automatic: true);
        self::assertStringStartsWith('Automatic recovery 1 of 4', $this->notices[0]);
        self::assertSame('ready', $this->store->load('persistent')['phase']);
    }

    /** Building the release anew can take many minutes, in which a person can stop the instance. */
    public function testARecoveryStartsNothingOnceTheInstanceWasStoppedDuringItsBuild(): void
    {
        $this->interrupt();
        file_put_contents($this->root . '/missing-images.json', json_encode([$this->new['images']['app_image']['resolvedId']], JSON_THROW_ON_ERROR));
        $this->updater->builder = $this->createStub(ReleaseBuilder::class);
        $this->updater->builder->method('prepare')->willReturnCallback(function (): array {
            $this->store->setEnabled('persistent', false);
            return array_replace($this->new, ['revision' => 'rebuilt']);
        });
        $this->updater->runtime = $this->runtime(static fn(): never => self::fail('A stopped instance was started.'));
        $this->updater->update('persistent', automatic: true);
        self::assertSame('blocked', $this->store->load('persistent')['phase']);
        self::assertStringContainsString('the instance was stopped meanwhile', $this->notices[1]);
    }

    public function testARecoveryThatChangesTheDatabaseAndFailsIsNotRepeated(): void
    {
        $this->interrupt();
        $this->migrate(function (array $instance): array {
            $this->store->save('persistent', array_replace($instance, ['phase' => 'blocked', 'database_mutation_started' => true]));
            throw new WorkflowError('later migration failed');
        });
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('The failed migration was not reported.');
        } catch (WorkflowError $error) {
            self::assertSame('later migration failed', $error->getMessage());
        }
        $saved = $this->store->load('persistent');
        self::assertNull($saved['automatic_recovery']['next_at']);
        self::assertStringContainsString('no other one follows', $saved['failure']);
        $this->assertAutomaticUpdateNeedsAPerson();
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function attemptsForAPerson(): iterable
    {
        yield 'the database was changed' => [['database_mutation_started' => true]];
        yield 'the first setup is unfinished' => [['initialization' => 'initializing']];
        yield 'an adoption is under way' => [['initialization' => 'adopted', 'adoption' => ['containers' => []]]];
        yield 'no release was prepared' => [['prepared_release' => null]];
    }

    /** @param array<string,mixed> $state */
    #[DataProvider('attemptsForAPerson')]
    public function testAnAutomaticUpdateLeavesOtherAttemptsToAPerson(array $state): void
    {
        $this->interrupt($state);
        $runtime = $this->createMock(ComposeRuntime::class);
        $runtime->expects(self::never())->method('write');
        $this->updater->runtime = $runtime;
        $this->assertAutomaticUpdateNeedsAPerson();
        self::assertSame([], $this->notices);
    }

    /** @param array<string,mixed> $state */
    private function interrupt(array $state = []): void
    {
        $this->store->save('persistent', array_replace($this->instance, [
            'phase' => 'blocked', 'running_revision' => null, 'readiness' => null,
            'prepared_release' => $this->new, 'database_mutation_started' => false,
        ], $state));
    }

    /** @param \Closure(array<string,mixed>): array<string,mixed> $migration runs the one pending migration */
    private function migrate(\Closure $migration): void
    {
        $database = $this->createStub(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => ['next']]);
        $database->method('checkpoint')->willReturn(['target_revision' => 'new', 'verified' => false]);
        $database->method('rehearse')->willReturn(['target_revision' => 'new', 'verified' => true]);
        $database->method('migrate')->willReturnCallback($migration);
        $this->updater->database = $database;
    }

    private function withoutPendingMigrations(): void
    {
        $database = $this->createMock(Database::class);
        $database->method('inspect')->willReturn(['fresh' => false, 'pending' => []]);
        $database->expects(self::never())->method('migrate');
        $this->updater->database = $database;
    }

    private function assertAutomaticUpdateNeedsAPerson(): void
    {
        try {
            $this->updater->update('persistent', automatic: true);
            self::fail('Expected recovery requirement');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('explicit recovery with make dev-recover', $error->getMessage());
            self::assertSame($error->getMessage(), $this->store->load('persistent')['failure']);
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
