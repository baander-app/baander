<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Shared\Infrastructure\Worker\DeploymentContainer;
use App\Shared\Infrastructure\Worker\DeploymentContainerRecipe;
use App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment;
use App\Shared\Infrastructure\Worker\DockerDeploymentCreate;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentInventory;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentRetirement;
use App\Shared\Infrastructure\Worker\RegisteredDeploymentStart;
use App\Tests\Support\FinalSchemaBootstrap;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Real committed PostgreSQL admission; controlled Docker frames do not prove actual containment. */
final class DockerDeploymentCreateTest extends TestCase
{
    private Connection $first;
    private Connection $second;
    private string $schema;
    /** @var array<string, mixed> */
    private array $params;
    /** @var list<Connection> */
    private array $extras = [];
    /** @var list<list<string>> */
    private array $commands = [];

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $this->first = RecordedConnection::open($this->params);
        $this->second = RecordedConnection::open($this->params);
        $this->schema = 'docker_create_test_' . bin2hex(random_bytes(8));
        $this->first->executeStatement('CREATE SCHEMA ' . $this->schema);
        foreach ([$this->first, $this->second] as $connection) {
            $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        }
        FinalSchemaBootstrap::bootstrap($this->first);
    }

    public function testCreateCommitsIntentBeforeDockerAndBindingBeforeReturning(): void
    {
        $recipe = $this->recipe();
        $creator = $this->creator($recipe, onCreate: function (array $arguments) use ($recipe): string {
            self::assertSame($recipe->createArguments(), $arguments);
            self::assertSame(0, $this->first->getTransactionNestingLevel());
            self::assertTrue((new DoctrineDeploymentInventory($this->second))->matchesCreate($recipe->namespace, $recipe->bootId, $recipe->unit, $recipe->daemonId, $recipe->fingerprint()), 'Independent observer sees committed intent before the external create.');
            return $this->containerId() . "\n";
        });
        $binding = $creator->create($recipe);
        self::assertEquals($this->binding(), $binding);
        self::assertSame(0, $this->first->getTransactionNestingLevel());
        self::assertEquals($binding, (new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
        self::assertNull($this->second->fetchOne('SELECT start_claimed_at FROM worker_deployment_containers'));
        self::assertSame(1, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    #[DataProvider('uncertainReplies')]
    public function testLostOrMalformedCreateReplyNeverAuthorizesAnotherCreate(bool $throw): void
    {
        $recipe = $this->recipe();
        $failure = new \RuntimeException('Fixture create acknowledgment lost.');
        $creator = $this->creator($recipe, onCreate: static function () use ($throw, $failure): string {
            if ($throw) {
                throw $failure;
            }
            return 'baander.app-invalid-create-id';
        });
        try {
            $creator->create($recipe);
            self::fail('An uncertain create must not return a binding.');
        } catch (\RuntimeException $caught) {
            if ($throw) {
                self::assertSame($failure, $caught);
            }
        }
        self::assertTrue((new DoctrineDeploymentInventory($this->second))->matchesCreate($recipe->namespace, $recipe->bootId, $recipe->unit, $recipe->daemonId, $recipe->fingerprint()));
        self::assertNull((new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
        try {
            $this->creator($recipe)->create($recipe);
            self::fail('A fresh controller cannot repeat a consumed create intent.');
        } catch (\RuntimeException) {
            self::assertSame(1, $this->createCount());
        }
        self::assertEquals($this->binding(), $this->creator($recipe)->reconcile($recipe));
        self::assertSame(1, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    public function testControlBindingSurvivesLostExecutionCreateReplyWithoutAuthorizingAnotherCreate(): void
    {
        $control = $this->recipe();
        $execution = $this->recipe(unit: DeploymentUnit::Execution);
        $controlBinding = $this->creator($control)->create($control);
        $failure = new \RuntimeException('Execution create reply lost.');
        try {
            $this->creator($execution, onCreate: static function () use ($failure): string { throw $failure; })->create($execution);
            self::fail('Lost execution reply cannot admit the pair.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        $inventory = new DoctrineDeploymentInventory($this->second);
        self::assertEquals($controlBinding, $inventory->findUnit($control->namespace, $control->bootId, DeploymentUnit::Control));
        self::assertNull($inventory->findUnit($control->namespace, $control->bootId, DeploymentUnit::Execution));
        self::assertFalse($inventory->claimStart($controlBinding), 'The control unit cannot start before both bindings commit.');
        try {
            $this->creator($execution)->create($execution);
            self::fail('A partial pair cannot retry an uncertain execution create.');
        } catch (\RuntimeException) {
            self::assertSame(2, $this->createCount());
        }
        $executionBinding = $this->creator($execution)->reconcile($execution);
        self::assertSame($this->containerId(DeploymentUnit::Execution), $executionBinding->containerId);
        self::assertSame(DeploymentUnit::Execution, $executionBinding->unit);
        self::assertSame(2, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    /** @return iterable<string, array{bool}> */
    public static function uncertainReplies(): iterable
    {
        yield 'exception' => [true];
        yield 'malformed reply' => [false];
    }

    public function testExistingBootRefusesCreateWithoutDockerMutation(): void
    {
        $recipe = $this->recipe();
        $this->reserve($recipe);
        self::assertTrue((new DoctrineDeploymentInventory($this->first))->claimCreate($recipe->namespace, $recipe->bootId, $recipe->unit));
        self::assertTrue((new DoctrineDeploymentInventory($this->first))->register($this->binding()));
        try {
            $this->creator($recipe)->create($recipe);
            self::fail('An already bound boot must never create another container.');
        } catch (\RuntimeException) {
            self::assertSame(0, $this->createCount());
            self::assertSame(0, $this->startCount());
        }
    }

    public function testReconcileRequiresDurableMatchingIntentAndOnlyInspectsNameThenFullId(): void
    {
        $recipe = $this->recipe();
        $inventory = new DoctrineDeploymentInventory($this->first);
        try {
            $this->creator($recipe)->reconcile($recipe);
            self::fail('An unclaimed recipe cannot adopt a container.');
        } catch (\RuntimeException) {
            self::assertCount(0, $this->commands);
        }
        $this->reserve($recipe);
        self::assertTrue($inventory->claimCreate($recipe->namespace, $recipe->bootId, $recipe->unit));
        self::assertEquals($this->binding(), $this->creator($recipe)->reconcile($recipe));
        $inspectCommands = array_filter($this->commands, static fn (array $command): bool => $command[0] === 'container' && $command[1] === 'inspect');
        $targets = array_map(static fn (array $command): string => $command[array_key_last($command)], array_values($inspectCommands));
        self::assertSame([RegisteredDeploymentStart::containerName($recipe->namespace, $recipe->bootId, $recipe->unit), $this->containerId()], $targets);
        self::assertSame(0, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $isolation
     */
    #[DataProvider('mismatchedInspections')]
    public function testRecipeOrIdentityMismatchNeverRegisters(array $state, array $isolation): void
    {
        $recipe = $this->recipe();
        try {
            $this->creator($recipe, state: $state, isolation: $isolation)->create($recipe);
            self::fail('A mismatched actual container must not be admitted.');
        } catch (\RuntimeException) {
            self::assertNull((new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
            self::assertSame(1, $this->createCount());
            self::assertSame(0, $this->startCount());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function mismatchedInspections(): iterable
    {
        yield 'different immutable id' => [['id' => str_repeat('d', 64)], []];
        yield 'wrong name' => [['name' => '/baander.app-other-container'], []];
        yield 'wrong image' => [['image' => 'sha256:' . str_repeat('e', 64)], []];
        yield 'wrong entrypoint' => [['entrypoint' => ['/bin/sh']], []];
        yield 'wrong command' => [['cmd' => ['/app/bin/other.php']], []];
        yield 'wrong network' => [['network' => 'host'], []];
        yield 'unexpected attachment' => [['networks' => ['none' => [], 'baander.app-extra' => []]], []];
        yield 'memory limit' => [['memory' => 1], []];
        yield 'swap limit' => [['memorySwap' => -1], []];
        yield 'CPU limit' => [['nanoCpus' => 1000000000], []];
        yield 'CPU quota' => [['cpuQuota' => 100000], []];
        yield 'CPU weight' => [['cpuShares' => 512], []];
        yield 'CPU affinity' => [['cpuSet' => '1'], []];
        yield 'default out-of-memory score' => [['oomScoreAdj' => 0], []];
        yield 'wrong unit environment' => [['env' => ['BAANDER_WORKER_NAMESPACE=baander.app:create', 'BAANDER_WORKER_BOOT_ID=' . str_repeat('a', 32), 'BAANDER_WORKER_UNIT=execution']], []];
        yield 'PID limit' => [['pidsLimit' => 32], []];
        yield 'already exited' => [['status' => 'exited'], []];
        yield 'duplicate identity environment' => [['env' => ['BAANDER_WORKER_NAMESPACE=baander.app:create', 'BAANDER_WORKER_NAMESPACE=baander.app:create', 'BAANDER_WORKER_BOOT_ID=' . str_repeat('a', 32)]], []];
        yield 'wrong boot label' => [[], ['bootId' => str_repeat('b', 32)]];
        yield 'wrong deployment role' => [[], ['role' => 'child']];
        yield 'mounted socket' => [[], ['mounts' => [['Destination' => '/var/run/docker.sock']]]];
    }

    public function testHardwareExecutionRegistersOnlyWithItsAdmittedDeviceAndGroup(): void
    {
        $profile = new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12, hardware: new HardwareEncoder('vaapi', '/dev/dri/renderD128'));
        $recipe = static fn (DeploymentUnit $unit): DeploymentContainerRecipe => new DeploymentContainerRecipe('baander.app:create', str_repeat('a', 32), 'baander.app-daemon', 'sha256:' . str_repeat('f', 64),
            ['/usr/local/bin/php', '/app/bin/worker.php'], 'none', $unit, 'worker-ipc', '/app', $profile, deviceGroup: 485);
        $execution = $recipe(DeploymentUnit::Execution);
        $inventory = new DoctrineDeploymentInventory($this->first);
        self::assertTrue($inventory->reserveBoot($execution->namespace, $execution->bootId, str_repeat('f', 16), $profile->fingerprint(), $execution->daemonId,
            $recipe(DeploymentUnit::Control)->fingerprint(), $execution->fingerprint()));
        $device = [['PathOnHost' => '/dev/dri/renderD128', 'PathInContainer' => '/dev/dri/renderD128', 'CgroupPermissions' => 'rwm']];
        try {
            (new DockerDeploymentCreate($inventory, $this->executor($execution)))->create($execution);
            self::fail('An execution unit without its hardware encoder device was admitted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('devices, groups or GPU requests', $error->getMessage());
            self::assertNull((new DoctrineDeploymentInventory($this->second))->findUnit($execution->namespace, $execution->bootId, $execution->unit));
        }
        $created = array_values(array_filter($this->commands, static fn (array $command): bool => $command[0] === 'container' && $command[1] === 'create'));
        self::assertCount(1, $created);
        self::assertContains('/dev/dri/renderD128:/dev/dri/renderD128:rwm', $created[0]);
        self::assertSame('485', $created[0][array_search('--group-add', $created[0], true) + 1]);

        $binding = (new DockerDeploymentCreate($inventory, $this->executor($execution, isolation: ['devices' => $device, 'groupAdd' => ['485']])))->reconcile($execution);
        self::assertSame($this->containerId(DeploymentUnit::Execution), $binding->containerId);
        self::assertSame(1, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    public function testAFolderThatLeavesAnInnerFileSystemWritableNeverRegistersForWorkButCanBeRetired(): void
    {
        $recipe = static fn (DeploymentUnit $unit): DeploymentContainerRecipe => new DeploymentContainerRecipe('baander.app:create', str_repeat('a', 32), 'baander.app-daemon', 'sha256:' . str_repeat('f', 64),
            ['/usr/local/bin/php', '/app/bin/worker.php'], 'none', $unit, 'worker-ipc', '/app', new DeploymentProfile(),
            mediaMounts: [['source' => '/tmp', 'target' => '/media/music', 'readOnly' => true, 'role' => 'source']]);
        $control = $recipe(DeploymentUnit::Control);
        $inventory = new DoctrineDeploymentInventory($this->first);
        self::assertTrue($inventory->reserveBoot($control->namespace, $control->bootId, str_repeat('f', 16), str_repeat('d', 16), $control->daemonId, $control->fingerprint(), $recipe(DeploymentUnit::Execution)->fingerprint()));
        $executor = $this->executor($control, isolation: [
            'mounts' => [
                ['Type' => 'bind', 'Source' => '/tmp', 'Destination' => '/media/music', 'Mode' => '', 'RW' => false, 'Propagation' => 'rprivate'],
                ['Type' => 'volume', 'Name' => 'worker-ipc', 'Driver' => 'local', 'Source' => '/var/lib/docker/volumes/worker-ipc/_data', 'Destination' => '/run/baander-worker', 'RW' => true],
            ],
            'mountRequests' => [['Type' => 'bind', 'Source' => '/tmp', 'Target' => '/media/music', 'ReadOnly' => true, 'BindOptions' => ['Propagation' => 'rprivate']]],
        ]);
        foreach (['create', 'reconcile'] as $step) {
            try {
                (new DockerDeploymentCreate($inventory, $executor))->{$step}($control);
                self::fail('Admitted by ' . $step . ' although an inner file system stays writable.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('file systems mounted inside', $error->getMessage());
                self::assertNull((new DoctrineDeploymentInventory($this->second))->findUnit($control->namespace, $control->bootId, $control->unit));
            }
        }
        self::assertTrue((new DoctrineDeploymentRetirement($this->first))->requestRetirement($control->namespace, $control->bootId));
        self::assertEquals($this->binding(), (new DockerDeploymentCreate($inventory, $executor))->reconcile($control, forRetirement: true));
        self::assertSame(1, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    public function testWrongDaemonNeverCreates(): void
    {
        $recipe = $this->recipe();
        try {
            $this->creator($recipe, wrongDaemon: true)->create($recipe);
            self::fail('Daemon mismatch must fail before external mutation.');
        } catch (\RuntimeException) {
            self::assertSame(0, $this->createCount());
            self::assertNull((new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
        }
    }

    public function testReconcileCannotRebindPreviouslyRegisteredContainer(): void
    {
        $recipe = $this->recipe();
        $inventory = new DoctrineDeploymentInventory($this->first);
        $this->reserve($recipe);
        self::assertTrue($inventory->claimCreate($recipe->namespace, $recipe->bootId, $recipe->unit));
        self::assertTrue($inventory->register($this->binding()));
        try {
            $this->creator($recipe, state: ['id' => str_repeat('d', 64)])->reconcile($recipe);
            self::fail('Reconciliation must never overwrite the boot binding.');
        } catch (\RuntimeException) {
            self::assertEquals($this->binding(), (new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
            self::assertSame(0, $this->createCount());
        }
    }

    public function testRegistrationCommitAcknowledgmentLossRecoversWithoutRecreation(): void
    {
        $params = $this->params;
        $params['wrapperClass'] = DockerCreateCommitThenThrowConnection::class;
        $uncertain = RecordedConnection::open($params);
        self::assertInstanceOf(DockerCreateCommitThenThrowConnection::class, $uncertain);
        $this->extras[] = $uncertain;
        $uncertain->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $recipe = $this->recipe();
        $this->reserve($recipe);
        $uncertain->throwOnCommit = 4; // Boot read, binding read, create claim, registration.
        $creator = new DockerDeploymentCreate(new DoctrineDeploymentInventory($uncertain), $this->executor($recipe));
        try {
            $creator->create($recipe);
            self::fail('A lost registration acknowledgment cannot return an admitted binding.');
        } catch (\RuntimeException $caught) {
            self::assertSame('Fixture registration commit acknowledgment lost.', $caught->getMessage());
        }
        self::assertFalse($uncertain->isConnected());
        self::assertEquals($this->binding(), (new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
        self::assertEquals($this->binding(), $this->creator($recipe)->reconcile($recipe));
        self::assertSame(1, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    public function testCommittedRuntimeEnvironmentAllowsReorderedKeysButRejectsChangedValues(): void
    {
        $recipe = $this->recipe(['APP_ENV' => 'prod', 'DATABASE_URL' => 'postgresql://worker:fixture@db.baander.app/worker']);
        $reordered = $this->recipe(['DATABASE_URL' => 'postgresql://worker:fixture@db.baander.app/worker', 'APP_ENV' => 'prod']);
        $changed = $this->recipe(['APP_ENV' => 'prod', 'DATABASE_URL' => 'postgresql://worker:changed@db.baander.app/worker']);
        $inventory = new DoctrineDeploymentInventory($this->first);
        $this->reserve($recipe);
        self::assertTrue($inventory->claimCreate($recipe->namespace, $recipe->bootId, $recipe->unit));
        self::assertTrue((new DoctrineDeploymentInventory($this->second))->matchesCreate($reordered->namespace, $reordered->bootId, $reordered->unit, $reordered->daemonId, $reordered->fingerprint()));
        self::assertFalse((new DoctrineDeploymentInventory($this->second))->matchesCreate($changed->namespace, $changed->bootId, $changed->unit, $changed->daemonId, $changed->fingerprint()));
        try {
            $this->creator($changed)->reconcile($changed);
            self::fail('Changed runtime credentials must not reconcile the committed recipe.');
        } catch (\RuntimeException) {
            self::assertCount(0, $this->commands, 'A changed runtime recipe must be rejected before Docker inspection.');
        }
        self::assertEquals($this->binding(), $this->creator($reordered)->reconcile($reordered));
        self::assertSame(0, $this->createCount());
    }

    #[DataProvider('uncertainReplies')]
    public function testRuntimeSecretsUsePrivateTemporaryFileAndAreRemovedAfterCreate(bool $throw): void
    {
        $secret = 'postgresql://worker:literal-$value=`data`#fixture@db.baander.app/worker';
        $recipe = $this->recipe(['DATABASE_URL' => $secret, 'APP_ENV' => 'prod']);
        $path = null;
        $failure = new \RuntimeException('Fixture runtime create reply lost.');
        $creator = $this->creator($recipe, onCreate: function (array $arguments) use ($recipe, $secret, $throw, $failure, &$path): string {
            $index = array_search('--env-file', $arguments, true);
            self::assertNotFalse($index);
            $path = $arguments[$index + 1];
            self::assertSame("APP_ENV=prod\nDATABASE_URL=" . $secret . "\n", file_get_contents($path));
            self::assertSame(0600, fileperms($path) & 0777);
            self::assertSame(0700, fileperms(dirname($path)) & 0777);
            foreach ($arguments as $argument) {
                self::assertStringNotContainsString($secret, $argument);
            }
            self::assertTrue((new DoctrineDeploymentInventory($this->second))->matchesCreate($recipe->namespace, $recipe->bootId, $recipe->unit, $recipe->daemonId, $recipe->fingerprint()));
            if ($throw) {
                throw $failure;
            }
            return $this->containerId();
        });
        try {
            self::assertEquals($this->binding(), $creator->create($recipe));
            self::assertFalse($throw, 'The failing executor must not return a deployment binding.');
        } catch (\RuntimeException $caught) {
            self::assertTrue($throw);
            self::assertSame($failure, $caught);
            self::assertNull((new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
        }
        self::assertNotNull($path);
        self::assertFileDoesNotExist($path);
        self::assertDirectoryDoesNotExist(dirname($path));
        self::assertSame(1, $this->createCount());
        self::assertSame(0, $this->startCount());
    }

    /** @param list<string> $environment */
    #[DataProvider('mismatchedRuntimeEnvironments')]
    public function testRuntimeEnvironmentMismatchNeverRegisters(array $environment): void
    {
        $recipe = $this->recipe(['APP_ENV' => 'prod', 'DATABASE_URL' => 'postgresql://worker:fixture@db.baander.app/worker']);
        try {
            $this->creator($recipe, state: ['env' => $environment])->create($recipe);
            self::fail('Missing, duplicate or changed runtime configuration must not register a binding.');
        } catch (\RuntimeException) {
            self::assertTrue((new DoctrineDeploymentInventory($this->second))->matchesCreate($recipe->namespace, $recipe->bootId, $recipe->unit, $recipe->daemonId, $recipe->fingerprint()));
            self::assertNull((new DoctrineDeploymentInventory($this->second))->findUnit($recipe->namespace, $recipe->bootId, $recipe->unit));
            self::assertSame(1, $this->createCount());
            self::assertSame(0, $this->startCount());
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function mismatchedRuntimeEnvironments(): iterable
    {
        $identity = ['BAANDER_WORKER_UNIT=control', 'BAANDER_WORKER_NAMESPACE=baander.app:create', 'BAANDER_WORKER_BOOT_ID=' . str_repeat('a', 32)];
        $database = 'DATABASE_URL=postgresql://worker:fixture@db.baander.app/worker';
        yield 'missing credential' => [[...$identity, 'APP_ENV=prod']];
        yield 'duplicate credential' => [[...$identity, 'APP_ENV=prod', $database, $database]];
        yield 'changed credential' => [[...$identity, 'APP_ENV=prod', 'DATABASE_URL=postgresql://worker:changed@db.baander.app/worker']];
        yield 'changed application mode' => [[...$identity, 'APP_ENV=dev', $database]];
        yield 'unexpected worker control' => [[...$identity, 'APP_ENV=prod', $database, 'BAANDER_WORKER_EPOCH=1']];
    }

    /** @param array<string, string> $environment */
    private function recipe(array $environment = [], DeploymentUnit $unit = DeploymentUnit::Control): DeploymentContainerRecipe
    {
        return new DeploymentContainerRecipe('baander.app:create', str_repeat('a', 32), 'baander.app-daemon', 'sha256:' . str_repeat('f', 64), ['/usr/local/bin/php', '/app/bin/worker.php'], 'none', $unit, 'worker-ipc', '/app', new DeploymentProfile(), new DeploymentRuntimeEnvironment($environment));
    }

    private function reserve(DeploymentContainerRecipe $recipe): void
    {
        $inventory = new DoctrineDeploymentInventory($this->first);
        if ($inventory->findBoot($recipe->namespace, $recipe->bootId) === null) {
            self::assertTrue($inventory->reserveBoot($recipe->namespace, $recipe->bootId, str_repeat('f', 16), str_repeat('d', 16), $recipe->daemonId, $this->recipe($recipe->runtimeEnvironment->variables)->fingerprint(), $this->recipe($recipe->runtimeEnvironment->variables, DeploymentUnit::Execution)->fingerprint()));
        }
    }

    private function containerId(DeploymentUnit $unit = DeploymentUnit::Control): string
    {
        return str_repeat($unit === DeploymentUnit::Control ? 'c' : 'd', 64);
    }

    private function binding(): DeploymentContainer
    {
        $recipe = $this->recipe();
        return new DeploymentContainer($recipe->namespace, $recipe->bootId, $recipe->daemonId, $this->containerId(), $recipe->unit);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $isolation
     */
    private function creator(DeploymentContainerRecipe $recipe, ?\Closure $onCreate = null, array $state = [], array $isolation = [], bool $wrongDaemon = false): DockerDeploymentCreate
    {
        $this->reserve($recipe);
        return new DockerDeploymentCreate(new DoctrineDeploymentInventory($this->first), $this->executor($recipe, $onCreate, $state, $isolation, $wrongDaemon));
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $isolation
     * @return \Closure(list<string>): string
     */
    private function executor(DeploymentContainerRecipe $recipe, ?\Closure $onCreate = null, array $state = [], array $isolation = [], bool $wrongDaemon = false): \Closure
    {
        $environmentFile = null;
        return function (array $arguments) use ($recipe, $onCreate, $state, $isolation, $wrongDaemon, &$environmentFile): string {
            $this->commands[] = $arguments;
            if ($arguments[0] === 'info') {
                return $wrongDaemon ? 'baander.app-wrong-daemon' : $recipe->daemonId;
            }
            if ($arguments[1] === 'create') {
                $index = array_search('--env-file', $arguments, true);
                $environmentFile = $index === false ? null : $arguments[$index + 1];
                self::assertSame($recipe->createArguments($environmentFile), $arguments);
                return $onCreate !== null ? $onCreate($arguments) : $this->containerId($recipe->unit);
            }
            if ($arguments[0] === 'volume') {
                return json_encode(['name' => 'worker-ipc', 'driver' => 'local', 'options' => ['device' => 'tmpfs', 'o' => 'size=16m', 'type' => 'tmpfs'], 'scope' => 'local', 'mountpoint' => '/var/lib/docker/volumes/worker-ipc/_data'], JSON_THROW_ON_ERROR);
            }
            self::assertSame('inspect', $arguments[1], 'Creation and reconciliation must never start/remove a container.');
            if ($environmentFile !== null) {
                self::assertFileDoesNotExist($environmentFile, 'Runtime secrets must be removed before container inspection.');
                self::assertDirectoryDoesNotExist(dirname($environmentFile));
            }
            if (str_contains($arguments[3], '"entrypoint"')) {
                return json_encode(array_replace([
                    'id' => $this->containerId($recipe->unit), 'name' => '/' . RegisteredDeploymentStart::containerName($recipe->namespace, $recipe->bootId, $recipe->unit),
                    'image' => $recipe->imageId, 'entrypoint' => [$recipe->command[0]], 'cmd' => array_slice($recipe->command, 1),
                    'env' => ['PATH=/usr/local/bin:/usr/bin', 'BAANDER_WORKER_NAMESPACE=' . $recipe->namespace, 'BAANDER_WORKER_BOOT_ID=' . $recipe->bootId, 'BAANDER_WORKER_UNIT=' . $recipe->unit->value,
                        ...array_map(static fn (string $key, string $value): string => $key . '=' . $value, array_keys($recipe->runtimeEnvironment->variables), array_values($recipe->runtimeEnvironment->variables))],
                    'network' => $recipe->network, 'networks' => [$recipe->network => []],
                    'memory' => 0, 'memorySwap' => 0, 'nanoCpus' => 0, 'cpuQuota' => 0, 'cpuShares' => 0, 'pidsLimit' => null, 'cpuSet' => '', 'oomScoreAdj' => $recipe->oomScoreAdj,
                    'status' => 'created', 'running' => false, 'pid' => 0, 'restarting' => false, 'restart' => 'no', 'retryCount' => 0,
                ], $state), JSON_THROW_ON_ERROR);
            }
            return json_encode(array_replace([
                'id' => $state['id'] ?? $this->containerId($recipe->unit), 'namespace' => $recipe->namespace, 'bootId' => $recipe->bootId, 'role' => $recipe->unit->value,
                'memory' => 0, 'memorySwap' => 0, 'nanoCpus' => 0, 'cpuQuota' => 0, 'cpuShares' => 0, 'pidsLimit' => null, 'cpuSet' => '', 'oomScoreAdj' => $recipe->oomScoreAdj, 'restart' => 'no', 'retryCount' => 0,
                'privileged' => false, 'pidMode' => '', 'cgroupnsMode' => 'private', 'mounts' => [['Type' => 'volume', 'Name' => 'worker-ipc', 'Driver' => 'local', 'Source' => '/var/lib/docker/volumes/worker-ipc/_data', 'Destination' => '/run/baander-worker', 'RW' => true]], 'mountRequests' => null, 'binds' => null, 'tmpfs' => null,
                'devices' => null, 'deviceRequests' => null, 'groupAdd' => null, 'capAdd' => null, 'capDrop' => ['ALL'], 'securityOpt' => ['no-new-privileges:true'],
            ], $isolation), JSON_THROW_ON_ERROR);
        };
    }

    private function createCount(): int
    {
        return count(array_filter($this->commands, static fn (array $command): bool => $command[0] === 'container' && $command[1] === 'create'));
    }

    private function startCount(): int
    {
        return count(array_filter($this->commands, static fn (array $command): bool => $command[0] === 'container' && $command[1] === 'start'));
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->second->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
        }
        foreach ([$this->first ?? null, $this->second ?? null, ...$this->extras] as $connection) {
            $connection?->close();
        }
    }
}

/** Actual registration commit succeeds; only its acknowledgment is lost. */
final class DockerCreateCommitThenThrowConnection extends Connection
{
    public int $throwOnCommit = 0;
    private int $commits = 0;

    public function commit(): void
    {
        parent::commit();
        if (++$this->commits === $this->throwOnCommit) {
            throw new \RuntimeException('Fixture registration commit acknowledgment lost.');
        }
    }
}
