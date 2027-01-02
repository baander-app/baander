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
use Baander\Filesystem\FileLock;
use Baander\Images\Build\SourceUnavailable;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\DeadlineExecutor;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\SignalScope;

class Updater
{
    private const array INTERRUPTED_PHASES = ['database_mutating', 'quiescing', 'checkpointing', 'activating', 'blocked'];
    /**
     * Seconds from a failed automatic recovery to the next one of the same release; after one more
     * than these a person has to look. They last through an hour of load on the host, and a fault
     * of the release itself fails the same way each time.
     */
    private const array RECOVERY_PAUSES = [300, 900, 2700];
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

    /**
     * @param array<string,string>|null $environment
     * @param (\Closure(string): void)|null $notice takes a line about a step that was not asked for, such as an automatic recovery
     */
    public function __construct(
        private readonly InstanceStateStore $store,
        private readonly CommandExecutor $runner,
        private readonly ?ToolingConfiguration $configuration = null,
        ?array $environment = null,
        ?float $drainSeconds = null,
        private readonly ?\Closure $notice = null,
    ) {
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
        $lock = $this->lock($identity);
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
                if ($automatic && $this->recoverAutomatically($instance)) {
                    return;
                }
                $this->save($instance, [
                    'phase' => 'blocked',
                    'failure' => 'An interrupted activation requires explicit recovery with '
                        . ($instance['kind'] === 'persistent' ? 'make dev-recover' : 'php scripts/dev-environment.php recover')
                        . '; no release was started.',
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
            // A revision that failed before is not tried again. The release that served before it has
            // to run in its place, whatever a restart of the host or a killed command left behind.
            $failedBefore = $detected && !$retry && ($instance['failed_revision'] ?? null) === $detected;
            $phase = $instance['phase'] ?? null;
            if ($failedBefore && in_array($phase, ['stopped', 'stopping'], true)) {
                return;
            }
            $retainedRelease = null;
            if ($failedBefore || ($phase === 'ready' && !empty($instance['running_revision']))) {
                // A start that was killed before its readiness was confirmed does not count as running.
                $runs = !empty($instance['running_revision'])
                    && (in_array($phase, ['ready', 'preparation_failed'], true) || !empty($instance['readiness']))
                    && $this->runtime->running($instance) && $this->workers->running($instance);
                if ($runs && $failedBefore) {
                    if (!in_array($phase, ['ready', 'preparation_failed'], true)) {
                        $this->save($instance, ['phase' => 'ready', 'failure' => self::servesInPlace($detected, $instance['running_revision'])]);
                    }
                    return;
                }
                if ($runs && $detected === $instance['running_revision'] && !$retry) {
                    return;
                }
                if (!$runs) {
                    $this->save($instance, ['readiness' => null]);
                    // No container holds the images of a stopped instance, so the daemon can have
                    // lost them. Its saved release starts again only while they all still resolve;
                    // otherwise a release is prepared anew, which also replaces a lost data image.
                    if (($failedBefore || ($detected === $instance['running_revision'] && !$retry)) && $this->resolves($instance, $instance['release'] ?? null)) {
                        $retainedRelease = $instance['release'];
                    } elseif ($failedBefore) {
                        $failure = 'Release ' . $detected . ' failed before, and '
                            . (empty($instance['release']) ? 'no release served before it' : 'the images of the release that served before it are no longer in the Docker daemon')
                            . '. Run make dev-update OPTIONS=--retry.';
                        $this->save($instance, ['phase' => 'preparation_failed', 'failure' => $failure]);
                        $this->notify($failure);
                        return;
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
                'failure_cause' => $retainedRelease === null ? null : ($instance['failure_cause'] ?? null),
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
                $this->save($current, ['failure_cause' => self::cause($error)]);
                if (($current['phase'] ?? null) === 'preflight') {
                    $this->save($current, [
                        'phase' => $wasReady ? 'ready' : (in_array($previousPhase, ['stopped', 'stopping'], true) ? $previousPhase : 'preparation_failed'),
                        'failed_revision' => $retainedRelease !== null ? ($instance['failed_revision'] ?? null) : $release['revision'],
                        'failure' => 'Release preflight failed; existing data and runtime were not changed.',
                    ]);
                } elseif (($retainedRelease !== null || !$this->restartPrevious($current, $release['revision']))
                    && !in_array($current['phase'] ?? null, ['blocked', 'ready'], true)) {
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

    /**
     * Whether the interrupted attempt left the database as it was. An instance without finished
     * setup, or with an adoption under way, never counts.
     *
     * @param array<string,mixed> $instance
     */
    private static function databaseUntouched(array $instance): bool
    {
        return empty($instance['database_mutation_started'])
            && in_array($instance['initialization'] ?? null, ['complete', 'adopted'], true)
            && (empty($instance['adoption']) || !empty($instance['ownership_transferred']));
    }

    /** The first line of an error, as `status` shows it; the journal has all of it. */
    private static function cause(\Throwable $error): string
    {
        $message = trim($error->getMessage());
        $line = explode("\n", $message, 2)[0];

        return $line === '' ? $error::class : mb_strimwidth($line, 0, 300, '…');
    }

    /**
     * Starts the release that served before, after an activation that stopped it and then failed
     * before any migration or setup changed the database. The failed release's workers retire first.
     *
     * A preview has no such release: its web server runs the worktree as it is now, whatever
     * image it starts from.
     *
     * @param array<string,mixed> $instance
     * @return bool false when nothing was tried; otherwise the saved phase is ready or blocked
     */
    private function restartPrevious(array &$instance, string $failedRevision): bool
    {
        $failed = match ($instance['phase'] ?? null) {
            'quiescing' => 'Stopping for release ' . $failedRevision . ' failed',
            'checkpointing' => 'Checkpoint or rehearsal for release ' . $failedRevision . ' failed',
            'activating' => 'Release ' . $failedRevision . ' did not become ready',
            default => null,
        };
        $previous = $instance['release'] ?? null;
        if ($failed === null || $previous === null || $instance['kind'] !== 'persistent' || !self::databaseUntouched($instance)) {
            return false;
        }
        if (!$this->resolves($instance, $previous)) {
            $this->save($instance, [
                'phase' => 'blocked',
                'failure' => $failed . ' before any database change. The previous release was not restarted because its images are no longer in the Docker daemon; recover to activate the prepared release.',
            ]);
            return true;
        }
        $this->notify($failed . ' before any database change; the previous release ' . $previous['revision'] . ' starts again.');
        try {
            // The helpers of the failed attempt; their receipts refuse the same helpers of this start.
            $this->store->recoverReceipts($instance['id'], $this->connections->environment(), self::cleanupBudget($instance), workers: false);
            $this->freeze($instance);
            $instance = array_replace($instance, $this->runtime->write($instance, $previous));
            $this->save($instance, ['failed_revision' => $failedRevision]);
            $this->startRelease($instance, $previous);
            $this->save($instance, ['failure' => $failed . '; the previous release was restarted without database changes.']);
            $this->notify('The previous release ' . $previous['revision'] . ' serves again.');
        } catch (\Throwable $error) {
            $this->notify('The previous release ' . $previous['revision'] . ' did not start: ' . $error->getMessage());
            $this->save($instance, [
                'phase' => 'blocked',
                'failure' => $failed . ' before any database change, and restarting the previous release was not confirmed; inspect the saved attempt.',
            ]);
        }
        return true;
    }

    private static function servesInPlace(string $failed, string $running): string
    {
        return 'Release ' . $failed . ' failed; release ' . $running . ' serves in its place.';
    }

    /**
     * The instance's operation lock. Whoever has to wait for it hears what for: a migration has no
     * time limit, and the wait costs none of the budget that the command's own steps have.
     */
    private function lock(string $identity): FileLock
    {
        $lock = $this->store->tryLock($identity);
        if ($lock !== null) {
            return $lock;
        }
        $this->notify('Waiting for another operation on this instance to end: ' . match ($phase = $this->store->load($identity)['phase'] ?? 'unknown') {
            'preparing' => 'it builds a release.',
            'checkpointing' => 'it copies the database and rehearses the migrations on the copy.',
            'database_mutating' => 'it migrates the database, which must not be interrupted.',
            'preflight', 'quiescing', 'activating' => 'it replaces the running release.',
            default => 'its phase is ' . $phase . '.',
        });
        $wait = function () use ($identity): FileLock {
            $signals = new SignalScope();
            try {
                while (($lock = $this->store->tryLock($identity)) === null) {
                    usleep(200_000);
                    $signals->dispatch();
                    if (($signal = $signals->receivedSignal()) !== null) {
                        throw new CommandFailure('Stopped while waiting for another operation on this instance.', 128 + $signal);
                    }
                }
                return $lock;
            } finally {
                $signals->close();
            }
        };
        return $this->runner instanceof DeadlineExecutor ? $this->runner->outsideDeadline($wait) : $wait();
    }

    private function notify(string $line): void
    {
        if ($this->notice !== null) {
            ($this->notice)($line);
        }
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

    /**
     * Mounts and libraries come from the release. The instance keeps those that the user saved,
     * which a former release may not have yet, for the next release.
     *
     * @param array<string,mixed> $instance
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
        try {
            $readiness = $this->awaitWeb($instance);
            $this->libraries->ensure([...$instance, 'libraries' => $release['effective']['libraries']]);
        } catch (\Throwable $error) {
            // What failed does not serve until somebody stops it, or a later recovery does.
            try {
                $this->gateway->route($instance, maintenance: true);
            } catch (\Throwable) {
                // The error of the start is the one to report.
            }
            throw $error;
        }
        // The release that served before starts again in place of a newer one, which stays known as failed.
        $failed = $instance['failed_revision'] ?? null;
        $failure = $failed !== null && $failed !== $release['revision'] && ($instance['release']['revision'] ?? null) === $release['revision']
            ? ['failure' => self::servesInPlace($failed, $release['revision'])]
            : ['failed_revision' => null, 'failure' => null, 'failure_cause' => null];
        $this->save($instance, [
            'phase' => 'ready',
            'release' => $release,
            'running_revision' => $release['revision'],
            'worker_snapshot' => $release['revision'],
            'readiness' => array_replace($readiness, ['workers_ready' => true]),
            'postgres_image' => $release['images']['postgres_image']['resolvedId'],
            'redis_image' => $release['images']['redis_image']['resolvedId'] ?? null,
            ...$failure,
            'automatic_recovery' => null,
            'database_mutation_started' => false,
            'database_mutation_confirmed' => false,
        ]);
    }

    /**
     * @param array<string,mixed> $instance
     * @return array<string,mixed>
     */
    private function awaitWeb(array $instance): array
    {
        $deadline = hrtime(true) + 90_000_000_000;
        while (true) {
            try {
                return $this->runtime->ready($instance);
            } catch (WorkflowError|CommandFailure $error) {
                if (hrtime(true) >= $deadline
                    || ($error instanceof CommandFailure && ($error->getCode() === 124 || $error->result?->cancelled || $error->result?->signal !== null))) {
                    throw $error;
                }
                usleep(2_000_000);
            }
        }
    }

    /** @param bool $workersRemoved the operator states that the containers of the worker boot were removed outside Baander */
    public function down(string $identity, bool $workersRemoved = false): void
    {
        new RetainedState($this->store, $this->runner, $this->environment, $this->drainSeconds)->convert($identity, activation: false);
        $this->store->setEnabled($identity, false);
        $lock = $this->lock($identity);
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
        $lock = $this->lock($identity);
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
        $lock = $this->lock($identity);
        try {
            $instance = $this->store->load($identity);
            if ($instance === null || ($instance['phase'] ?? null) !== 'blocked' || empty($instance['prepared_release'])) {
                throw new WorkflowError('Recovery requires a blocked attempt with retained release artifacts.');
            }
            $this->reactivate($instance, $workersRemoved);
        } finally {
            $lock->release();
        }
    }

    /**
     * Recovers an attempt that left the database as it was, for an automatic update, which nobody
     * watches. Every try is saved before it starts, so that one that is killed counts as well. The
     * record of a recovery that succeeded stays until the next release starts.
     *
     * @param array<string,mixed> $instance
     * @return bool false when the attempt needs a person
     */
    private function recoverAutomatically(array $instance): bool
    {
        $revision = $instance['prepared_release']['revision'] ?? null;
        if ($revision === null || !self::databaseUntouched($instance)) {
            return false;
        }
        $saved = $instance['automatic_recovery'] ?? null;
        $failed = ($saved['revision'] ?? null) === $revision && !isset($saved['succeeded_at']) ? $saved['attempts'] : 0;
        $limit = count(self::RECOVERY_PAUSES) + 1;
        if ($failed >= $limit) {
            return false;
        }
        if ($failed > 0 && time() < strtotime($saved['next_at'])) {
            return true;
        }
        $attempt = $failed + 1;
        $name = 'Automatic recovery ' . $attempt . ' of ' . $limit . ' for release ' . $revision;
        $record = ['revision' => $revision, 'attempts' => $attempt, 'limit' => $limit];
        $cause = $instance['failure_cause'] ?? 'The activation ended without an error, as when the host shuts down.';
        $this->save($instance, ['phase' => 'blocked', 'failure_cause' => $cause, 'automatic_recovery' => [...$record, 'next_at' => self::nextRecovery($attempt)]]);
        $this->notify($name . ' starts. Its activation failed before any database change: ' . $cause);
        try {
            $started = $this->reactivate($instance);
        } catch (\Throwable $error) {
            $current = $this->required($instance['id']);
            if ($current['phase'] === 'blocked') {
                // The pause counts from the end of the try, which can take longer than the pause.
                $next = self::databaseUntouched($current) ? self::nextRecovery($attempt) : null;
                $failure = $name . ' failed; ' . ($next === null ? 'no other one follows. Run make dev-recover.' : 'the next one follows after ' . $next . '.');
                $this->save($current, ['automatic_recovery' => [...$record, 'next_at' => $next], 'failure' => $failure]);
                $this->notify($failure);
            }
            throw $error;
        }
        if (!$started) {
            $this->notify($name . ' ended without a start: the instance was stopped meanwhile.');
            return true;
        }
        $current = $this->required($instance['id']);
        $this->save($current, ['automatic_recovery' => [...$record, 'succeeded_at' => date(DATE_ATOM), 'cause' => $cause]]);
        $this->notify($name . ' succeeded.');
        return true;
    }

    /** When the try after the given one may start; null after the last. */
    private static function nextRecovery(int $attempt): ?string
    {
        $pause = self::RECOVERY_PAUSES[$attempt - 1] ?? null;
        return $pause === null ? null : date(DATE_ATOM, time() + $pause);
    }

    /**
     * Activates the prepared release of a blocked attempt again, or starts it when the attempt's
     * database change was confirmed. The caller holds the instance's lock.
     *
     * @param array<string,mixed> $instance
     * @return bool false when the instance was disabled while its release was prepared anew
     */
    private function reactivate(array $instance, bool $workersRemoved = false): bool
    {
        $identity = $instance['id'];
        $enabled = $this->store->enabled($identity);
        try {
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
                if ($enabled && !$this->store->enabled($identity)) {
                    return false;
                }
                $this->activateOrRestart($instance, $release, $workersRemoved);
                return true;
            }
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
                $this->activateOrRestart($instance, $release, $workersRemoved);
                return true;
            }
            $this->save($instance, ['migration_hashes' => $catalog['migration_hashes']]);
            $this->freeze($instance, retire: $this->retirement($release, $workersRemoved));
            if (($instance['initialization'] ?? null) === 'initializing') {
                $instance = array_replace($instance, $this->bootstrap->initialize($instance, $release));
            }
            $this->startRelease($instance, $release);
            return true;
        } catch (\Throwable $error) {
            try {
                $current = $this->required($identity);
                if (($current['phase'] ?? null) !== 'ready') {
                    $this->save($current, ['phase' => 'blocked', 'failure_cause' => self::cause($error), 'failure' => 'Recovery was not confirmed; retain the saved attempt and checkpoint.']);
                }
            } catch (\Throwable) {
            }
            throw $error;
        }
    }

    /**
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    private function activateOrRestart(array &$instance, array $release, bool $workersRemoved): void
    {
        try {
            $this->activate($instance, $release, $workersRemoved);
        } catch (\Throwable $error) {
            try {
                $current = $this->required($instance['id']);
                $this->save($current, ['failure_cause' => self::cause($error)]);
                if (($current['release']['revision'] ?? null) !== $release['revision']) {
                    $this->restartPrevious($current, $release['revision']);
                }
            } catch (\Throwable) {
                // The error of the activation is the one to report.
            }
            throw $error;
        }
    }
}
