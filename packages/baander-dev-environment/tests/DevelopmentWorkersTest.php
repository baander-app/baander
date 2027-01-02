<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\DeploymentContainerRecipe as ApplicationRecipe;
use App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment;
use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\TargetResolver;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Deployment\Workers\Lifecycle;
use Baander\Deployment\Workers\StateStore;
use Baander\DevEnvironment\Host\CapturedConnections;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\Tests\Support\DeploymentContainerRecipe;
use Baander\DevEnvironment\Worker\InstanceWorkerStateStore;
use Baander\DevEnvironment\Worker\WorkerDeployment;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use Baander\Tests\Tooling\Support\DevDataTestCase;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use Baander\Tests\Tooling\Support\WorkerCommandExecutor;
use Baander\Tests\Tooling\Support\WorkerReadinessArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class DevelopmentWorkersTest extends DevDataTestCase
{
    private bool $retainQualificationEvidence = false;

    protected function tearDown(): void
    {
        if (!$this->retainQualificationEvidence) {
            parent::tearDown();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $docker = $this->root . '/docker';
        copy(dirname(__DIR__, 3) . '/tests/Support/Tooling/Fixtures/development-lifecycle-docker.php', $docker);
        chmod($docker, 0700);
        AtomicFile::writeJson($this->root . '/daemon.json', ['daemonId' => 'daemon']);
        $this->instance['docker'] = DevelopmentCommandExecutor::target($docker, 'fixture');
        $this->release['target'] = $this->instance['docker'];
        $this->release['images']['worker_image']['resolvedId'] = 'sha256:' . str_repeat('a', 64);
    }

    /**
     * The daemon holds every image except a fixture boot's controller tag and the images a test
     * names as lost.
     *
     * @param \Closure(non-empty-list<string>,?string,?array<string,string>):(string|ProcessResult) $callback
     * @param list<string> $lost
     */
    private function runner(\Closure $callback, array $lost = []): WorkerCommandExecutor
    {
        return new WorkerCommandExecutor(static function (array $arguments, ?string $input, ?array $environment) use ($callback, $lost): string|ProcessResult {
            $command = array_search('image', $arguments, true);
            $image = $arguments[array_key_last($arguments)];
            if ($command !== false && ($arguments[$command + 1] ?? null) === 'inspect'
                && (str_starts_with($image, 'baander-worker-controller:') || in_array($image, $lost, true))) {
                return new ProcessResult(1, null, false, false, '', 'Error response from daemon: No such image: ' . $image, 0);
            }
            if ($command !== false && ($arguments[$command + 1] ?? null) === 'inspect' && in_array('{{.Id}}', $arguments, true)) {
                return $image;
            }
            if ($command !== false && ($arguments[$command + 1] ?? null) === 'ls') {
                return '';
            }
            return $callback($arguments, $input, $environment);
        });
    }

    /** @param \Closure(array<string,mixed>,string):array<string,mixed> $callback */
    private function lifecycle(\Closure $callback, ?DevelopmentCommandExecutor $runner = null): WorkerDeployment
    {
        return new class ($this->store, $runner ?? $this->catalogRunner([]), $callback) extends WorkerDeployment {
            private readonly InstanceStateStore $testStore;
            private readonly DevelopmentCommandExecutor $testRunner;
            /** @param \Closure(array<string,mixed>,string):array<string,mixed> $callback */
            public function __construct(InstanceStateStore $store, DevelopmentCommandExecutor $runner, private readonly \Closure $callback)
            {
                $this->testStore = $store;
                $this->testRunner = $runner;
                parent::__construct($store, $runner);
            }
            protected function lifecycle(array $instance): Lifecycle
            {
                return new class (new InstanceWorkerStateStore($this->testStore, $instance), $this->testRunner, $this->callback) extends Lifecycle {
                    public function __construct(StateStore $store, CommandExecutor $runner, private readonly \Closure $callback)
                    {
                        parent::__construct($store, $runner, ProcessEnvironment::clean());
                    }
                    public function invoke(array $record, string $action): array
                    {
                        return ($this->callback)($record, $action);
                    }
                    protected function readinessDelay(): void {}
                };
            }
        };
    }
    /** @return array<string,mixed> */
    private function workerInstance(string $bootId = 'saved-boot'): array
    {
        $directory = $this->root . '/workers';
        AtomicFile::writeJson(
            $directory . '/manifest.json',
            [
                'namespace' => 'fixture-project',
                'bootId' => $bootId,
                'mediaMounts' => [],
                'imageId' => 'worker-image',
            ],
        );
        AtomicFile::writeJson($directory . '/credentials.json', ['private' => 'secret']);
        return $this->instance + [
            'phase' => 'activating',
            'workers' => [
                'directory' => $directory,
                'operator_image' => 'sha256:saved',
                'boot_id' => $bootId,
                'layout' => ['version' => 1, 'root' => '/var/www/html'],
                'socket' => '/var/run/docker.sock',
            ],
        ];
    }
    /** @return array<string,mixed> */
    private function unregisteredStatus(): array
    {
        return [
            'namespace' => 'fixture-project',
            'bootId' => 'saved-boot',
            'retirement' => 'unregistered',
            'reservation' => 'none',
            'units' => [],
        ];
    }

    public function testUncertainCreateIsDurableAndCannotBeRetriedOrStarted(): void
    {
        $instance = $this->workerInstance();
        $actions = [];
        $workers = $this->lifecycle(static function (array $instance, string $action) use (&$actions): array {
            $actions[] = $action;
            throw new WorkflowError('unconfirmed');
        });
        try {
            $workers->start($instance);
            self::fail('Unconfirmed create accepted');
        } catch (WorkflowError) {
        }
        self::assertSame(['create'], $actions);
        self::assertSame('create_unconfirmed', $this->store->load('persistent')['workers']['phase']);
        self::assertSame('create_unconfirmed', $instance['workers']['phase']);
        try {
            $workers->start($instance);
            self::fail('Create retried');
        } catch (WorkflowError) {
        }
        self::assertSame(['create'], $actions);
    }

    public function testFailedRetirementPreservesSavedController(): void
    {
        $instance = $this->workerInstance();
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('unconfirmed'));
        try {
            $workers->retire($instance);
            self::fail('Unconfirmed retirement accepted');
        } catch (WorkflowError) {
        }
        self::assertSame('sha256:saved', $this->store->load('persistent')['workers']['operator_image']);
        self::assertSame('retirement_unconfirmed', $this->store->load('persistent')['workers']['phase']);
    }

    public function testUnregisteredBootWithoutReservationUnitsOrContainersRetiresLocally(): void
    {
        $instance = $this->workerInstance();
        $status = $this->unregisteredStatus();
        $actions = [];
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '');
        $workers = $this->lifecycle(
            static function (array $instance, string $action) use (&$actions, $status): array {
                $actions[] = $action;
                return $status;
            },
            $runner,
        );
        $workers->retire($instance);
        self::assertSame(['status'], $actions);
        self::assertSame('retired', $instance['workers']['phase']);
        self::assertArrayNotHasKey('operator_lost', $instance['workers']);
        // The daemon is first asked whether it still holds the operator image.
        self::assertCount(7, $runner->calls);
        self::assertSame(['image', 'inspect', '--format', '{{.Id}}', 'sha256:saved'], array_slice($runner->calls[1]['arguments'], -5));
        self::assertContains('label=app.baander.worker.boot-id=saved-boot', $runner->calls[3]['arguments']);
    }

    public function testBootWhoseOperatorImageLeftTheDaemonRetiresWithoutTheOperatorOnceNoContainerExists(): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'ready';
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '', ['sha256:saved']);
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('The lost operator was invoked.'), $runner);
        self::assertTrue($workers->operatorLost($instance));
        $workers->assertRetirable($instance);
        $workers->retire($instance);
        self::assertSame('retired', $instance['workers']['phase']);
        self::assertTrue($instance['workers']['controller_tag_cleaned']);
        // The record keeps that the boot's registration was never retired by its operator.
        self::assertTrue($this->store->load('persistent')['workers']['operator_lost']);
        self::assertTrue($workers->operatorLost($this->store->load('persistent')));
        self::assertTrue(array_any($runner->calls, static fn(array $call): bool => in_array('label=app.baander.worker.boot-id=saved-boot', $call['arguments'], true)));
        self::assertFalse(array_any($runner->calls, static fn(array $call): bool => (bool) array_intersect(['create', 'run', 'start', 'rm', 'stop', 'kill'], $call['arguments'])));
    }

    public function testABootWhoseContainersWereRemovedRetiresThroughAnotherReleasesOperator(): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'retirement_unconfirmed';
        $calls = [];
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '');
        $workers = $this->lifecycle(function (array $record, string $action) use (&$calls): array {
            $calls[] = [$record['operator_image'], $action];
            return $action === 'status' ? [...$this->unregisteredStatus(), 'retirement' => 'pending'] : ['state' => 'retired'];
        }, $runner);
        $workers->retireRemoved($instance, 'sha256:new-release');
        self::assertSame([['sha256:new-release', 'status'], ['sha256:new-release', 'recover-removed']], $calls);
        self::assertSame(['retired', 'sha256:saved'], [$this->store->load('persistent')['workers']['phase'], $instance['workers']['operator_image']]);
    }

    /**
     * The registration goes with the database, so neither a present nor a lost operator is asked.
     *
     * @param list<string> $missingImages
     */
    #[TestWith([[]])]
    #[TestWith([['sha256:saved']])]
    public function testADiscardedBootWithoutContainersNeedsNoOperator(array $missingImages): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'retirement_unconfirmed';
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '', $missingImages);
        $this->lifecycle(static fn(): array => throw new WorkflowError('The operator was invoked.'), $runner)->discard($instance);
        self::assertSame('retired', $this->store->load('persistent')['workers']['phase']);
    }

    public function testBootWhoseOperatorImageLeftTheDaemonIsRefusedWhileItsContainersExist(): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'ready';
        $this->store->save('persistent', $instance);
        $saved = $this->store->load('persistent');
        $runner = $this->runner(static fn(array $arguments): string => match (true) {
            in_array('info', $arguments, true) => '{"ID":"daemon"}',
            in_array('ps', $arguments, true) => "control-container\nexecution-container\n",
            default => '',
        }, ['sha256:saved']);
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('The lost operator was invoked.'), $runner);
        foreach ([$workers->assertRetirable(...), $workers->retire(...)] as $operation) {
            try {
                $operation($instance);
                self::fail('A boot with surviving containers was retired without its operator.');
            } catch (WorkflowError $error) {
                self::assertStringContainsString('sha256:saved is no longer in the Docker daemon', $error->getMessage());
                self::assertStringContainsString('saved-boot', $error->getMessage());
                self::assertStringContainsString('control-container, execution-container', $error->getMessage());
            }
        }
        self::assertSame('ready', $instance['workers']['phase']);
        self::assertSame($saved, $this->store->load('persistent'));
        self::assertFalse(array_any($runner->calls, static fn(array $call): bool => (bool) array_intersect(['create', 'run', 'start', 'rm', 'stop', 'kill', 'volume'], $call['arguments'])));
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function foreignManifests(): iterable
    {
        yield 'namespace' => [['namespace' => 'another-project', 'bootId' => 'saved-boot']];
        yield 'boot' => [['namespace' => 'fixture-project', 'bootId' => 'another-boot']];
        yield 'neither recorded' => [[]];
    }

    /** @param array<string,mixed> $identity */
    #[DataProvider('foreignManifests')]
    public function testLostOperatorNeverRetiresABootWhoseManifestNamesAnotherBoot(array $identity): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'ready';
        AtomicFile::writeJson($instance['workers']['directory'] . '/manifest.json', $identity + ['mediaMounts' => [], 'imageId' => 'worker-image']);
        $this->store->save('persistent', $instance);
        $saved = $this->store->load('persistent');
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '', ['sha256:saved']);
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('The lost operator was invoked.'), $runner);
        foreach ([$workers->assertRetirable(...), $workers->retire(...)] as $operation) {
            try {
                $operation($instance);
                self::fail('A manifest of another boot authorized retirement without the operator.');
            } catch (WorkflowError $error) {
                self::assertSame('Worker cleanup identity differs from the saved manifest.', $error->getMessage());
            }
        }
        self::assertSame('ready', $instance['workers']['phase']);
        self::assertSame($saved, $this->store->load('persistent'));
        // The daemon was never asked for the containers of a boot the record does not own.
        self::assertFalse(array_any($runner->calls, static fn(array $call): bool => (bool) array_intersect(['ps', 'volume', 'rm'], $call['arguments'])));
    }

    public function testLostOperatorNeverRetiresABootWhoseManifestIsMissing(): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'ready';
        unlink($instance['workers']['directory'] . '/manifest.json');
        $this->store->save('persistent', $instance);
        $saved = $this->store->load('persistent');
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '', ['sha256:saved']);
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('The lost operator was invoked.'), $runner);
        foreach ([$workers->assertRetirable(...), $workers->retire(...)] as $operation) {
            try {
                $operation($instance);
                self::fail('A boot without its manifest was taken to have no containers.');
            } catch (WorkflowError $error) {
                self::assertStringContainsString('Cannot read saved state; preserve it for recovery', $error->getMessage());
                self::assertStringContainsString('manifest.json', $error->getMessage());
            }
        }
        self::assertSame('ready', $instance['workers']['phase']);
        self::assertSame($saved, $this->store->load('persistent'));
        self::assertFalse(array_any($runner->calls, static fn(array $call): bool => (bool) array_intersect(['ps', 'volume', 'rm'], $call['arguments'])));
    }

    /** @return iterable<string,array{array<string,mixed>,bool}> */
    public static function operatorDemands(): iterable
    {
        yield 'retired' => [['phase' => 'retired'], false];
        yield 'preparing, never admitted' => [['phase' => 'preparing', 'preparation' => ['version' => 1]], false];
        yield 'prepared, never admitted' => [['phase' => 'prepared', 'preparation' => ['version' => 1]], false];
        yield 'preparing without preparation evidence' => [['phase' => 'preparing'], true];
        yield 'started' => [['phase' => 'started'], true];
    }

    /** @param array<string,mixed> $record */
    #[DataProvider('operatorDemands')]
    public function testOnlyABootThatRetiresThroughItsOperatorCanHaveLostIt(array $record, bool $needsOperator): void
    {
        $instance = $this->workerInstance();
        $instance['workers'] = array_replace($instance['workers'], $record);
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '', ['sha256:saved']);
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('The lost operator was invoked.'), $runner);
        self::assertSame($needsOperator, $workers->operatorLost($instance));
        if ($needsOperator) {
            self::assertSame(['image', 'inspect', '--format', '{{.Id}}', 'sha256:saved'], array_slice($runner->calls[1]['arguments'], -5));
            return;
        }
        // A boot that retires without its operator never has the daemon asked for the image.
        $workers->assertRetirable($instance);
        self::assertSame([], $runner->calls);
    }

    public function testResolvableOperatorImageKeepsRetirementWithTheOperator(): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'ready';
        $actions = [];
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '');
        $workers = $this->lifecycle(static function (array $instance, string $action) use (&$actions): array {
            $actions[] = $action;
            return ['state' => 'retired'];
        }, $runner);
        self::assertFalse($workers->operatorLost($instance));
        $workers->assertRetirable($instance);
        $workers->retire($instance);
        self::assertSame(['status', 'recover'], $actions);
        self::assertSame('retired', $instance['workers']['phase']);
        self::assertArrayNotHasKey('operator_lost', $instance['workers']);
    }

    /** @return iterable<string,array{bool}> */
    public static function orphanQueries(): iterable
    {
        yield 'orphan' => [false];
        yield 'query failure' => [true];
    }
    #[DataProvider('orphanQueries')]
    public function testUnregisteredOrphanOrQueryFailureBlocksCleanup(bool $queryFailure): void
    {
        $instance = $this->workerInstance();
        $status = $this->unregisteredStatus();
        $runner = $this->runner(static function (array $arguments) use ($queryFailure): string {
            if (in_array('info', $arguments, true)) {
                return '{"ID":"daemon"}';
            }
            if ($queryFailure) {
                throw new WorkflowError('query failed');
            }
            return 'orphan-id';
        });
        try {
            $this->lifecycle(static fn(): array => $status, $runner)->retire($instance);
            self::fail('Unsafe cleanup accepted');
        } catch (WorkflowError) {
        }
        self::assertSame('retirement_unconfirmed', $this->store->load('persistent')['workers']['phase']);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function changedStatus(): iterable
    {
        yield 'namespace' => [['namespace' => 'different']];
        yield 'boot' => [['bootId' => 'different']];
        yield 'retirement' => [['retirement' => 'pending']];
        yield 'reservation' => [['reservation' => 'another_boot']];
        yield 'units' => [['units' => ['control' => ['createClaimed' => true]]]];
    }
    /** @param array<string,mixed> $change */
    #[DataProvider('changedStatus')]
    public function testUnregisteredCleanupRequiresMatchingIdentityAndNoReservationOrUnits(array $change): void
    {
        $instance = $this->workerInstance();
        $status = array_replace($this->unregisteredStatus(), $change);
        $actions = [];
        $workers = $this->lifecycle(static function (array $instance, string $action) use (&$actions, $status): array {
            $actions[] = $action;
            return $action === 'status' ? $status : ['state' => 'pending'];
        });
        try {
            $workers->retire($instance);
            self::fail('Unconfirmed recovery accepted');
        } catch (WorkflowError) {
        }
        self::assertSame(['status', 'recover'], $actions);
        self::assertSame('retirement_unconfirmed', $instance['workers']['phase']);
    }

    public function testSuccessfulStartWaitsForReadinessObservation(): void
    {
        $instance = $this->workerInstance();
        $workers = $this->lifecycle(static fn(array $instance, string $action): array => $action === 'readiness' ? ['readiness' => 'ready'] : []);
        $workers->start($instance);
        self::assertSame('started', $instance['workers']['phase']);
        $workers->ready($instance, timeout: 0);
        self::assertSame('ready', $instance['workers']['phase']);
        self::assertSame($instance['project'], $instance['workers']['namespace']);
        self::assertSame($instance['docker'], $instance['workers']['target']);
    }

    public function testStartWaitsForBothUnitsReadinessRecordsBeforeItsOneOperatorRun(): void
    {
        $boot = str_repeat('a', 32);
        $instance = $this->workerInstance($boot);
        $events = [];
        $ids = ['control' => str_repeat('c', 64), 'execution' => str_repeat('e', 64)];
        // The execution unit's record reads not ready twice before both read ready.
        $pending = 2;
        $runner = $this->runner(static function (array $arguments) use (&$events, &$pending, $ids, $boot): string {
            self::assertNotContains('exec', $arguments);
            if (in_array('info', $arguments, true)) {
                return '{"ID":"daemon"}';
            }
            if (in_array('ps', $arguments, true)) {
                return implode("\n", $ids);
            }
            if (in_array('inspect', $arguments, true)) {
                return json_encode(array_map(
                    static fn(string $unit): array => ['Id' => $ids[$unit], 'Image' => 'worker-image', 'State' => ['Running' => true],
                        'Config' => ['Labels' => ['app.baander.worker.namespace' => 'fixture-project', 'app.baander.worker.boot-id' => $boot, 'app.baander.worker.role' => $unit]]],
                    ['control', 'execution'],
                ), JSON_THROW_ON_ERROR);
            }
            if (in_array('cp', $arguments, true)) {
                $unit = array_search(strstr($arguments[count($arguments) - 2], ':', true), $ids, true);
                $ready = $unit === 'control' || $pending-- <= 0;
                $events[] = $unit . ($ready ? ' ready' : ' not ready');
                $json = json_encode(['namespace' => 'fixture-project', 'bootId' => $boot, 'unit' => $unit, 'ready' => $ready], JSON_THROW_ON_ERROR);
                return WorkerReadinessArchive::of($unit, $json);
            }
            return '';
        });
        $workers = $this->lifecycle(static function (array $instance, string $action) use (&$events): array {
            $events[] = $action;
            return $action === 'readiness' ? ['readiness' => 'ready'] : [];
        }, $runner);
        $workers->start($instance);
        $workers->ready($instance);
        self::assertSame('ready', $instance['workers']['phase']);
        self::assertSame(['create', 'start', 'control ready', 'execution not ready', 'control ready', 'execution not ready', 'control ready', 'execution ready', 'readiness'], $events);
    }

    public function testPrivateDocumentsTravelOnlyInBoundedStdin(): void
    {
        $instance = $this->workerInstance();
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '{"success":true,"action":"status","result":{"state":"retired"}}');
        self::assertSame(['state' => 'retired'], new WorkerDeployment($this->store, $runner)->invoke($instance, 'status'));
        $creation = array_find($runner->calls, static fn(array $call): bool => in_array('create', $call['arguments'], true));
        $call = array_find($runner->calls, static fn(array $call): bool => $call['input'] !== null);
        self::assertNotNull($creation);
        self::assertNotNull($call);
        $arguments = implode(' ', $creation['arguments']);
        self::assertStringNotContainsString($instance['workers']['directory'], $arguments);
        self::assertStringNotContainsString('secret', $arguments);
        self::assertStringContainsString('label=disable', $arguments);
        self::assertStringContainsString('--cap-drop ALL --cap-add DAC_READ_SEARCH', $arguments);
        self::assertContains('--read-only', $creation['arguments']);
        self::assertContains('/tmp:rw,noexec,nosuid,nodev,size=16m,mode=0700', $creation['arguments']);
        self::assertStringContainsString('mode=0700', $arguments);
        $documents = json_decode($call['input'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['manifest', 'credentials'], array_keys($documents));
        self::assertSame(['private' => 'secret'], json_decode($documents['credentials'], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame([], glob($this->root . '/resource-*.json'));
        self::assertSame([], glob($instance['workers']['directory'] . '/*-resources.json'));
    }

    public function testAnUnresolvedOperatorRunOfTheSameActionBlocksTheNextRun(): void
    {
        $instance = $this->workerInstance();
        $receipt = $instance['workers']['directory'] . '/operator-' . hash('xxh128', 'status') . '-resources.json';
        AtomicFile::write($receipt, 'retained unresolved receipt');
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '{"success":true,"action":"status","result":{"state":"retired"}}');
        $this->expectExceptionMessage('must be recovered before retrying: ' . $receipt);
        new WorkerDeployment($this->store, $runner)->invoke($instance, 'status');
    }

    /** @return iterable<string,array{bool}> */
    public static function operatorDiagnosticDestinations(): iterable
    {
        yield 'private diagnostic' => [true];
        yield 'unwritable diagnostic' => [false];
    }

    #[DataProvider('operatorDiagnosticDestinations')]
    public function testOperatorFailureRetainsBoundedRedactedOutputAndPrimaryError(bool $writable): void
    {
        $instance = $this->workerInstance();
        $database = 'postgresql://baander:private-password@database.baander.app/worker';
        AtomicFile::writeJson($instance['workers']['directory'] . '/credentials.json', [
            'controllerDatabaseUrl' => $database,
            'runtimeEnvironment' => ['APP_SECRET' => 'runtime-private', 'DATABASE_URL' => $database],
        ]);
        $log = $instance['workers']['directory'] . '/operator-' . hash('xxh128', 'status') . '.log';
        if (!$writable) {
            mkdir($log);
        }
        $stdout = json_encode(['success' => false, 'message' => 'stdout-marker ' . $database . ' runtime-private ' . str_repeat('o', 40000)], JSON_THROW_ON_ERROR);
        $runner = $this->runner(static fn(array $arguments): string|\Baander\Process\Execution\ProcessResult => in_array('info', $arguments, true)
            ? '{"ID":"daemon"}'
            : new ProcessResult(7, null, false, false, $stdout, 'stderr-marker ' . $database . ' runtime-private', 0));
        try {
            new WorkerDeployment($this->store, $runner)->invoke($instance, 'status');
            self::fail('Failed operator was accepted.');
        } catch (WorkflowError $error) {
            $primary = $error->getPrevious();
            self::assertNotNull($primary);
            self::assertSame('Unconfirmed operator result', $primary->getMessage());
            self::assertSame(7, $primary->getCode());
            self::assertSame(7, $error->getCode());
            if ($writable) {
                self::assertStringContainsString($log, $error->getMessage());
            }
        }
        if ($writable) {
            self::assertFileExists($log);
            self::assertSame(0600, fileperms($log) & 0777);
            self::assertLessThanOrEqual(65536, filesize($log));
            $output = file_get_contents($log);
            self::assertStringContainsString('stdout-marker', $output);
            self::assertStringContainsString('stderr-marker', $output);
            self::assertStringContainsString('[redacted]', $output);
            self::assertStringNotContainsString('runtime-private', $output);
            self::assertStringNotContainsString('private-password', $output);
        }
    }

    public function testMissingSavedSourceDoesNotPreventObservationButStillBlocksCreation(): void
    {
        $instance = $this->workerInstance();
        $path = $instance['workers']['directory'] . '/manifest.json';
        $manifest = AtomicFile::readJson($path);
        $manifest['mediaMounts'] = [['source' => $this->root . '/unavailable-source', 'target' => '/media/movies', 'role' => 'source', 'readOnly' => true]];
        AtomicFile::writeJson($path, $manifest);
        $original = file_get_contents($path);
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : '{"success":true,"action":"status","result":{"state":"retired"}}');
        $workers = new WorkerDeployment($this->store, $runner);
        self::assertSame(['state' => 'retired'], $workers->invoke($instance, 'status'));
        self::assertSame($original, file_get_contents($path));
        $creation = array_find($runner->calls, static fn(array $call): bool => in_array('create', $call['arguments'], true));
        self::assertContains('--read-only', $creation['arguments']);
        self::assertContains($this->root . '/unavailable-source:ro,noexec,nosuid,nodev,size=1m,mode=0555', $creation['arguments']);
        self::assertDirectoryDoesNotExist($this->root . '/unavailable-source');
        $creations = count(array_filter($runner->calls, static fn(array $call): bool => in_array('create', $call['arguments'], true)));
        try {
            $workers->invoke($instance, 'create');
            self::fail('Creation admitted unavailable source media.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('source directory changed', $error->getMessage());
        }
        $createCalls = array_filter($runner->calls, static fn(array $call): bool => in_array('create', $call['arguments'], true));
        self::assertSame($creations, count($createCalls));
    }

    public function testHistoricalRetirementUsesOnlyTheSavedOperatorImageLayout(): void
    {
        $instance = $this->workerInstance();
        unset($instance['workers']['layout']);
        $path = $instance['workers']['directory'] . '/manifest.json';
        $manifest = AtomicFile::readJson($path);
        $manifest['mediaMounts'] = [['source' => $this->root . '/missing-historical-source', 'target' => '/media/movies', 'role' => 'source', 'readOnly' => true]];
        AtomicFile::writeJson($path, $manifest);
        $runner = $this->runner(static function (array $arguments): string {
            if (in_array('info', $arguments, true)) {
                return '{"ID":"daemon"}';
            }
            if (in_array('image', $arguments, true) && in_array('inspect', $arguments, true)) {
                return '[{"Id":"sha256:saved","Config":{"WorkingDir":"/srv/historical-operator","Env":["APP_HOME=/srv/historical-operator"]}}]';
            }
            return '{"success":true,"action":"status","result":{"state":"retired"}}';
        });
        self::assertSame(['state' => 'retired'], new WorkerDeployment($this->store, $runner)->invoke($instance, 'status'));
        self::assertTrue(array_any($runner->calls, static fn(array $call): bool => in_array('image', $call['arguments'], true)
            && in_array('sha256:saved', $call['arguments'], true)));
        self::assertDirectoryDoesNotExist($this->root . '/missing-historical-source');
    }

    public function testRetirementUsesReadOnlyPrivatePlaceholdersForNestedHistoricalSources(): void
    {
        $source = $this->root . '/unavailable';
        $manifest = ['mediaMounts' => [
            ['source' => $source, 'target' => '/media', 'role' => 'source', 'readOnly' => true],
            ['source' => $source . '/movies', 'target' => '/movies', 'role' => 'source', 'readOnly' => true],
        ]];
        self::assertSame(['--tmpfs', $source . '/movies:ro,noexec,nosuid,nodev,size=1m,mode=0555'], WorkerDeployment::retirementMountArguments($manifest, '/var/www/html'));
        self::assertDirectoryDoesNotExist($source);
        self::assertSame(['--tmpfs', '/run/media/unavailable:ro,noexec,nosuid,nodev,size=1m,mode=0555'], WorkerDeployment::retirementMountArguments(['mediaMounts' => [['source' => '/run/media/unavailable', 'target' => '/media', 'role' => 'source', 'readOnly' => true]]], '/var/www/html'));
    }

    public function testRetirementPlaceholdersCannotObscureHelperRuntimePaths(): void
    {
        foreach (['/', '/operator/manifest.json', '/var/run/docker.sock', '/usr/local/bin/php', '/var/www/html/vendor', '/media/../operator'] as $source) {
            try {
                WorkerDeployment::retirementMountArguments(['mediaMounts' => [['source' => $source, 'target' => '/media', 'role' => 'source', 'readOnly' => true]]], '/var/www/html');
                self::fail('Unsafe helper placeholder accepted.');
            } catch (WorkflowError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @phpstan-impure */
    private function recipeFingerprint(DeploymentContainerRecipe $recipe): string
    {
        return $recipe->fingerprint();
    }

    public function testHistoricalRecipeIdentityDoesNotNeedSourceContents(): void
    {
        $source = $this->root . '/helper-empty-source/movies';
        try {
            DeploymentContainerRecipe::verifySourceDirectory($source);
            self::fail('Historical admission unexpectedly accepted a missing directory.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('existing canonical absolute directory', $error->getMessage());
        }
        mkdir($source, 0700, true);
        $recipe = new DeploymentContainerRecipe(
            'historical-pair',
            str_repeat('a', 32),
            'daemon',
            'sha256:' . str_repeat('b', 64),
            ['/usr/local/bin/php', '/var/www/html/bin/worker-supervisor.php'],
            'historical-network',
            128 * 1024 ** 2,
            1000000000,
            64,
            DeploymentUnit::Control,
            [0],
            'historical-ipc',
            mediaMounts: [['source' => $source, 'target' => '/media/movies', 'readOnly' => true, 'role' => 'source']],
            sourceMountPolicy: 'local-development',
        );
        $original = $this->recipeFingerprint($recipe);
        file_put_contents($source . '/unrelated-media', 'media is not an input to retirement');
        self::assertSame($original, $this->recipeFingerprint($recipe));
        unlink($source . '/unrelated-media');
        DeploymentContainerRecipe::verifySourceDirectory($source);
        DeploymentContainerRecipe::verifySourceDirectory(dirname($source));
        self::assertSame($original, $this->recipeFingerprint($recipe));
        $sourceEntries = array_diff(scandir($source), ['.', '..']);
        self::assertSame([], array_values($sourceEntries));
    }

    public function testTheDoubleAdmitsTheFoldersThatTheApplicationRecipeAdmits(): void
    {
        $folder = ['source' => $this->root, 'target' => '/media/movies', 'readOnly' => true, 'role' => 'source'];
        $admits = static function (string $recipe, array $mount, string $policy): bool {
            $unit = $recipe === DeploymentContainerRecipe::class
                ? ['memoryBytes' => 128 * 1024 ** 2, 'nanoCpus' => 1000000000, 'pidsLimit' => 64, 'cpuSet' => [0]]
                : ['appHome' => ApplicationLayout::load()->root, 'deploymentProfile' => new DeploymentProfile()];
            try {
                new $recipe(...[
                    'namespace' => 'historical-pair', 'bootId' => str_repeat('a', 32), 'daemonId' => 'daemon', 'imageId' => 'sha256:' . str_repeat('b', 64),
                    'command' => ['/usr/local/bin/php'], 'network' => 'historical-network', 'unit' => DeploymentUnit::Control, 'ipcVolume' => 'historical-ipc',
                    'mediaMounts' => [$mount], 'sourceMountPolicy' => $policy, ...$unit,
                ]);
                return true;
            } catch (\InvalidArgumentException) {
                return false;
            }
        };
        foreach ([
            [[], ['production' => true, 'local-development' => true]],
            [['source' => '/etc'], ['production' => false, 'local-development' => true]],
            [['source' => '/srv/a:b'], ['production' => false, 'local-development' => false]],
            [['target' => '/movies'], ['production' => false, 'local-development' => true]],
            [['readOnly' => false], ['production' => false, 'local-development' => false]],
        ] as [$changes, $expected]) {
            foreach ($expected as $policy => $admitted) {
                foreach ([ApplicationRecipe::class, DeploymentContainerRecipe::class] as $recipe) {
                    self::assertSame($admitted, $admits($recipe, [...$folder, ...$changes], $policy), $recipe . ' ' . $policy . ' ' . json_encode($changes, JSON_THROW_ON_ERROR));
                }
            }
        }
    }

    public function testOversizeCredentialsAreRefusedBeforeOperatorLaunch(): void
    {
        $instance = $this->workerInstance();
        file_put_contents($instance['workers']['directory'] . '/credentials.json', str_repeat('x', 8193));
        $runner = $this->catalogRunner([]);
        try {
            new WorkerDeployment($this->store, $runner)->invoke($instance, 'status');
            self::fail('Oversize input accepted');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('bounded file size', $error->getMessage());
        }
        self::assertCount(1, $runner->calls);
    }

    public function testChangedOrCommaContainingSourceIsRefused(): void
    {
        mkdir($this->root . '/library');
        symlink($this->root . '/library', $this->root . '/alias');
        foreach ([$this->root . '/alias', $this->root . '/missing', $this->root . '/comma,path'] as $source) {
            if (str_contains($source, ',')) {
                mkdir($source);
            }
            try {
                WorkerDeployment::sourceMountArguments(['mediaMounts' => [['role' => 'source', 'source' => $source]]]);
                self::fail('Unsafe source accepted');
            } catch (WorkflowError) {
                $this->addToAssertionCount(1);
            }
        }
        $arguments = WorkerDeployment::sourceMountArguments(['mediaMounts' => [['role' => 'source', 'source' => $this->root . '/library']]]);
        self::assertStringContainsString('readonly,bind-propagation=rprivate,bind-recursive=readonly', $arguments[1]);
    }

    /** @return array<string,string> */
    private function environment(): array
    {
        return [
            'APP_SECRET' => 'worker-parser-test',
            'DATABASE_URL' => 'postgresql://baander:test-only@database:5432/worker_operator_test?serverVersion=18&charset=utf8',
            'REDIS_URL' => 'redis://default:test-only@redis:6379',
            'MESSENGER_TRANSPORT_DSN' => 'redis://default:test-only@redis:6379/messages',
            'MEDIA_STORAGE_PATH' => '/storage/media',
            'CONVERT_STORAGE_PATH' => '/storage/conversions',
            'VAPID_PRIVATE_KEY' => 'instance-private-key',
            'VAPID_PUBLIC_KEY' => 'instance-public-key',
            'STREAM_URL_HMAC_SECRET' => 'instance-stream-secret',
        ];
    }
    private function preparationRunner(bool $reject = false, bool $failTag = false): WorkerCommandExecutor
    {
        return $this->runner(static function (array $arguments) use ($reject, $failTag): string|ProcessResult {
            if (in_array('info', $arguments, true)) {
                return '{"ID":"daemon","NCPU":2,"MemTotal":17179869184,"SecurityOptions":["name=seccomp,profile=builtin","name=cgroupns"]}';
            }
            if (in_array('context', $arguments, true)) {
                return '[{"Endpoints":{"docker":{"Host":"unix:///var/run/docker.sock"}}}]';
            }
            if ($reject && in_array('-i', $arguments, true)) {
                return new ProcessResult(1, null, false, false, '', 'validator rejected worker-parser-test', 0);
            }
            if ($failTag && in_array('tag', $arguments, true)) {
                return new ProcessResult(1, null, false, false, '', 'image tag failed', 0);
            }
            if (in_array('volume', $arguments, true) && in_array('create', $arguments, true)) {
                return $arguments[array_key_last($arguments)];
            }
            return json_encode([
                'version' => 2,
                'runtime' => ['phpHeapMiB' => 256, 'scheduledConsoleMiB' => 320],
                'autoscaling' => AtomicFile::readJson(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/autoscaling-profile.json'),
                'deployment' => AtomicFile::readJson(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/deployment-profile.json'),
            ], JSON_THROW_ON_ERROR);
        });
    }

    public function testAdoptedReadonlySourceIsPreservedAndIpcVolumeStaysInMemory(): void
    {
        mkdir($this->root . '/library');
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment());
        $this->instance['state_mounts']['media'] = [
            'type' => 'bind',
            'source' => $this->root . '/library',
            'target' => '/storage/media',
            'read_only' => true,
        ];
        $runner = $this->preparationRunner();
        new WorkerDeployment($this->store, $runner)->prepare($this->instance, $this->release);
        $manifest = AtomicFile::readJson($this->instance['workers']['directory'] . '/manifest.json');
        $validation = array_find($runner->calls, static fn(array $call): bool => in_array('-i', $call['arguments'], true));
        self::assertSame('www-data', $validation['arguments'][array_search('--user', $validation['arguments'], true) + 1]);
        self::assertNotContains('--cap-add', $validation['arguments']);
        $source = array_find($manifest['mediaMounts'], static fn(array $mount): bool => $mount['target'] === '/storage/media');
        self::assertSame(
            [
                'readOnly' => true,
                'role' => 'source',
                'source' => $this->root . '/library',
                'target' => '/storage/media',
            ],
            $source,
        );
        $volume = array_find($runner->calls, static fn(array $call): bool => in_array($manifest['ipcVolume'], $call['arguments'], true));
        self::assertSame(
            ['--opt', 'type=tmpfs', '--opt', 'device=tmpfs', '--opt', 'o=size=16m', $manifest['ipcVolume']],
            array_slice($volume['arguments'], -7),
        );
        self::assertTrue(array_any(
            $runner->calls,
            fn(array $call): bool => in_array(
                'baander-worker-controller:' . $this->instance['project'] . '-' . $manifest['bootId'],
                $call['arguments'],
                true,
            ),
        ));
        self::assertSame(0700, fileperms($this->instance['workers']['directory']) & 0777);
        self::assertSame([], glob($this->root . '/resource-*.json'));
        self::assertSame([$this->instance['workers']['directory'] . '/ipc-resources.json'], glob($this->instance['workers']['directory'] . '/*-resources.json'));
    }

    public function testWorkerCredentialsCarryTheVideoEncoderButNotTheSenderName(): void
    {
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment() + ['VIDEO_ENCODER' => 'h264_vaapi', 'MAIL_FROM_NAME' => 'Bånder']);
        new WorkerDeployment($this->store, $this->preparationRunner())->prepare($this->instance, $this->release);
        $runtime = AtomicFile::readJson($this->instance['workers']['directory'] . '/credentials.json')['runtimeEnvironment'];
        self::assertSame('h264_vaapi', $runtime['VIDEO_ENCODER']);
        self::assertArrayNotHasKey('MAIL_FROM_NAME', $runtime);
        ksort($runtime);
        self::assertSame($runtime, new DeploymentRuntimeEnvironment($runtime)->variables);
    }

    public function testWorkerCredentialsCarryTheConfiguredMovieMetadataToken(): void
    {
        AtomicFile::writeJson(
            $this->store->directory('persistent') . '/env.json',
            $this->environment() + ['TMDB_BEARER_TOKEN' => 'fixture-tmdb-token'],
        );

        new WorkerDeployment($this->store, $this->preparationRunner())->prepare($this->instance, $this->release);
        $runtime = AtomicFile::readJson($this->instance['workers']['directory'] . '/credentials.json')['runtimeEnvironment'];

        self::assertSame('fixture-tmdb-token', $runtime['TMDB_BEARER_TOKEN'] ?? null);
        ksort($runtime);
        self::assertSame($runtime, new DeploymentRuntimeEnvironment($runtime)->variables);
    }

    public function testWorkerCredentialsCarryTheConfiguredTvdbKeyAndLogLevel(): void
    {
        AtomicFile::writeJson(
            $this->store->directory('persistent') . '/env.json',
            $this->environment() + ['TVDB_API_KEY' => 'fixture-tvdb-key', 'BAANDER_LOG_LEVEL' => 'info'],
        );

        new WorkerDeployment($this->store, $this->preparationRunner())->prepare($this->instance, $this->release);
        $runtime = AtomicFile::readJson($this->instance['workers']['directory'] . '/credentials.json')['runtimeEnvironment'];

        self::assertSame('fixture-tvdb-key', $runtime['TVDB_API_KEY'] ?? null);
        self::assertSame('info', $runtime['BAANDER_LOG_LEVEL'] ?? null);
        ksort($runtime);
        self::assertSame($runtime, new DeploymentRuntimeEnvironment($runtime)->variables);
    }

    public function testDerivedBindIsRefusedBeforeSavingWorkerPointer(): void
    {
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment());
        $this->instance['state_mounts']['storage'] = ['type' => 'bind', 'source' => $this->root, 'target' => '/var/www/html/storage'];
        try {
            new WorkerDeployment($this->store, $this->preparationRunner())->prepare($this->instance, $this->release);
            self::fail('Derived bind accepted');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('requires a named volume', $error->getMessage());
        }
        self::assertArrayNotHasKey('workers', $this->instance);
    }

    public function testProductionValidationFailureDoesNotPublishWorkerOwnershipOrCreateVolumes(): void
    {
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment());
        $runner = $this->preparationRunner(true);
        try {
            new WorkerDeployment($this->store, $runner)->prepare($this->instance, $this->release);
            self::fail('Rejected manifest accepted');
        } catch (WorkflowError $error) {
            $logs = glob($this->store->directory('persistent') . '/workers/*/validation.log');
            self::assertCount(1, $logs);
            $log = $logs[0];
            self::assertStringContainsString($log, $error->getMessage());
            self::assertSame(0600, fileperms($log) & 0777);
            self::assertStringContainsString('validator rejected [redacted]', file_get_contents($log));
            self::assertStringNotContainsString('worker-parser-test', file_get_contents($log));
        }
        self::assertArrayNotHasKey('workers', $this->instance);
        self::assertArrayNotHasKey('workers', $this->store->load('persistent') ?? []);
        self::assertFalse(array_any($runner->calls, static fn(array $call): bool => array_slice($call['arguments'], 0, 2) === ['volume', 'create']));
        self::assertSame([], glob($this->root . '/resource-*.json'));
    }

    private function failPreparationAfterIpcVolume(): void
    {
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment());
        try {
            new WorkerDeployment($this->store, $this->preparationRunner(failTag: true))->prepare($this->instance, $this->release);
            self::fail('The failed image tag was ignored.');
        } catch (CommandFailure $error) {
            self::assertNotNull($error->result);
            self::assertStringContainsString('image tag failed', $error->result->stderr);
        }
    }

    private function volumeCleanupFixture(string $token): string
    {
        $docker = $this->instance['docker']['executable'];
        symlink(dirname(__DIR__, 3) . '/vendor', $this->root . '/vendor');
        file_put_contents($docker, '#!' . PHP_BINARY . "\n<?php\n"
            . '$arguments = array_slice($_SERVER["argv"], 3);' . "\n"
            . 'if ($arguments[0] === "info") { echo \'{"ID":"daemon"}\'; exit; }' . "\n"
            . 'putenv("WORKER_RESOURCE_COMMANDS=" . __DIR__ . "/cleanup-commands");' . "\n"
            . 'require __DIR__ . "/vendor/autoload.php";' . "\n"
            . '\\Baander\\Tests\\Tooling\\Support\\WorkerResourceState::handle($arguments);' . "\n");
        $volume = $this->instance['workers']['ipc_volume'];
        $path = $this->root . '/resource-' . $volume . '.json';
        AtomicFile::writeJson($path, ['Name' => $volume, 'Id' => $volume, 'kind' => 'volume', 'Labels' => ['org.baander.tooling.run' => $token]]);
        return $path;
    }

    public function testFailedPreparationRetiresWithoutInvokingAnUnadmittedOperator(): void
    {
        $this->failPreparationAfterIpcVolume();
        $directory = $this->instance['workers']['directory'];
        self::assertFileExists($directory . '/manifest.json');
        self::assertFileExists($directory . '/credentials.json');
        $receipt = AtomicFile::readJson($directory . '/ipc-resources.json');
        $volume = $this->volumeCleanupFixture($receipt['token']);
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('Unadmitted operator was invoked.'), $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : ''));
        $workers->retire($this->instance);
        self::assertSame('retired', $this->store->load('persistent')['workers']['phase']);
        self::assertFileDoesNotExist($directory . '/ipc-resources.json');
        self::assertFileDoesNotExist($volume);
        self::assertFileExists($directory . '/manifest.json');
    }

    public function testPreparingCleanupPreservesVolumeWhoseOwnershipChanged(): void
    {
        $this->failPreparationAfterIpcVolume();
        $volume = $this->volumeCleanupFixture('different-owner');
        $workers = $this->lifecycle(static fn(): array => throw new WorkflowError('Unadmitted operator was invoked.'), $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : ''));
        try {
            $workers->retire($this->instance);
            self::fail('Changed volume ownership was ignored.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('ownership does not match', $error->getMessage());
        }
        self::assertSame('preparing', $this->instance['workers']['phase']);
        self::assertFileExists($volume);
        self::assertFileExists($this->instance['workers']['directory'] . '/ipc-resources.json');
    }

    public function testPreparingCleanupRefusesUnexpectedWorkerContainers(): void
    {
        $this->failPreparationAfterIpcVolume();
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : 'unexpected-worker');
        try {
            $this->lifecycle(static fn(): array => throw new WorkflowError('Unadmitted operator was invoked.'), $runner)->retire($this->instance);
            self::fail('Unexpected workers were ignored.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('Unadmitted worker containers', $error->getMessage());
        }
        self::assertSame('preparing', $this->instance['workers']['phase']);
        self::assertFileExists($this->instance['workers']['directory'] . '/ipc-resources.json');
    }

    public function testChangedPreparingInputsCannotAuthorizeCleanup(): void
    {
        $this->failPreparationAfterIpcVolume();
        $path = $this->instance['workers']['directory'] . '/manifest.json';
        AtomicFile::writeJson($path, ['bootId' => 'another-boot']);
        $runner = $this->runner(static fn(): string => throw new WorkflowError('Cleanup must not reach Docker.'));
        try {
            $this->lifecycle(static fn(): array => throw new WorkflowError('Cleanup must not invoke operator.'), $runner)->retire($this->instance);
            self::fail('Changed preparation evidence was accepted.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('preparation', $error->getMessage());
        }
        self::assertSame([], $runner->calls);
        self::assertSame('preparing', $this->instance['workers']['phase']);
        self::assertFileExists($this->instance['workers']['directory'] . '/ipc-resources.json');
    }

    public function testLegacyMissingInputsNeverAuthorizeLocalCleanup(): void
    {
        $instance = $this->workerInstance();
        $instance['workers']['phase'] = 'preparing';
        $directory = $instance['workers']['directory'];
        unlink($directory . '/manifest.json');
        AtomicFile::write($directory . '/ipc-resources.json', 'unproven legacy ownership');
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true)
            ? '{"ID":"daemon"}'
            : throw new WorkflowError('Docker mutation must not run without inputs.'));
        try {
            new WorkerDeployment($this->store, $runner)->retire($instance);
            self::fail('Missing legacy inputs were accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('inputs are missing or unreadable', $error->getMessage());
        }
        // Only the daemon's identity and its hold on the operator image were read.
        self::assertCount(3, $runner->calls);
        self::assertContains('info', $runner->calls[0]['arguments']);
        self::assertContains('inspect', $runner->calls[1]['arguments']);
        self::assertContains('info', $runner->calls[2]['arguments']);
        self::assertSame('unproven legacy ownership', file_get_contents($directory . '/ipc-resources.json'));
    }

    public function testUnadmittedBootRequiresDurableCreationIntentBeforeInvokingOperator(): void
    {
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment());
        new WorkerDeployment($this->store, $this->preparationRunner())->prepare($this->instance, $this->release);
        $runner = $this->runner(static fn(): string => throw new WorkflowError('Unexpected Docker operation.'));
        foreach (['prepared', 'memory-only intent', 'different saved boot'] as $case) {
            if ($case !== 'prepared') {
                $this->instance['workers']['phase'] = 'create_unconfirmed';
            }
            if ($case === 'different saved boot') {
                $saved = $this->instance;
                $saved['workers']['boot_id'] = str_repeat('f', 32);
                $this->store->save('persistent', $saved);
            }
            try {
                new WorkerDeployment($this->store, $runner)->invoke($this->instance, 'create');
                self::fail('Creation bypassed durable admission intent.');
            } catch (WorkflowError $error) {
                self::assertStringContainsString('durable creation intent', $error->getMessage());
            }
        }
        self::assertSame([], $runner->calls);
    }

    public function testNewPreparedBootStartsThroughDurableAdmissionIntent(): void
    {
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment());
        new WorkerDeployment($this->store, $this->preparationRunner())->prepare($this->instance, $this->release);
        $runner = $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true)
            ? '{"ID":"daemon"}'
            : json_encode(['success' => true, 'action' => $arguments[array_key_last($arguments)], 'result' => new \stdClass()], JSON_THROW_ON_ERROR));
        new WorkerDeployment($this->store, $runner)->start($this->instance);
        self::assertSame('started', $this->store->load('persistent')['workers']['phase']);
    }

    /** @return iterable<string,array{bool}> */
    public static function confirmedRetirements(): iterable
    {
        yield 'unregistered' => [false];
        yield 'operator recovery' => [true];
    }

    #[DataProvider('confirmedRetirements')]
    public function testConfirmedRetirementCleansOnlyOwnedIpc(bool $recover): void
    {
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $this->environment());
        new WorkerDeployment($this->store, $this->preparationRunner())->prepare($this->instance, $this->release);
        $this->instance['workers']['phase'] = 'ready';
        $receipt = $this->instance['workers']['directory'] . '/ipc-resources.json';
        $volume = $this->volumeCleanupFixture(AtomicFile::readJson($receipt)['token']);
        $status = ['namespace' => $this->instance['project'], 'bootId' => $this->instance['workers']['boot_id'],
            'retirement' => $recover ? 'pending' : 'unregistered', 'reservation' => 'none', 'units' => []];
        $actions = [];
        $workers = $this->lifecycle(static function (array $instance, string $action) use ($status, &$actions): array {
            $actions[] = $action;
            return $action === 'status' ? $status : ['state' => 'retired'];
        }, $this->runner(static fn(array $arguments): string => in_array('info', $arguments, true) ? '{"ID":"daemon"}' : ''));
        $workers->retire($this->instance);
        self::assertSame($recover ? ['status', 'recover'] : ['status'], $actions);
        self::assertSame('retired', $this->instance['workers']['phase']);
        self::assertFileDoesNotExist($receipt);
        self::assertFileDoesNotExist($volume);
    }

    /** @return iterable<string,array{string}> */
    public static function observedPairs(): iterable
    {
        foreach ([
            'running',
            'control stopped',
            'execution stopped',
            'control absent',
            'execution absent',
            'empty',
            'namespace changed',
            'boot changed',
            'image changed',
            'duplicate role',
            'invalid state',
            'manifest changed',
        ] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('observedPairs')]
    public function testRunningObservationRequiresTheRecordedBootPair(string $case): void
    {
        $instance = $this->workerInstance();
        $containers = [];
        foreach (['control', 'execution'] as $role) {
            if ($case === $role . ' absent' || $case === 'empty') {
                continue;
            }
            $containers[] = [
                'Image' => 'worker-image',
                'Config' => ['Labels' => [
                    'app.baander.worker.namespace' => 'fixture-project',
                    'app.baander.worker.boot-id' => 'saved-boot',
                    'app.baander.worker.role' => $role,
                ]],
                'State' => ['Running' => $case !== $role . ' stopped', 'Health' => ['Status' => 'unhealthy']],
            ];
        }
        if ($case === 'namespace changed') {
            $containers[0]['Config']['Labels']['app.baander.worker.namespace'] = 'different';
        }
        if ($case === 'boot changed') {
            $containers[0]['Config']['Labels']['app.baander.worker.boot-id'] = 'different';
        }
        if ($case === 'image changed') {
            $containers[0]['Image'] = 'different';
        }
        if ($case === 'duplicate role') {
            $containers[1]['Config']['Labels']['app.baander.worker.role'] = 'control';
        }
        if ($case === 'invalid state') {
            $containers[0]['State']['Running'] = 'true';
        }
        if ($case === 'manifest changed') {
            AtomicFile::writeJson(
                $instance['workers']['directory'] . '/manifest.json',
                ['namespace' => 'different', 'bootId' => 'saved-boot'],
            );
        }
        $runner = $this->runner(static function (array $arguments) use ($containers): string {
            if (in_array('info', $arguments, true)) {
                return '{"ID":"daemon"}';
            }
            if (in_array('ps', $arguments, true)) {
                return $containers === [] ? '' : implode("\n", array_keys($containers));
            }
            return json_encode($containers, JSON_THROW_ON_ERROR);
        });
        if (in_array(
            $case,
            [
                'namespace changed',
                'boot changed',
                'image changed',
                'duplicate role',
                'invalid state',
                'manifest changed',
            ],
            true,
        )) {
            $this->expectException(WorkflowError::class);
        }
        self::assertSame($case === 'running', new WorkerDeployment($this->store, $runner)->running($instance));
    }

    /** @return iterable<string,array{string}> */
    public static function qualifiedTopologies(): iterable
    {
        yield 'default source' => ['default'];
        yield 'explicit source' => ['explicit'];
        yield 'replace default' => ['replace'];
        yield 'overlap refused' => ['overlap'];
        yield 'derived bind refused' => ['derived'];
        yield 'private transfer' => ['invoke'];
    }
    #[DataProvider('qualifiedTopologies')]
    public function testGeneratedManifestPassesProductionRecipes(string $topology): void
    {
        $environment = getenv();
        $imageReference = $environment['BAANDER_TEST_OPERATOR_IMAGE'] ?? '';
        if ($imageReference === '') {
            self::markTestSkipped('Requires BAANDER_TEST_OPERATOR_IMAGE naming a qualified local operator image.');
        }
        $borrowedNetwork = $environment['BAANDER_TEST_WORKER_NETWORK'] ?? '';
        if ($topology === 'invoke' && (empty($environment['BAANDER_TEST_WORKER_DATABASE_URL']) || $borrowedNetwork === '')) {
            self::markTestSkipped('Requires disposable migrated PostgreSQL via BAANDER_TEST_WORKER_DATABASE_URL and BAANDER_TEST_WORKER_NETWORK.');
        }
        $configuration = ToolingConfiguration::forRepository(dirname(__DIR__, 3), $environment);
        $commandEnvironment = ProcessEnvironment::clean($environment);
        $executor = new EngineExecutor(ExecutionContext::bounded(
            $configuration->budgets->seconds('workerOperator'),
            $commandEnvironment,
        ));
        try {
            $target = new TargetResolver($executor, $environment)->resolve($configuration->docker, $this->root . '/transport');
            $docker = new Client($executor, $target, $commandEnvironment);
            $inspection = json_decode($docker->run(['image', 'inspect', $imageReference])->stdout, true, flags: JSON_THROW_ON_ERROR)[0];
            $image = $inspection['Id'];
            self::assertMatchesRegularExpression('/^sha256:[a-f0-9]{64}$/D', $image);
            $layout = ApplicationLayout::fromImage($inspection);
            $project = 'baander-worker-parser-' . bin2hex(random_bytes(6));
            $this->instance['project'] = $project;
            $this->instance['hostname'] = 'workers.baander.app';
            $this->instance['network'] = $borrowedNetwork === '' ? $project : $borrowedNetwork;
            $this->instance['docker'] = $target->toArray();
            $this->release['layout'] = $layout->toArray();
            $this->release['target'] = $target->toArray();
            $this->release['effective']['budgets'] = $configuration->budgets->toArray();
            foreach ($this->release['images'] as &$role) {
                $role['resolvedId'] = $image;
                $role['daemonId'] = $target->daemonId;
                $role['reference'] = $imageReference;
            }
            unset($role);
            $applicationEnvironment = $this->environment();
            $applicationEnvironment['DATABASE_URL'] = $environment['BAANDER_TEST_WORKER_DATABASE_URL'] ?? $applicationEnvironment['DATABASE_URL'];
            AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', $applicationEnvironment);
            if (in_array($topology, ['explicit', 'replace', 'overlap'], true)) {
                mkdir($this->root . '/library');
                $this->release['effective']['media'] = [['source' => $this->root . '/library', 'target' => match ($topology) {
                    'explicit' => '/media/library', 'replace' => '/storage/media', default => '/storage/media/nested',
                }]];
            }
            if ($topology === 'derived') {
                $this->instance['state_mounts']['storage'] = ['type' => 'bind', 'source' => $this->root, 'target' => $layout->path('storage')];
            }
            $ledger = new ResourceLedger($this->root . '/qualification-resources.json', $docker, $commandEnvironment);
            $recordingExecutor = new class ($executor, $ledger, 3 + count($target->transportArguments)) implements CommandExecutor {
                public function __construct(
                    private readonly CommandExecutor $executor,
                    private readonly ResourceLedger $ledger,
                    private readonly int $prefixLength,
                ) {}
                public function run(
                    ProcessSpec $command,
                    CompletionPolicy $policy = new CompletionPolicy(),
                ): ProcessResult {
                    $arguments = array_slice($command->argv, $this->prefixLength);
                    if (array_slice($arguments, 0, 2) === ['volume', 'create']
                        && !array_any($arguments, static fn(string $argument): bool => str_starts_with($argument, 'org.baander.tooling.run='))) {
                        $name = array_pop($arguments);
                        $id = $this->ledger->create(ResourceKind::Volume, $name, array_slice($arguments, 2));
                        return $policy->complete(new ProcessResult(0, null, false, false, $id, '', 0), $command);
                    }
                    return $this->executor->run($command, $policy);
                }
                public function start(ProcessSpec $command): RunningProcess
                {
                    return $this->executor->start($command);
                }
                public function wait(
                    RunningProcess $process,
                    CompletionPolicy $policy = new CompletionPolicy(),
                ): ProcessResult {
                    return $this->executor->wait($process, $policy);
                }
                public function stop(RunningProcess $process, int $signal = 15): ProcessResult
                {
                    return $this->executor->stop($process, $signal);
                }
            };
            $ledger->scoped(function () use ($topology, $borrowedNetwork, $project, $ledger, $recordingExecutor, $commandEnvironment, $layout, $applicationEnvironment): void {
                if ($borrowedNetwork === '') {
                    $ledger->create(ResourceKind::Network, $project, ['--internal']);
                }
                $workers = new WorkerDeployment($this->store, $recordingExecutor, new CapturedConnections($recordingExecutor, $commandEnvironment));
                if (in_array($topology, ['overlap', 'derived'], true)) {
                    try {
                        $workers->prepare($this->instance, $this->release);
                        self::fail('Unsafe production topology accepted');
                    } catch (WorkflowError $error) {
                        self::assertStringContainsString($topology === 'overlap' ? 'Worker validation failed' : 'requires a named volume', $error->getMessage());
                    }
                    self::assertArrayNotHasKey('workers', $this->instance);
                    return;
                }
                $workers->prepare($this->instance, $this->release);
                $directory = $this->instance['workers']['directory'];
                $manifest = AtomicFile::readJson($directory . '/manifest.json');
                $mounts = array_column($manifest['mediaMounts'], null, 'target');
                self::assertSame('source', $mounts['/storage/media']['role']);
                self::assertTrue($mounts['/storage/media']['readOnly']);
                foreach (['/storage/conversions', $layout->path('storage'), $layout->path('var/transcode_state')] as $path) {
                    self::assertSame('derived', $mounts[$path]['role']);
                    self::assertFalse($mounts[$path]['readOnly']);
                }
                if (in_array($topology, ['explicit', 'replace'], true)) {
                    self::assertSame($this->root . '/library', $mounts[$topology === 'explicit' ? '/media/library' : '/storage/media']['source']);
                }
                $credentials = AtomicFile::readJson($directory . '/credentials.json')['runtimeEnvironment'];
                foreach (['VAPID_PRIVATE_KEY', 'VAPID_PUBLIC_KEY', 'STREAM_URL_HMAC_SECRET'] as $key) {
                    self::assertSame($applicationEnvironment[$key], $credentials[$key]);
                }
                self::assertSame('https://workers.baander.app', $credentials['APP_URL']);
                self::assertSame($credentials['APP_URL'], $credentials['DEFAULT_URI']);
                if ($topology === 'invoke') {
                    self::assertNotSame(0, stat('/proc/self')['uid'], 'Exercise the nonroot host to root operator boundary.');
                    self::assertSame(stat('/proc/self')['uid'], fileowner($directory));
                    self::assertSame(0700, fileperms($directory) & 0777);
                    self::assertSame(0600, fileperms($directory . '/credentials.json') & 0777);
                    $status = $workers->invoke($this->instance, 'status');
                    self::assertSame('unregistered', $status['retirement']);
                    self::assertSame('none', $status['reservation']);
                }
                $workers->retire($this->instance);
                self::assertSame('retired', $this->instance['workers']['phase']);
                self::assertFileDoesNotExist($directory . '/ipc-resources.json');
            }, $configuration->budgets->seconds('cleanup'));
        } catch (\Throwable $error) {
            $this->retainQualificationEvidence = file_exists($this->root . '/qualification-resources.json')
                || (glob($this->store->directory('persistent') . '/workers/*/*-resources.json') ?: []) !== [];
            if ($this->retainQualificationEvidence) {
                fwrite(STDERR, 'Retained qualification ownership and transport: ' . $this->root . "\n");
            }
            throw $error;
        } finally {
            $executor->close();
        }
    }
}
