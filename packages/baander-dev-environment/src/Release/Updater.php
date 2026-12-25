<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Release;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Resources\ResourceLedger;
use Baander\DevEnvironment\Configuration\MediaMounts;
use Baander\DevEnvironment\Host\CapturedConnections;
use Baander\DevEnvironment\Host\Gateway;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\Runtime\Database;
use Baander\DevEnvironment\Runtime\InstanceBootstrap;
use Baander\DevEnvironment\Runtime\Libraries;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\State\ReleaseContract;
use Baander\DevEnvironment\State\RetainedState;
use Baander\DevEnvironment\Worker\WorkerDeployment;
use Baander\DevEnvironment\WorkflowError;
use Baander\Images\Build\SourceUnavailable;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessSpec;

class Updater
{
    private const array INTERRUPTED_PHASES = ['database_mutating', 'quiescing', 'checkpointing', 'activating', 'blocked'];
    /** What configuring an instance records before its first release. */
    private const array CONFIGURED_FIELDS = ['id', 'kind', 'hostname', 'project', 'repository', 'worktree', 'version', 'docker', 'tooling', 'media', 'libraries'];
    /** Worker boots that are not retired and active leases; either denies a new boot. */
    private const string WORKER_OWNERSHIP_SQL = "BEGIN READ ONLY; SELECT json_build_object('remaining', "
        . "(SELECT count(*) FROM worker_deployment_boots WHERE retired_at IS NULL) + "
        . "(SELECT count(*) FROM worker_deployment_leases WHERE state='active')); COMMIT;";
    public ?ReleaseBuilder $builder = null;
    public ComposeRuntime $runtime;
    public Gateway $gateway;
    public Database $database;
    public InstanceBootstrap $bootstrap;
    public WorkerDeployment $workers;
    public Libraries $libraries;

    /** @var array<string,string> */
    private readonly array $environment;
    private readonly CapturedConnections $connections;
    private readonly ?float $drainSeconds;

    /** @param array<string,string>|null $environment */
    public function __construct(private readonly InstanceStateStore $store, private readonly CommandExecutor $runner, private readonly ?ToolingConfiguration $configuration = null, ?array $environment = null, ?float $drainSeconds = null)
    {
        $this->environment = $environment ?? getenv();
        $this->drainSeconds = $drainSeconds ?? $configuration?->budgets->seconds('process');
        $connections = $this->connections = new CapturedConnections($runner, ProcessEnvironment::clean($this->environment));
        $this->runtime = new ComposeRuntime($store, $runner, $connections);
        $this->gateway = new Gateway($store, $runner, $connections);
        $this->database = new Database($store, $runner, $connections);
        $this->bootstrap = new InstanceBootstrap($store, $runner, $connections);
        $this->workers = new WorkerDeployment($store, $runner, $connections);
        $this->libraries = new Libraries($runner, $connections);
    }

    /** @param array<string,mixed> $instance
     * @return array<string,mixed>
     */
    private function prepare(array &$instance): array
    {
        if ($this->builder === null) {
            $configuration = $this->configuration;
            if ($configuration === null) {
                if (!isset($instance['tooling'])) {
                    throw new WorkflowError('Capture new preparation settings with up before building a release.');
                }
                $configuration = ToolingConfiguration::fromArray($instance['tooling']);
            }
            $instance['tooling'] = $configuration->toArray();
            $this->builder = new ReleaseBuilder($this->store, $this->runner, $configuration, $this->connections);
        }
        return $this->builder->prepare($instance);
    }

    /** @param array<string,mixed> $instance */
    public function head(array $instance): string
    {
        $result = $this->runner->run(new ProcessSpec(['git', 'ls-remote', '--exit-code', '--', $instance['repository'], 'refs/heads/master'], timeout: 60, processGroup: true));
        $fields = preg_split('/\s+/', trim($result->stdout)) ?: [];
        if (count($fields) !== 2 || $fields[1] !== 'refs/heads/master') {
            throw new WorkflowError('Remote master could not be resolved.');
        }
        return $fields[0];
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $values
     */
    public function save(array &$instance, array $values): void
    {
        $instance = array_replace($instance, $values);
        $this->store->save($instance['id'], $instance);
    }

    /** @param bool $workersRemoved the operator states that the containers of the old worker boot were removed outside Baander */
    public function update(string $identity, bool $automatic = false, bool $retry = false, bool $workersRemoved = false): void
    {
        $observed = $this->store->load($identity);
        if (!empty($observed['media'])) {
            $savedLayout = $observed['release']['layout'] ?? $observed['prepared_release']['layout'] ?? null;
            $layout = $savedLayout === null
                ? ApplicationLayout::load()
                : ApplicationLayout::fromArray($savedLayout);
            new MediaMounts($layout)->preflight(
                $observed['media'],
                $this->store->root,
                $this->runtime->environment($observed),
                array_column(array_diff_key($observed['state_mounts'] ?? [], ['media' => true]), 'target'),
            );
        }
        new RetainedState($this->store, $this->runner, $this->environment, $this->drainSeconds)->convert($identity);
        $lock = $this->store->lock($identity);
        try {
            $instance = $this->store->load($identity);
            if ($instance === null) {
                throw new WorkflowError('Configure this development instance first.');
            }
            if ($instance['kind'] === 'persistent' && !$this->store->enabled($identity)) {
                if ($automatic) {
                    return;
                }
                throw new WorkflowError('The persistent instance is disabled; resume it with make dev-up.');
            }
            if (in_array($instance['phase'] ?? null, self::INTERRUPTED_PHASES, true)) {
                $this->save($instance, [
                    'phase' => 'blocked',
                    'failure' => 'An interrupted activation requires explicit recovery; no release was started.',
                ]);
                throw new WorkflowError($instance['failure']);
            }
            if ($automatic && microtime(true) < ($instance['next_check_at'] ?? 0)) {
                return;
            }
            try {
                $detected = $instance['kind'] === 'persistent' ? $this->head($instance) : null;
            } catch (WorkflowError|CommandFailure $error) {
                $delay = min(300, max(60, ($instance['retry_delay'] ?? 30) * 2));
                $this->save($instance, [
                    'retry_delay' => $delay,
                    'next_check_at' => microtime(true) + $delay,
                    'failure' => 'Remote unavailable; the running release is unchanged.',
                    'failure_stage' => 'fetch',
                ]);
                throw $error;
            }
            $observation = ['detected_revision' => $detected];
            if (($instance['failure_stage'] ?? null) === 'fetch') {
                $observation += ['failure' => null, 'failure_stage' => null];
            }
            foreach ($observation as $key => $value) {
                if (!array_key_exists($key, $instance) || $instance[$key] !== $value) {
                    $this->save($instance, $observation);
                    break;
                }
            }
            if ($detected && !$retry && ($instance['failed_revision'] ?? null) === $detected) {
                return;
            }
            $retainedRelease = null;
            if (($instance['phase'] ?? null) === 'ready' && !empty($instance['running_revision'])) {
                if ($this->runtime->running($instance) && $this->workers->running($instance)) {
                    if ($detected === $instance['running_revision'] && !$retry) {
                        return;
                    }
                } else {
                    $this->save($instance, ['readiness' => null]);
                    // No container holds the images of a stopped instance, so the daemon can have
                    // lost them. Its saved release starts again only while they all still resolve;
                    // otherwise a release is prepared anew, which also replaces a lost data image.
                    if ($detected === $instance['running_revision'] && !$retry && $this->resolves($instance, $instance['release'] ?? null)) {
                        $retainedRelease = $instance['release'];
                    }
                }
            }
            // An attempt killed before it changed anything leaves the receipts of its helpers, and
            // those refuse the same helpers of this one.
            $this->store->recoverReceipts($identity, $this->connections->environment(), self::cleanupBudget($instance), workers: false);
            $previousPhase = $instance['phase'] ?? null;
            $wasReady = $previousPhase === 'ready' && !empty($instance['running_revision']) && !empty($instance['readiness']);
            $this->save($instance, [
                'phase' => 'preparing',
                'target_revision' => $detected,
                'failure' => null,
                'database_mutation_started' => false,
                'database_mutation_confirmed' => false,
            ]);
            try {
                $release = $retainedRelease ?? $this->prepare($instance);
            } catch (SourceUnavailable $error) {
                $instance = $this->required($identity);
                $delay = min(300, max(60, ($instance['retry_delay'] ?? 30) * 2));
                $this->save($instance, [
                    'phase' => $previousPhase,
                    'retry_delay' => $delay,
                    'next_check_at' => microtime(true) + $delay,
                    'failure' => 'Source download unavailable; the previous runtime is unchanged.',
                    'failure_stage' => 'fetch',
                ]);
                throw $error;
            } catch (\Throwable $error) {
                $instance = $this->required($identity);
                $this->save($instance, [
                    'phase' => 'preparation_failed',
                    'failed_revision' => $instance['target_revision'] ?? $detected,
                    'failure' => 'Release preparation failed; the previous runtime is unchanged. Inspect private build logs.',
                ]);
                throw $error;
            }
            $this->save($instance, [
                'target_revision' => $release['revision'],
                'prepared_release' => $release,
                'retry_delay' => 0,
                'next_check_at' => 0,
                'failure_stage' => null,
            ]);
            if ($instance['kind'] === 'persistent' && !$this->store->enabled($identity)) {
                $this->save($instance, ['phase' => $wasReady ? 'ready' : ($previousPhase === 'stopping' ? 'stopping' : 'stopped')]);
                return;
            }
            try {
                $this->activate($instance, $release, $workersRemoved);
            } catch (\Throwable $error) {
                $current = $this->required($identity);
                if (($current['phase'] ?? null) === 'preflight') {
                    $this->save($current, [
                        'phase' => $wasReady ? 'ready' : (in_array($previousPhase, ['stopped', 'stopping'], true) ? $previousPhase : 'preparation_failed'),
                        'failed_revision' => $retainedRelease !== null ? null : $release['revision'],
                        'failure' => 'Release preflight failed; existing data and runtime were not changed.',
                    ]);
                } elseif (($current['phase'] ?? null) === 'checkpointing' && !empty($current['release']) && !$this->resolves($current, $current['release'])) {
                    // A previous release whose images left the daemon cannot be restarted.
                    $this->save($current, [
                        'phase' => 'blocked',
                        'failure' => 'Checkpoint or rehearsal failed before any database change. The previous release was not restarted because its images are no longer in the Docker daemon; recover to activate the prepared release.',
                    ]);
                } elseif (($current['phase'] ?? null) === 'checkpointing' && !empty($current['release'])) {
                    try {
                        $current = array_replace($current, $this->runtime->write($current, $current['release']));
                        $this->startRelease($current, $current['release']);
                        $this->save($current, [
                            'failed_revision' => $release['revision'],
                            'failure' => 'Checkpoint or rehearsal failed; the previous release was restarted without database changes.',
                        ]);
                    } catch (\Throwable) {
                        $this->save($current, [
                            'phase' => 'blocked',
                            'failure' => 'Restoring service before migration was not confirmed; inspect the saved attempt.',
                        ]);
                    }
                } elseif (!in_array($current['phase'] ?? null, ['blocked', 'ready'], true)) {
                    $this->save($current, ['phase' => 'blocked', 'failure' => 'Activation was not confirmed. Inspect the saved attempt before recovery.']);
                }
                throw $error;
            }
            if ($instance['kind'] === 'persistent') {
                $current = $this->required($identity);
                try {
                    $this->save($current, ['detected_revision' => $this->head($instance)]);
                } catch (WorkflowError|CommandFailure $error) {
                    if ($error instanceof CommandFailure && ($error->getCode() === 124 || $error->result?->cancelled || $error->result?->signal !== null)) {
                        throw $error;
                    }
                    $this->save($current, ['failure' => 'Release is ready; checking for a newer master will retry on the next tick.']);
                }
            }
        } finally {
            $lock->release();
        }
    }

    /** Whether the daemon still holds every image of a saved release.
     * @param array<string,mixed> $instance
     * @param array<string,mixed>|null $release
     */
    private function resolves(array $instance, ?array $release): bool
    {
        if ($release === null) {
            return false;
        }
        $docker = $this->connections->client($instance['docker']);
        $imageIds = array_column($release['images'] ?? [], 'resolvedId');
        return array_all(array_unique($imageIds), $docker->holdsImage(...));
    }

    /** @return array<string,mixed> */
    private function required(string $identity): array
    {
        return $this->store->load($identity) ?? throw new WorkflowError('Development instance state disappeared; retain recovery artifacts.');
    }

    /** Saves $phase as the write-ahead record, then stops the writers.
     * @param array<string,mixed> $instance
     * @param (\Closure(array<string,mixed>&): void)|null $retire retires the worker boot; through its operator when null
     */
    public function freeze(array &$instance, bool $route = true, string $phase = 'quiescing', ?\Closure $retire = null): void
    {
        $this->save($instance, [
            'phase' => $phase,
            'writers_stopped' => false,
            'readiness' => null,
            'last_ready_revision' => $instance['running_revision'] ?? $instance['last_ready_revision'] ?? null,
            'running_revision' => null,
        ]);
        if ($route) {
            $this->gateway->route($instance, maintenance: true);
        }
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        $docker->compose($instance['project'], $instance['compose_file'], ['stop', '--timeout', '35', 'app', ...($instance['kind'] === 'preview' ? ['vite'] : [])], timeout: 90);
        ($retire ?? $this->workers->retire(...))($instance);
        $this->save($instance, ['writers_stopped' => true]);
    }

    /** @param array<string,mixed> $instance */
    public function freezeAdoption(array &$instance): void
    {
        $this->save($instance, [
            'phase' => 'quiescing',
            'writers_stopped' => false,
            'readiness' => null,
            'last_ready_revision' => $instance['running_revision'] ?? $instance['last_ready_revision'] ?? null,
            'running_revision' => null,
        ]);
        $docker = $this->connections->client($instance['docker']);
        $docker->validateIdentity();
        foreach (['nginx', 'app'] as $role) {
            if (isset($instance['adoption']['containers'][$role])) {
                $docker->run(['stop', '--time', '35', $instance['adoption']['containers'][$role]], timeout: 90);
            }
        }
        foreach ($instance['adoption']['worker_manifests'] as $record) {
            foreach (['directory', 'operator_image', 'socket', 'network'] as $key) {
                if (!array_key_exists($key, $record)) {
                    throw new WorkflowError('Adoption requires each original worker controller record and its network.');
                }
            }
            $original = array_replace($instance, ['workers' => $record, 'network' => $record['network']]);
            $this->workers->retire($original);
        }
        $observation = $this->database->sql($instance, self::WORKER_OWNERSHIP_SQL);
        if (($observation['remaining'] ?? null) !== 0) {
            throw new WorkflowError('Unaccounted worker ownership prevents adoption; retain the original controller records.');
        }
        $this->save($instance, ['writers_stopped' => true]);
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    public function activate(array &$instance, array $release, bool $workersRemoved = false): void
    {
        $contract = ReleaseContract::fromArray($release);
        $contract->validateInputs($instance);
        $instance['media'] = $release['effective']['media'];
        $instance['libraries'] = $release['effective']['libraries'];
        foreach (['state_mounts', 'volumes', 'postgres_image', 'redis_image'] as $field) {
            $instance[$field] = $release['effective'][$field];
        }
        $previous = $instance['release'] ?? null;
        $adopting = !empty($instance['adoption']) && empty($instance['ownership_transferred']);
        foreach (['postgres_image', 'redis_image'] as $key) {
            if (!empty($instance[$key])) {
                $release['images'][$key]['resolvedId'] = $instance[$key];
                // The previous release only starts the data services for the preflight; they
                // run on the same identity, which differs from its own once that one is gone.
                if ($previous) {
                    $previous['images'][$key]['resolvedId'] = $instance[$key];
                }
            } elseif (!empty($previous['images'][$key]['resolvedId'])) {
                $release['images'][$key]['resolvedId'] = $previous['images'][$key]['resolvedId'];
            }
        }
        $this->save($instance, ['prepared_release' => $release, 'phase' => 'preflight']);
        if ($adopting) {
            $instance = array_replace($instance, $this->bootstrap->initialize($instance, $release));
            $catalog = $this->database->inspect($instance, $release);
            $this->freezeAdoption($instance);
        } elseif ($previous) {
            // Workers that could not be retired later are refused before anything is started.
            $this->assertWorkersRetirable($instance, $workersRemoved);
            // The preflight runs from the previous release so the running service is untouched.
            // A previous release whose images left the daemon cannot run at all, so the
            // prepared release serves the preflight in its place.
            $instance = array_replace($instance, $this->runtime->write($instance, $this->resolves($instance, $previous) ? $previous : $release));
            $this->runtime->dependencies($instance);
            $this->gateway->start($instance);
            $catalog = $this->database->inspect($instance, $release);
            if (!$workersRemoved) {
                $this->assertNoOrphanedWorkerRegistration($instance, $catalog);
            }
            $this->freeze($instance, retire: $this->retirement($release, $workersRemoved));
        } else {
            $instance = array_replace($instance, $this->runtime->write($instance, $release));
            $this->gateway->start($instance);
            $this->gateway->route($instance, maintenance: true);
            $this->runtime->dependencies($instance);
            $this->save($instance, ['writers_stopped' => true]);
            $catalog = $this->database->inspect($instance, $release);
        }
        $checkpoint = null;
        if (!$catalog['fresh'] && ($catalog['pending'] || $adopting)) {
            $this->save($instance, ['phase' => 'checkpointing']);
            $checkpoint = $this->database->checkpoint($instance, $release);
            $this->save($instance, ['checkpoint' => $checkpoint]);
            $checkpoint = $this->database->rehearse($instance, $release, $checkpoint);
            $this->save($instance, ['checkpoint' => $checkpoint]);
        }
        if ($adopting) {
            $this->save($instance, ['phase' => 'quiescing']);
            $instance = array_replace($instance, $this->bootstrap->transfer($instance, $release, $checkpoint));
            foreach (['state_mounts', 'volumes', 'postgres_image', 'redis_image'] as $field) {
                $release['effective'][$field] = $instance[$field] ?? $release['effective'][$field];
            }
            $this->save($instance, ['prepared_release' => $release]);
        }
        $instance = array_replace($instance, $this->runtime->write($instance, $release));
        $this->runtime->dependencies($instance);
        if ($adopting) {
            $this->gateway->start($instance);
            $this->gateway->route($instance, maintenance: true);
        }
        if (!in_array($instance['initialization'] ?? null, ['complete', 'adopted'], true)) {
            $instance = array_replace($instance, $this->bootstrap->initialize($instance, $release));
        } elseif ($catalog['pending']) {
            $this->runtime->prepare($instance, $release);
            $instance = array_replace($instance, $this->database->migrate($instance, $release, $checkpoint));
        }
        $this->startRelease($instance, $release);
    }

    /**
     * How the worker boot retires: through its own operator, or, when its containers were removed
     * outside Baander, through the operator of the given release. What removed the containers can
     * have removed the database that operator writes to, so its services start first.
     *
     * @param array<string,mixed> $release
     * @return (\Closure(array<string,mixed>&): void)|null
     */
    private function retirement(array $release, bool $workersRemoved): ?\Closure
    {
        return $workersRemoved ? function (array &$instance) use ($release): void {
            $operator = $release['images']['operator_image']['resolvedId'];
            if (!$this->connections->client($instance['docker'])->holdsImage($operator)) {
                // Only a stop meets this: it has no other release. The next start's operator retires the registration.
                $this->workers->retire($instance);
                return;
            }
            $this->runtime->dependencies($instance);
            $this->workers->retireRemoved($instance, $operator);
        } : null;
    }

    /** @param array<string,mixed> $instance */
    private function assertWorkersRetirable(array $instance, bool $workersRemoved): void
    {
        $workersRemoved ? $this->workers->assertRemoved($instance) : $this->workers->assertRetirable($instance);
    }

    /**
     * A worker boot whose operator image left the daemon retires without the operator, which
     * leaves its registration in the database as it is. While that stands it denies the next
     * boot, so the activation is refused before the instance is quiesced or its database migrated.
     * The operator of the new release retires it when the caller states that the containers were
     * removed.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $catalog
     */
    private function assertNoOrphanedWorkerRegistration(array $instance, array $catalog): void
    {
        if (!empty($catalog['fresh']) || !$this->workers->operatorLost($instance)) {
            return;
        }
        if (($this->database->sql($instance, self::WORKER_OWNERSHIP_SQL)['remaining'] ?? null) !== 0) {
            throw new WorkflowError(
                'The database still registers worker boot ' . $instance['workers']['boot_id'] . ', which was never retired, and the Docker daemon no longer holds its operator image ('
                . $instance['workers']['operator_image'] . '). No container of the boot exists and the data is unchanged. New workers cannot start while'
                . ' the registration stands. If the containers were removed outside Baander, as docker system prune does, start the instance with'
                . ' --workers-removed: the operator of the new release then retires the registration.',
            );
        }
    }

    /** @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    public function startRelease(array &$instance, array $release): void
    {
        $this->save($instance, ['phase' => 'activating', 'writers_stopped' => false, 'readiness' => null]);
        $this->runtime->dependencies($instance);
        $this->runtime->up($instance, $release);
        $this->workers->prepare($instance, $release);
        $this->workers->start($instance);
        $this->workers->ready($instance);
        $this->gateway->route($instance, maintenance: false);
        $deadline = hrtime(true) + 90_000_000_000;
        while (true) {
            try {
                $readiness = $this->runtime->ready($instance);
                break;
            } catch (WorkflowError|CommandFailure $error) {
                if ($error instanceof CommandFailure && ($error->getCode() === 124 || $error->result?->cancelled || $error->result?->signal !== null)) {
                    throw $error;
                }
                if (hrtime(true) >= $deadline) {
                    $this->gateway->route($instance, maintenance: true);
                    throw $error;
                }
                usleep(2_000_000);
            }
        }
        $this->libraries->ensure($instance);
        $this->save($instance, [
            'phase' => 'ready',
            'release' => $release,
            'running_revision' => $release['revision'],
            'worker_snapshot' => $release['revision'],
            'readiness' => array_replace($readiness, ['workers_ready' => true]),
            'postgres_image' => $release['images']['postgres_image']['resolvedId'],
            'redis_image' => $release['images']['redis_image']['resolvedId'] ?? null,
            'failed_revision' => null,
            'failure' => null,
            'database_mutation_started' => false,
            'database_mutation_confirmed' => false,
        ]);
    }

    /** @param bool $workersRemoved the operator states that the containers of the worker boot were removed outside Baander */
    public function down(string $identity, bool $workersRemoved = false): void
    {
        new RetainedState($this->store, $this->runner, $this->environment, $this->drainSeconds)->convert($identity, activation: false);
        $this->store->setEnabled($identity, false);
        $lock = $this->store->lock($identity);
        try {
            $instance = $this->store->load($identity);
            $this->bringDown($instance, $this->retirement($instance['release'] ?? $instance['prepared_release'] ?? [], $workersRemoved), $workersRemoved);
        } finally {
            $lock->release();
        }
    }

    /**
     * Brings a preview down, deletes its volumes and forgets its saved state. The persistent
     * instance is refused before anything changes: it retains its data for the next start.
     */
    public function remove(string $identity): void
    {
        $this->deleteData($identity, $this->assertRemovable(...), function () use ($identity): void {
            $this->store->remove($identity);
        });
    }

    /**
     * Brings an instance down and deletes its volumes. The state keeps what configuring a new
     * instance records, and the saved environment with its credentials stays, so the next start
     * sets up an empty application at the same address with the same media mounts.
     */
    public function reset(string $identity): void
    {
        $this->deleteData($identity, $this->assertResettable(...), function (array $instance) use ($identity): void {
            $configured = array_intersect_key($instance, array_flip(self::CONFIGURED_FIELDS));
            $this->store->save($identity, [...$configured, 'phase' => 'stopped']);
        });
    }

    /**
     * @param \Closure(string,array<string,mixed>):void $assertAllowed
     * @param \Closure(array<string,mixed>):void $finish
     */
    private function deleteData(string $identity, \Closure $assertAllowed, \Closure $finish): void
    {
        $assertAllowed($identity, $this->store->load($identity) ?? throw new WorkflowError('Configure this development instance first.'));
        new RetainedState($this->store, $this->runner, $this->environment, $this->drainSeconds)->convert($identity, activation: false);
        $this->store->setEnabled($identity, false);
        $lock = $this->store->lock($identity);
        try {
            $instance = $this->store->load($identity) ?? throw new WorkflowError('Development instance state disappeared; retain recovery artifacts.');
            $assertAllowed($identity, $instance);
            $this->bringDown($instance, $this->workers->discard(...));
            $this->store->recoverReceipts($identity, $this->connections->environment(), self::cleanupBudget($instance));
            if (!empty($instance['compose_file'])) {
                $this->runtime->down($instance, volumes: true);
            }
            $this->runtime->removeVolumes($instance);
            $this->runtime->removeNetwork($instance);
            $finish($instance);
        } finally {
            $lock->release();
        }
    }

    /** @param array<string,mixed> $instance */
    private function assertRemovable(string $identity, array $instance): void
    {
        if ($identity === 'persistent' || ($instance['kind'] ?? null) !== 'preview') {
            throw new WorkflowError('Only a preview can be removed with its data; stop the persistent instance with down instead.');
        }
        $this->assertOwnProject($identity, $instance);
    }

    /** @param array<string,mixed> $instance */
    private function assertResettable(string $identity, array $instance): void
    {
        if (!empty($instance['adoption']) || !empty($instance['volumes']) || !empty($instance['state_mounts'])) {
            throw new WorkflowError('This instance was adopted, and its data may lie outside its own volumes; nothing was reset.');
        }
        $this->assertOwnProject($identity, $instance);
    }

    /** @param array<string,mixed> $instance */
    private function assertOwnProject(string $identity, array $instance): void
    {
        if (($instance['project'] ?? null) !== $this->store->project($identity)) {
            throw new WorkflowError('Saved Compose project does not belong to this instance; nothing was removed.');
        }
    }

    /** The cleanup budget of the active release, else of the prepared one.
     * @param array<string,mixed> $instance
     */
    public static function cleanupBudget(array $instance): float
    {
        return $instance['release']['effective']['budgets']['cleanup'] ?? $instance['prepared_release']['effective']['budgets']['cleanup'] ?? 120.0;
    }

    /**
     * Stops the generated runtime and drops its gateway route. The phase saved before the stop
     * is `stopping`, which a repeated down or an update continues from; evidence of an
     * interrupted activation is saved as `blocked` instead and stays so.
     *
     * @param array<string,mixed>|null $instance
     * @param (\Closure(array<string,mixed>&): void)|null $retire
     */
    private function bringDown(?array $instance, ?\Closure $retire = null, bool $workersRemoved = false): void
    {
        if ($instance === null || empty($instance['compose_file'])) {
            return;
        }
        ReleaseContract::validateGeneratedInputs($instance);
        $this->assertWorkersRetirable($instance, $workersRemoved);
        $blocked = in_array($instance['phase'] ?? null, self::INTERRUPTED_PHASES, true);
        $this->freeze($instance, route: is_file($this->store->root . '/gateway/state.json'), phase: $blocked ? 'blocked' : 'stopping', retire: $retire);
        $this->runtime->down($instance);
        $this->gateway->remove($instance);
        $this->save($instance, ['phase' => $blocked ? 'blocked' : 'stopped', 'readiness' => null]);
    }

    /**
     * Refuses while a helper of the interrupted attempt still changes the database. It outlives a
     * launcher that was killed, and removing it would abandon the change that recovery waits for.
     *
     * @param array<string,mixed> $instance
     */
    private function assertDatabaseSettled(array $instance): void
    {
        $docker = $this->connections->client($instance['docker']);
        foreach ([Database::MIGRATION_RECEIPT, InstanceBootstrap::SETUP_RECEIPT] as $name) {
            $receipt = $this->store->directory($instance['id']) . '/' . $name;
            $running = new ResourceLedger($receipt, $docker, $this->connections->environment())->running();
            if ($running !== []) {
                throw new WorkflowError('The interrupted attempt still changes the database in container ' . implode(', ', $running) . '. Recover again when it has ended.');
            }
        }
    }

    /** @param bool $workersRemoved the operator states that the containers of the old worker boot were removed outside Baander */
    public function recover(string $identity, bool $workersRemoved = false): void
    {
        new RetainedState($this->store, $this->runner, $this->environment, $this->drainSeconds)->convert($identity);
        $lock = $this->store->lock($identity);
        $recovering = false;
        try {
            $instance = $this->store->load($identity);
            if ($instance === null || ($instance['phase'] ?? null) !== 'blocked' || empty($instance['prepared_release'])) {
                throw new WorkflowError('Recovery requires a blocked attempt with retained release artifacts.');
            }
            $recovering = true;
            $release = $instance['prepared_release'];
            ReleaseContract::fromArray($release)->validateInputs($instance);
            if ($workersRemoved) {
                $this->workers->assertRemoved($instance);
            }
            $this->assertDatabaseSettled($instance);
            // The worker lifecycle ends its own operators; its IPC receipt names a volume in use.
            $this->store->recoverReceipts($identity, $this->connections->environment(), self::cleanupBudget($instance), workers: false);
            $adopting = !empty($instance['adoption']) && empty($instance['ownership_transferred']);
            if (!$adopting && empty($instance['database_mutation_started']) && !$this->resolves($instance, $release)) {
                // The attempt left the database as it was, so a release prepared anew can replace
                // one whose images left the daemon.
                $release = $this->prepare($instance);
                $this->save($instance, ['target_revision' => $release['revision'], 'prepared_release' => $release]);
                $this->activate($instance, $release, $workersRemoved);
                return;
            }
            $instance['media'] = $release['effective']['media'];
            $instance['libraries'] = $release['effective']['libraries'];
            foreach (['state_mounts', 'volumes', 'postgres_image', 'redis_image'] as $field) {
                $instance[$field] = $release['effective'][$field];
            }
            if ($adopting) {
                $docker = $this->connections->client($instance['docker']);
                $docker->validateIdentity();
                foreach ($instance['adoption_inventory'] as $saved) {
                    $current = json_decode($docker->run(['inspect', $saved['Id']])->stdout, true, flags: JSON_THROW_ON_ERROR)[0];
                    foreach (['Id', 'Image', 'Mounts'] as $key) {
                        if (($current[$key] ?? null) != ($saved[$key] ?? null)) {
                            throw new WorkflowError('Original adoption ownership changed; reconcile it before recovery.');
                        }
                    }
                }
                foreach (['postgres', 'redis'] as $role) {
                    $docker->run(['start', $instance['adoption_inventory'][$role]['Id']]);
                }
                $docker->run([
                    'exec',
                    $instance['adoption_inventory']['postgres']['Id'],
                    '/bin/sh',
                    '-ec',
                    'for n in $(seq 1 60); do pg_isready -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" && exit 0; sleep 1; done; exit 1',
                ], timeout: 70);
            } else {
                $instance = array_replace($instance, $this->runtime->write($instance, $release));
                $this->runtime->dependencies($instance);
                $this->gateway->start($instance);
                $this->gateway->route($instance, maintenance: true);
            }
            $catalog = $this->database->inspect($instance, $release);
            if ($catalog['pending'] && !empty($instance['database_mutation_started'])) {
                throw new WorkflowError('Database reconciliation is still required. Preserve the checkpoint; no migration or reset was attempted.');
            }
            if ($adopting || empty($instance['database_mutation_started'])) {
                $this->activate($instance, $release, $workersRemoved);
                return;
            }
            $this->save($instance, ['migration_hashes' => $catalog['migration_hashes']]);
            $this->freeze($instance, retire: $this->retirement($release, $workersRemoved));
            if (($instance['initialization'] ?? null) === 'initializing') {
                $instance = array_replace($instance, $this->bootstrap->initialize($instance, $release));
            }
            $this->startRelease($instance, $release);
        } catch (\Throwable $error) {
            if ($recovering) {
                try {
                    $current = $this->required($identity);
                    $this->save($current, ['phase' => 'blocked', 'failure' => 'Recovery was not confirmed; retain the saved attempt and checkpoint.']);
                } catch (\Throwable) {
                }
            }
            throw $error;
        } finally {
            $lock->release();
        }
    }
}
