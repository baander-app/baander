<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Release\Updater;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\Runtime\Database;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\Tests\Support\RemovalDocker;
use Baander\DevEnvironment\WorkflowError;
use Baander\DevEnvironment\Worker\WorkerDeployment;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\CommandFailure;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DevelopmentRemovalTest extends TestCase
{
    private const string ID = 'preview-0123456789abcdef';
    private const string OTHER = 'preview-ffffffffffffffff';
    private string $root;
    private string $docker;
    private InstanceStateStore $store;
    private string $project;
    /** @var array<string,mixed> */
    private array $instance;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-removal-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->root);
        $this->docker = RemovalDocker::install($this->root . '/docker', $this->root);
        $this->store = new InstanceStateStore($this->root . '/state');
        $this->project = $this->store->project(self::ID);
        $this->instance = [
            'id' => self::ID,
            'kind' => 'preview',
            'project' => $this->project,
            'hostname' => self::ID . '.baander.test',
            'repository' => 'repository',
            'worktree' => $this->root . '/checkout',
            'phase' => 'stopped',
            'version' => 1,
            'docker' => DevelopmentCommandExecutor::target($this->docker, 'owned', 'daemon'),
            'compose_file' => $this->store->directory(self::ID) . '/compose.json',
            'media' => [],
            'libraries' => [],
        ];
        AtomicFile::writeJson($this->instance['compose_file'], ['services' => []]);
        $this->store->save(self::ID, $this->instance);
    }

    protected function tearDown(): void
    {
        new DevelopmentCommandExecutor()->execute(['rm', '-rf', '--', $this->root]);
    }

    private function updater(): Updater
    {
        return new Updater($this->store, new DevelopmentCommandExecutor(), environment: ProcessEnvironment::clean());
    }

    /** @return list<list<string>> */
    private function calls(): array
    {
        $path = $this->root . '/docker-calls.jsonl';
        return array_map(
            static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [],
        );
    }

    /** @param list<string> $arguments
     * @return list<list<string>>
     */
    private function callsStartingWith(array $arguments): array
    {
        return array_values(array_filter(
            $this->calls(),
            static fn(array $call): bool => array_slice($call, 0, count($arguments)) === $arguments,
        ));
    }

    /** Volumes of the fixture daemon; those named in $composed carry this instance's Compose project label.
     * @param list<string> $names
     * @param list<string> $composed
     */
    private function volumes(array $names, array $composed = []): void
    {
        AtomicFile::writeJson($this->root . '/volumes.json', array_map(
            fn(string $name): array => ['Name' => $name, 'Labels' => in_array($name, $composed, true) ? ['com.docker.compose.project' => $this->project] : []],
            $names,
        ));
    }

    /** @param array<string,string> $owners network name => owner label */
    private function networks(array $owners): void
    {
        $names = array_keys($owners);
        $networks = array_map(
            static fn(string $name, string $owner): array => ['Name' => $name, 'Labels' => ['app.baander.development.owner' => $owner]],
            $names,
            $owners,
        );
        AtomicFile::writeJson($this->root . '/networks.json', $networks);
    }

    /** @return list<string> */
    private function networkNames(): array
    {
        $json = (string) file_get_contents($this->root . '/networks.json');
        return array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'Name');
    }

    /** @return list<string> */
    private function volumeNames(): array
    {
        $path = $this->root . '/volumes.json';

        return (file_get_contents($path)
            |> (static fn(string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR))
            |> (static fn(array $volumes): array => array_column($volumes, 'Name')));
    }

    /** A receipt of the resource ledger whose container still exists in the fixture daemon.
     * @return array{receipt:string,name:string,id:string}
     */
    private function trackedContainer(): array
    {
        $token = bin2hex(random_bytes(16));
        $name = 'baander-container-' . bin2hex(random_bytes(16));
        $id = hash('sha256', $name);
        $receipt = $this->store->directory(self::ID) . '/runtime-seed-public.json';
        AtomicFile::writeJson($this->root . '/containers.json', [
            ['Id' => $id, 'Name' => '/' . $name, 'Config' => ['Labels' => ['org.baander.tooling.run' => $token]]],
        ]);
        AtomicFile::writeJson($receipt, [
            'version' => 1,
            'token' => $token,
            'target' => $this->instance['docker'],
            'resources' => [['kind' => 'container', 'name' => $name, 'id' => $id]],
        ]);

        return ['receipt' => $receipt, 'name' => $name, 'id' => $id];
    }

    public function testRemoveStopsThePreviewThenDeletesItsVolumesAndForgetsIt(): void
    {
        $ipc = $this->project . '-ipc-' . bin2hex(random_bytes(16));
        $foreign = [$this->otherProject() . '-database', 'retained-database', 'baander-qualification-drill-database'];
        $this->volumes([$this->project . '-database', $ipc, ...$foreign], composed: [$this->project . '-database']);
        $this->networks([$this->project . '-private' => self::ID, $this->otherProject() . '-private' => self::OTHER]);
        $this->updater()->remove(self::ID);
        self::assertSame([$this->otherProject() . '-private'], $this->networkNames(), 'only the instance\'s own private network goes');
        self::assertNull($this->store->load(self::ID));
        self::assertDirectoryDoesNotExist($this->store->root . '/' . self::ID);
        self::assertSame($foreign, $this->volumeNames());
        $compose = array_map(
            static fn(array $call): array => array_slice($call, 5),
            $this->callsStartingWith(['compose']),
        );
        self::assertSame(
            [['stop', '--timeout', '35', 'app', 'vite'], ['down', '--remove-orphans'], ['down', '--volumes', '--remove-orphans']],
            $compose,
            'the instance is stopped through the down path before its volumes go',
        );
        self::assertSame(
            [['volume', 'ls', '--quiet'], ['volume', 'rm', '--', $ipc], ['volume', 'ls', '--quiet']],
            $this->callsStartingWith(['volume']),
            'Compose removed its declared volumes; the remaining IPC store went by its project prefix',
        );
    }

    /** A terminal that closes ends the preview's controller, and Docker keeps the migration running. */
    #[TestWith(['down'])]
    #[TestWith(['remove'])]
    #[TestWith(['reset'])]
    public function testARunningMigrationKeepsItsDatabase(string $command): void
    {
        $this->instance['phase'] = 'database_mutating';
        $this->store->save(self::ID, $this->instance);
        ['receipt' => $receipt] = $this->trackedContainer();
        rename($receipt, dirname($receipt) . '/' . Database::MIGRATION_RECEIPT);
        $container = AtomicFile::readJson($this->root . '/containers.json')[0];
        AtomicFile::writeJson($this->root . '/containers.json', [[...$container, 'State' => ['Running' => true]]]);
        $this->volumes([$this->project . '-database']);
        $this->networks([]);
        try {
            $this->updater()->{$command}(self::ID);
            self::fail('The database was stopped under a migration.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('still changes the database in container', $error->getMessage());
        }
        self::assertSame([], $this->callsStartingWith(['compose']));
        self::assertSame([$this->project . '-database'], $this->volumeNames());
        self::assertSame('database_mutating', $this->store->load(self::ID)['phase']);

        AtomicFile::writeJson($this->root . '/containers.json', [[...$container, 'State' => ['Running' => false]]]);
        $this->updater()->{$command}(self::ID);
        self::assertNotSame([], $this->callsStartingWith(['compose']));
    }

    public function testRemoveDiscardsTheWorkerBootWithItsDatabase(): void
    {
        $this->volumes([]);
        $this->networks([]);
        $workers = $this->createMock(WorkerDeployment::class);
        $workers->expects(self::never())->method('retire');
        $workers->expects(self::once())->method('discard');
        $updater = $this->updater();
        $updater->workers = $workers;
        $updater->remove(self::ID);
        self::assertNull($this->store->load(self::ID));
    }

    /** @return iterable<string,array{string,bool}> */
    public static function volumeSelection(): iterable
    {
        yield 'Compose database volume' => ['{project}-database', true];
        yield 'pooler credentials volume' => ['{project}-pooler_credentials', true];
        yield 'worker IPC store of a boot' => ['{project}-ipc-0123456789abcdef0123456789abcdef', true];
        yield 'project name without a separator' => ['{project}', false];
        yield 'project name followed by another separator' => ['{project}_database', false];
        yield 'another preview of the same state root' => ['{other}-database', false];
        yield 'the persistent instance of the same state root' => ['{persistent}-database', false];
        yield 'adopted storage' => ['retained-database', false];
        yield 'qualification drill' => ['baander-qualification-drill-database', false];
    }

    #[DataProvider('volumeSelection')]
    public function testOnlyVolumesNamedAfterTheInstanceProjectAreRemoved(string $template, bool $removed): void
    {
        $name = str_replace(['{project}', '{other}', '{persistent}'], [$this->project, $this->otherProject(), $this->store->project('persistent')], $template);
        $this->volumes([$name, 'untouched-witness']);
        (new ComposeRuntime($this->store, new DevelopmentCommandExecutor()))->removeVolumes($this->instance);
        self::assertSame($removed ? ['untouched-witness'] : [$name, 'untouched-witness'], $this->volumeNames(), $name);
        self::assertCount($removed ? 1 : 0, $this->callsStartingWith(['volume', 'rm']));
    }

    private function otherProject(): string
    {
        return $this->store->project(self::OTHER);
    }

    public function testThePersistentInstanceIsRefusedBeforeAnythingChanges(): void
    {
        $project = $this->store->project('persistent');
        $this->store->save('persistent', [
            ...$this->instance,
            'id' => 'persistent',
            'kind' => 'persistent',
            'project' => $project,
            'compose_file' => $this->store->directory('persistent') . '/compose.json',
        ]);
        $path = $this->store->directory('persistent') . '/state.json';
        $original = file_get_contents($path);
        $this->volumes([$project . '-database']);
        try {
            $this->updater()->remove('persistent');
            self::fail('The persistent instance was removed.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('Only a preview can be removed', $error->getMessage());
            self::assertStringContainsString('persistent', $error->getMessage());
        }
        self::assertSame($original, file_get_contents($path));
        self::assertFileDoesNotExist($this->store->directory('persistent') . '/intent.json');
        self::assertSame([], $this->calls());
        self::assertSame([$project . '-database'], $this->volumeNames());
    }

    public function testResetDeletesTheVolumesAndKeepsWhatConfiguringTheInstanceRecorded(): void
    {
        $project = $this->store->project('persistent');
        $directory = $this->store->directory('persistent');
        $configured = [
            ...array_diff_key($this->instance, ['compose_file' => true]),
            'id' => 'persistent',
            'kind' => 'persistent',
            'project' => $project,
            'hostname' => 'baander.test',
            'tooling' => ['budgets' => ['process' => 120]],
            'media' => [['source' => '/srv/music', 'target' => '/media/music']],
            'libraries' => [['name' => 'Music', 'source' => '/srv/music', 'target' => '/media/music']],
        ];
        $this->store->save('persistent', [
            ...$configured,
            'compose_file' => $directory . '/compose.json',
            'initialization' => 'complete',
            'migration_hashes' => ['Version20261017000000.php' => 'applied'],
            'postgres_image' => 'sha256:database',
            'running_revision' => 'old',
        ]);
        AtomicFile::writeJson($directory . '/compose.json', ['services' => []]);
        AtomicFile::writeJson($directory . '/env.json', ['APP_SECRET' => 'kept']);
        $foreign = [$this->project . '-database', 'retained-database'];
        $this->volumes([$project . '-database', $project . '-secrets', ...$foreign]);
        $this->networks([$project . '-private' => 'persistent', $this->project . '-private' => self::ID]);

        $this->updater()->reset('persistent');

        self::assertEquals($configured, $this->store->load('persistent'), 'the next start finds a configured instance without a release or an initialized database');
        self::assertSame(['APP_SECRET' => 'kept'], AtomicFile::readJson($directory . '/env.json'));
        self::assertFalse($this->store->enabled('persistent'));
        self::assertSame($foreign, $this->volumeNames());
        self::assertSame([$this->project . '-private'], $this->networkNames());
    }

    /** @param array<string,mixed> $fields */
    #[TestWith([['adoption' => ['containers' => ['postgres' => 'id']]]])]
    #[TestWith([['volumes' => ['database' => 'retained-database']]])]
    #[TestWith([['state_mounts' => ['storage' => ['source' => '/srv/storage', 'target' => '/storage']]]])]
    public function testResetRefusesAnAdoptedInstanceBeforeAnythingChanges(array $fields): void
    {
        $this->store->save(self::ID, [...$this->instance, ...$fields]);
        $saved = $this->store->load(self::ID);
        $this->volumes([$this->project . '-database']);
        try {
            $this->updater()->reset(self::ID);
            self::fail('An adopted instance was reset.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('This instance was adopted', $error->getMessage());
        }
        self::assertSame($saved, $this->store->load(self::ID));
        self::assertSame([], $this->calls());
        self::assertSame([$this->project . '-database'], $this->volumeNames());
    }

    public function testAFailingDownStepDeletesNothing(): void
    {
        file_put_contents($this->root . '/fail-down', '1');
        $names = [$this->project . '-database', $this->project . '-redis'];
        $this->volumes($names);
        $directory = $this->store->directory(self::ID);
        try {
            $this->updater()->remove(self::ID);
            self::fail('A failed down step removed the preview.');
        } catch (CommandFailure $error) {
            self::assertSame(3, $error->getCode());
        }
        self::assertSame($names, $this->volumeNames());
        self::assertDirectoryExists($directory);
        self::assertSame(self::ID, $this->store->load(self::ID)['id']);
        self::assertSame('stopping', $this->store->load(self::ID)['phase'], 'a repeated down or remove continues from the saved phase');
        self::assertSame([], $this->callsStartingWith(['volume']));
        self::assertSame([], array_filter($this->calls(), static fn(array $call): bool => in_array('--volumes', $call, true)));
    }

    public function testAFailedStopLeavesStoppingAndASecondDownStopsThePreview(): void
    {
        $this->store->save(self::ID, array_replace($this->instance, [
            'phase' => 'ready',
            'running_revision' => 'running',
            'readiness' => ['web_ready' => true],
        ]));
        file_put_contents($this->root . '/fail-stop', '1');
        try {
            $this->updater()->down(self::ID);
            self::fail('A failed stop completed the down.');
        } catch (CommandFailure $error) {
            self::assertSame(4, $error->getCode());
        }
        $saved = $this->store->load(self::ID);
        self::assertSame('stopping', $saved['phase']);
        self::assertNull($saved['running_revision']);
        self::assertNull($saved['readiness']);
        self::assertSame('running', $saved['last_ready_revision']);

        unlink($this->root . '/fail-stop');
        $this->updater()->down(self::ID);
        self::assertSame('stopped', $this->store->load(self::ID)['phase']);
        self::assertSame(
            [['stop', '--timeout', '35', 'app', 'vite'], ['stop', '--timeout', '35', 'app', 'vite'], ['down', '--remove-orphans']],
            array_map(static fn(array $call): array => array_slice($call, 5), $this->callsStartingWith(['compose'])),
        );
    }

    public function testAnUnresolvedReceiptIsSettledByItsLedgerBeforeTheVolumesAreSelected(): void
    {
        $tracked = $this->trackedContainer();
        $this->volumes([$this->project . '-database']);
        $this->updater()->remove(self::ID);
        self::assertDirectoryDoesNotExist($this->store->directory(self::ID));
        $calls = $this->calls();
        $inspect = array_search(['container', 'inspect', '--', $tracked['name']], $calls, true);
        $removal = array_search(['rm', '--force', '--volumes', '--', $tracked['id']], $calls, true);
        $listing = array_search(['volume', 'ls', '--quiet'], $calls, true);
        self::assertIsInt($inspect);
        self::assertIsInt($removal);
        self::assertIsInt($listing);
        self::assertLessThan($listing, $removal, 'the ledger removed the tracked container before any volume was selected');
        self::assertSame([], json_decode((string) file_get_contents($this->root . '/containers.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testAReceiptTheLedgerCannotSettleKeepsTheSavedState(): void
    {
        $tracked = $this->trackedContainer();
        file_put_contents($this->root . '/fail-container-rm', '1');
        $ipc = $this->project . '-ipc-' . bin2hex(random_bytes(16));
        $this->volumes([$ipc]);
        try {
            $this->updater()->remove(self::ID);
            self::fail('An unsettled receipt was deleted with its instance.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('Retry receipt: ' . $tracked['receipt'], $error->getMessage());
        }
        self::assertFileExists($tracked['receipt']);
        self::assertSame(self::ID, $this->store->load(self::ID)['id']);
        self::assertSame([$ipc], $this->volumeNames());
    }

    public function testTheStateDirectoryRefusesToGoWhileAReceiptRemains(): void
    {
        $tracked = $this->trackedContainer();
        try {
            $this->store->remove(self::ID);
            self::fail('A receipt was deleted with its directory.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('Recover unresolved resources before removing this instance: ' . $tracked['receipt'], $error->getMessage());
        }
        self::assertFileExists($tracked['receipt']);
        self::assertSame(self::ID, $this->store->load(self::ID)['id']);
    }

    public function testASavedProjectThatIsNotTheInstancesOwnSelectsNoVolume(): void
    {
        $this->store->save(self::ID, array_replace($this->instance, ['project' => 'baander']));
        $this->volumes([$this->otherProject() . '-database']);
        try {
            $this->updater()->remove(self::ID);
            self::fail('A foreign project name selected volumes.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('does not belong to this instance', $error->getMessage());
        }
        self::assertSame([], $this->callsStartingWith(['volume']));
        self::assertSame([$this->otherProject() . '-database'], $this->volumeNames());
        self::assertSame(self::ID, $this->store->load(self::ID)['id']);
    }

    public function testAPreviewThatNeverGeneratedARuntimeIsForgottenWithoutComposeCommands(): void
    {
        $instance = $this->instance;
        unset($instance['compose_file']);
        $this->store->save(self::ID, $instance);
        $this->updater()->remove(self::ID);
        self::assertNull($this->store->load(self::ID));
        self::assertSame([], $this->callsStartingWith(['compose']));
    }

    public function testRemovalUnlinksSavedSymlinksWithoutFollowingThem(): void
    {
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/keep', 'retained');
        symlink($this->root . '/outside', $this->store->directory(self::ID) . '/linked');
        $this->updater()->remove(self::ID);
        self::assertFileExists($this->root . '/outside/keep');
        self::assertDirectoryDoesNotExist($this->store->root . '/' . self::ID);
    }

    public function testAVolumeInUseStopsRemovalBeforeTheSavedStateIsForgotten(): void
    {
        $ipc = $this->project . '-ipc-' . bin2hex(random_bytes(16));
        $this->volumes([$ipc]);
        file_put_contents($this->root . '/fail-volume-rm', '1');
        try {
            $this->updater()->remove(self::ID);
            self::fail('A volume in use was forgotten with its instance.');
        } catch (CommandFailure $error) {
            self::assertSame(1, $error->getCode());
        }
        self::assertSame([$ipc], $this->volumeNames());
        self::assertSame(self::ID, $this->store->load(self::ID)['id']);
    }

    public function testANetworkOwnedByAnotherInstanceStopsRemovalBeforeTheSavedStateIsForgotten(): void
    {
        $this->networks([$this->project . '-private' => self::OTHER]);
        try {
            $this->updater()->remove(self::ID);
            self::fail('A foreign network was removed with the instance.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString('is not owned by this instance', $error->getMessage());
        }
        self::assertSame([$this->project . '-private'], $this->networkNames());
        self::assertSame([], $this->callsStartingWith(['network', 'rm']));
        self::assertSame(self::ID, $this->store->load(self::ID)['id']);
    }
}
