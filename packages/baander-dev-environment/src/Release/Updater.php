<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Release;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Resources\ResourceLedger;
use Baander\DevEnvironment\Configuration\MediaMounts;
use Baander\DevEnvironment\Controller\ControllerPayload;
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
    /**
     * Seconds from the end of one repair to the next, by how many came shortly before it. They hold
     * while the site is up: a pair that ends again each time must not be started every minute.
     */
    private const array REPAIR_PAUSES = [120, 600, 1800];
    /** A repair that lasted this long is over, and what ends later is the first of its kind again. */
    private const int REPAIR_LASTS = 3600;
    /**
     * Tries at handing a release over whose code ends without accepting it: three by this controller
     * and three by the one before it, which the launcher selects after three faults. The release's
     * own code is at fault then.
     */
    private const int HANDOVER_TRIES = 6;
    /** Seconds from a failed rebuild of the serving release's images to the next, by how many failed; the last one repeats. */
    private const array REBUILD_PAUSES = [300, 900, 2700];
    private const string WORKERS = 'workers';
    /** The image of the running pair's operator, which alone can retire the pair. */
    private const string WORKER_OPERATOR = 'the operator image of the running worker pair';
    private const string WHOLE_RELEASE = 'the whole release';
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
    private ?FileLock $operation = null;

    /**
     * @param array<string,string>|null $environment
     * @param (\Closure(string): void)|null $notice takes a line about a step that was not asked for, such as an automatic recovery
     * @param ReleaseHandover|null $handover has the persistent instance's releases started by the controller code of
     *     their own source; without it this code starts them, as it does for a preview, whose worktree it comes from
     */
    public function __construct(
        private readonly InstanceStateStore $store,
        private readonly CommandExecutor $runner,
        private readonly ?ToolingConfiguration $configuration = null,
        ?array $environment = null,
        ?float $drainSeconds = null,
        private readonly ?\Closure $notice = null,
        private readonly ?ReleaseHandover $handover = null,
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

    /** @param array<string,mixed> $instance */
    private function builder(array &$instance): ReleaseBuilder
    {
        if ($this->builder === null) {
            $configuration = $this->configuration;
            if ($configuration === null) {
                if (!isset($instance['tooling'])) {
                    throw new WorkflowError('Capture new preparation settings with up before building a release.');
                }
                $configuration = ToolingConfiguration::renew($instance['tooling']);
            }
            $instance['tooling'] = $configuration->toArray();
            $this->builder = new ReleaseBuilder($this->store, $this->runner, $configuration, $this->connections);
        }
        return $this->builder;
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
            // A start that was killed before its readiness was confirmed does not count as running.
            $expected = !empty($instance['running_revision'])
                && (in_array($instance['phase'] ?? null, ['ready', 'preparation_failed'], true) || !empty($instance['readiness']));
            $runs = $expected && $this->runtime->running($instance) && $this->workers->running($instance);
            if ($runs) {
                // The release's code finishes a repair whose caller was killed.
                $this->endRepair($instance);
            }
            $restart = false;
            // Before the remote is asked, which can be away for longer than what ended here.
            if ($expected && !$runs && !$retry && $instance['kind'] === 'persistent') {
                $outcome = $this->repair($instance);
                if ($outcome === RepairOutcome::Repaired) {
                    return;
                }
                // A newer release may well be the one that ends the repetition.
                $runs = $outcome === RepairOutcome::Waits;
                $restart = !$runs && $this->resolves($instance, $instance['release'] ?? null);
            }
            $complete = !$runs || $instance['kind'] !== 'persistent' || $this->completeImages($instance, $retry);
            if ($automatic && !$restart && microtime(true) < ($instance['next_check_at'] ?? 0)) {
                return;
            }
            $withoutRemote = false;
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
                if (!$restart || self::stopped($error)) {
                    throw $error;
                }
                // The saved release needs nothing from the remote.
                $detected = $instance['release']['revision'];
                $withoutRemote = true;
            }
            $observation = $withoutRemote ? [] : ['detected_revision' => $detected];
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
            // A readiness that is still recorded says that the saved release was not tried since it ended.
            if ($failedBefore || $withoutRemote || ($restart && !empty($instance['readiness'])) || ($phase === 'ready' && !empty($instance['running_revision']))) {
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
                    // A newer revision waits for the next check: its build would take the site's time.
                    if ($restart || (!$retry && $this->resolves($instance, $instance['release'] ?? null))) {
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
            if ($runs && !$complete && !$retry) {
                $failure = 'Release ' . $detected . ' waits, because the Docker daemon lost ' . implode(', ', array_keys($instance['missing_images']['images']))
                    . ' of release ' . $instance['running_revision'] . ', which serves and could not start again in its place.'
                    . (isset($instance['missing_images']['images'][self::WORKER_OPERATOR]) ? '' : ' make dev-update OPTIONS=--retry starts it all the same.');
                if (!$automatic || ($instance['failure'] ?? null) !== $failure) {
                    $this->save($instance, ['failure' => $failure]);
                    $this->notify($failure);
                }
                return;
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
                if (!$this->deliver($instance, $retainedRelease, $workersRemoved, whileEnabled: $instance['kind'] === 'persistent', withoutFallback: $retry)) {
                    $this->save($instance, ['phase' => $wasReady ? 'ready' : ($previousPhase === 'stopping' ? 'stopping' : 'stopped')]);
                    return;
                }
            } catch (\Throwable $error) {
                $this->settle($this->required($identity), $error, $previousPhase, $wasReady, $retainedRelease !== null);
                $current = $this->required($identity);
                $this->endRepair($current, self::cause($error));
                throw $error;
            }
            if ($instance['kind'] === 'persistent') {
                $current = $this->required($identity);
                $this->endRepair($current);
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

    /**
     * Prepares a release, or takes a saved one, and activates it: with the controller code in the
     * release's own source where a handover is possible, otherwise with this code.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed>|null $retained a saved release to start again
     * @param bool $whileEnabled whether a stop during the preparation keeps the release from starting
     * @param bool $withoutFallback whether the release that serves may be stopped although it could not start again
     * @return bool false when such a stop did
     */
    private function deliver(array &$instance, ?array $retained, bool $workersRemoved, bool $whileEnabled, bool $withoutFallback = false): bool
    {
        if (!$this->bringsController($instance, $retained)) {
            return $this->start($instance, $retained, $workersRemoved, $whileEnabled, withoutFallback: $withoutFallback);
        }
        $release = $retained ?? $this->checkout($instance);
        $instance['target_revision'] = $release['revision'];
        try {
            return $this->handOver($instance, ReleaseHandover::START, $release, [
                'retained' => $retained !== null, 'workers_removed' => $workersRemoved, 'while_enabled' => $whileEnabled, 'without_fallback' => $withoutFallback,
            ]);
        } catch (\Throwable $error) {
            if ($retained === null && self::faulty($error)) {
                // Nothing was built from it, and the next check writes another one.
                $this->store->removeBuild($instance['id'], basename($release['source']));
            }
            throw $error;
        }
    }

    /**
     * Whether the controller code in a release's source does its steps. A preview's release has the
     * code of its worktree, which this is, and a saved release can be older than the handover.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed>|null $retained
     */
    private function bringsController(array $instance, ?array $retained): bool
    {
        return $this->handover !== null && $instance['kind'] === 'persistent' && ($retained === null || ReleaseHandover::shares($retained['source']));
    }

    /**
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @param array<string,mixed> $details
     */
    private function handOver(array &$instance, string $step, array $release, array $details): bool
    {
        if ($this->handover === null || $this->operation === null) {
            throw new \LogicException('A release is handed over under the operation lock.');
        }
        return $this->handover->run($instance, $this->operation, $step, $release, $details);
    }

    /**
     * @param array<string,mixed> $instance
     * @return array{revision:string,source:string}
     */
    private function checkout(array &$instance): array
    {
        try {
            return $this->builder($instance)->checkout($instance);
        } catch (\Throwable $error) {
            throw $error instanceof SourceUnavailable || self::stopped($error)
                ? $error
                : new HandoverFailed('The source of the next release could not be written: ' . $error->getMessage(), previous: $error);
        }
    }

    /**
     * @param array<string,mixed> $instance
     * @param array<string,mixed>|null $retained
     * @param array{revision:string,source:string}|null $checkout
     */
    private function start(array &$instance, ?array $retained, bool $workersRemoved, bool $whileEnabled, ?array $checkout = null, bool $withoutFallback = false): bool
    {
        $release = $retained ?? $this->builder($instance)->prepare($instance, $checkout);
        $this->save($instance, [
            'target_revision' => $release['revision'],
            'prepared_release' => $release,
            'retry_delay' => 0,
            'next_check_at' => 0,
            'failure_stage' => null,
        ]);
        if ($whileEnabled && !$this->store->enabled($instance['id'])) {
            return false;
        }
        $this->activate($instance, $release, $workersRemoved, $withoutFallback);
        return true;
    }

    /** Whether a signal ended the step, as when a person or a host that shuts down stops the controller. */
    private static function stopped(\Throwable $error): bool
    {
        return $error instanceof CommandFailure && in_array($error->getCode(), [130, 143], true);
    }

    /**
     * Records how a start failed, and puts the former release back where the failed one stopped it
     * and left the database alone.
     *
     * @param array<string,mixed> $current the record as the start left it
     * @param string|null $previousPhase the phase before the start
     */
    private function settle(array $current, \Throwable $error, ?string $previousPhase, bool $wasReady, bool $retained): void
    {
        $revision = $current['target_revision'] ?? null;
        if ($error instanceof SourceUnavailable) {
            $delay = min(300, max(60, ($current['retry_delay'] ?? 30) * 2));
            $this->save($current, [
                'phase' => $previousPhase,
                'retry_delay' => $delay,
                'next_check_at' => microtime(true) + $delay,
                'failure' => 'Source download unavailable; the previous runtime is unchanged.',
                'failure_stage' => 'fetch',
            ]);
            return;
        }
        $this->save($current, ['failure_cause' => self::cause($error)]);
        $phase = $current['phase'] ?? null;
        if ($phase === 'preparing' && $error instanceof HandoverFailed && $error->started && !$retained) {
            $tries = ($current['handover_tries']['revision'] ?? null) === $revision ? $current['handover_tries']['count'] + 1 : 1;
            $this->save($current, ['handover_tries' => ['revision' => $revision, 'count' => $tries]]);
            if ($tries >= self::HANDOVER_TRIES) {
                $this->save($current, [
                    'phase' => 'preparation_failed',
                    'failed_revision' => $revision,
                    'failure' => 'The controller code of release ' . $revision . ' accepted no handover in ' . $tries . ' tries; the previous runtime is unchanged. The journal has its output.',
                ]);
                return;
            }
        }
        if (($phase === 'preparing' && (self::stopped($error) || self::faulty($error))) || (in_array($phase, ['preparing', 'preflight'], true) && $error instanceof ReleaseNotTried)) {
            $this->save($current, [
                'phase' => $previousPhase,
                'failure' => match (true) {
                    self::faulty($error) => 'The controller could not start the next release',
                    $error instanceof ReleaseNotTried => 'The next release was not tried, and the next check takes it again',
                    default => 'The preparation of the next release was stopped',
                } . '; the previous runtime is unchanged.',
            ]);
        } elseif ($phase === 'preparing') {
            $this->save($current, [
                'phase' => 'preparation_failed',
                'failed_revision' => $retained ? ($current['failed_revision'] ?? null) : $revision,
                'failure' => 'Release preparation failed; the previous runtime is unchanged. Inspect private build logs.',
            ]);
        } elseif ($phase === 'preflight') {
            $this->save($current, [
                'phase' => $wasReady ? 'ready' : (in_array($previousPhase, ['stopped', 'stopping'], true) ? $previousPhase : 'preparation_failed'),
                'failed_revision' => $retained ? ($current['failed_revision'] ?? null) : $revision,
                'failure' => 'Release preflight failed; existing data and runtime were not changed.',
            ]);
        } elseif (($retained || !$this->restore($current, $revision)) && !in_array($current['phase'] ?? null, ['blocked', 'ready'], true)) {
            $this->save($current, ['phase' => 'blocked', 'failure' => 'Activation was not confirmed. Inspect the saved attempt before recovery.']);
        }
    }

    /**
     * Whether an error is this controller's own: it could not hand a release over, or no step foresaw
     * the error. A refusal and the failure of a command are results.
     */
    public static function faulty(\Throwable $error): bool
    {
        return $error instanceof HandoverFailed
            || !($error instanceof WorkflowError || $error instanceof CommandFailure || $error instanceof SourceUnavailable);
    }

    /** Whether the daemon still holds every image that a saved release starts from.
     * @param array<string,mixed> $instance
     * @param array<string,mixed>|null $release
     */
    private function resolves(array $instance, ?array $release): bool
    {
        return $release !== null && $this->lostImages($instance, $release) === [];
    }

    /**
     * The images that the daemon no longer holds, of those that a release starts from and of some
     * others.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @param array<string,string> $others
     * @return array<string,string> their identifiers, by their keys
     */
    private function lostImages(array $instance, array $release, array $others = []): array
    {
        $images = [...ReleaseContract::startedImages($release, $instance['kind']), ...$others];
        $lost = $this->connections->client($instance['docker'])->missingImages(array_unique($images) |> array_values(...));
        return array_intersect($images, $lost);
    }

    /**
     * Looks whether the daemon still holds the images of the release that serves, and of its worker
     * pair's operator. `docker system prune` takes each one that no container runs from, and the
     * release then serves but could not start again. It has the release's own code build them from the
     * saved source meanwhile. What is missing goes to the journal and to `missing_images`.
     *
     * @param array<string,mixed> $instance
     * @param bool $now whether a person asks, for whom no pause counts
     * @return bool whether all of them are there
     */
    private function completeImages(array &$instance, bool $now): bool
    {
        $release = $instance['release'] ?? null;
        if ($release === null || $release['revision'] !== $instance['running_revision']) {
            return true;
        }
        $workers = $instance['workers'] ?? [];
        $operator = empty($workers['operator_image']) || !empty($workers['operator_lost']) || ($workers['phase'] ?? null) === 'retired'
            ? [] : [self::WORKER_OPERATOR => $workers['operator_image']];
        $lost = $this->lostImages($instance, $release, $operator);
        $last = $instance['missing_images'] ?? null;
        if ($lost === []) {
            if ($last !== null) {
                $this->save($instance, ['missing_images' => null]);
                $this->notify('The Docker daemon holds every image of release ' . $release['revision'] . ' again.');
            }
            return true;
        }
        $missing = array_diff_key($lost, [self::WORKER_OPERATOR => true]) |> array_keys(...);
        $rebuilds = $missing !== [] && $this->bringsController($instance, $release) && ReleaseHandover::offers($release['source'], ReleaseHandover::REBUILD);
        if ($last === null || $last['images'] !== $lost) {
            $last = ['found_at' => date(DATE_ATOM), 'images' => $lost, 'failures' => 0, 'next_at' => null, 'failure' => null];
            $this->save($instance, ['missing_images' => $last]);
            $this->notify('The Docker daemon no longer holds ' . self::listed($lost) . ' of release ' . $release['revision'] . ', which serves.'
                . ($rebuilds ? ' It builds ' . implode(', ', $missing) . ' again from its saved source; the site stays up.' : '')
                . (isset($lost[self::WORKER_OPERATOR]) ? ' Only that operator can retire the pair, so the pair stays and newer releases wait. Remove its two containers with docker rm --force and run make dev-up OPTIONS=--workers-removed.' : ''));
        }
        if (!$rebuilds || (!$now && $last['next_at'] !== null && time() < strtotime($last['next_at']))) {
            return false;
        }
        $began = time();
        try {
            $this->store->recoverReceipts($instance['id'], $this->connections->environment(), self::cleanupBudget($instance), workers: false);
            $this->handOver($instance, ReleaseHandover::REBUILD, $release, ['missing' => $missing]);
        } catch (\Throwable $error) {
            $instance = $this->required($instance['id']);
            if (self::stopped($error)) {
                throw $error;
            }
            $next = date(DATE_ATOM, time() + (self::REBUILD_PAUSES[$last['failures']] ?? self::REBUILD_PAUSES[array_key_last(self::REBUILD_PAUSES)]));
            $this->save($instance, ['missing_images' => [...$last, 'failures' => $last['failures'] + 1, 'next_at' => $next, 'failure' => self::cause($error)]]);
            $this->notify('They were not built again: ' . self::cause($error) . ' The next try follows after ' . $next . '.');
            if (self::faulty($error)) {
                throw $error;
            }
            return false;
        }
        $lost = array_intersect_key($lost, [self::WORKER_OPERATOR => true]);
        $this->save($instance, ['missing_images' => $lost === [] ? null : [...$last, 'images' => $lost]]);
        $this->notify('Built again after ' . (time() - $began) . ' s: ' . implode(', ', $missing) . '.');
        return $lost === [];
    }

    /**
     * The step `rebuild` of a handover. The generated files name the images, so they are written
     * again; the running containers stay on theirs.
     *
     * @param array<string,mixed> $instance
     * @param list<string> $missing
     */
    private function rebuild(array &$instance, array $missing): bool
    {
        ReleaseContract::fromArray($instance['release'])->validateInputs($instance);
        $release = $this->builder($instance)->rebuild($instance, $instance['release'], $missing);
        $instance = array_replace($instance, $this->runtime->write($instance, $release));
        $this->save($instance, ['release' => $release, ...array_intersect_key($release['effective'], ['postgres_image' => true, 'redis_image' => true])]);
        return true;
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
        $failed = self::failedStep($instance, $failedRevision);
        $previous = $instance['release'] ?? null;
        if ($failed === null || $previous === null) {
            return false;
        }
        $this->notify($failed . ' before any database change; the previous release ' . $previous['revision'] . ' starts again.');
        try {
            // The helpers of the failed attempt; their receipts refuse the same helpers of this start.
            $this->store->recoverReceipts($instance['id'], $this->connections->environment(), self::cleanupBudget($instance), workers: false);
            $missing = $this->lostImages($instance, $previous) |> array_keys(...);
            if ($missing !== []) {
                $this->notify('The Docker daemon no longer holds its ' . implode(', ', $missing) . '; the saved source builds them again first.');
                $previous = $this->builder($instance)->rebuild($instance, $previous, $missing);
                $this->save($instance, ['release' => $previous]);
            }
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

    /**
     * The step that stopped the former release and failed, where that release can start again.
     *
     * @param array<string,mixed> $instance
     */
    private static function failedStep(array $instance, string $failedRevision): ?string
    {
        if (empty($instance['release']) || $instance['kind'] !== 'persistent' || !self::databaseUntouched($instance)) {
            return null;
        }
        return match ($instance['phase'] ?? null) {
            'quiescing' => 'Stopping for release ' . $failedRevision . ' failed',
            'checkpointing' => 'Checkpoint or rehearsal for release ' . $failedRevision . ' failed',
            'activating' => 'Release ' . $failedRevision . ' did not become ready',
            default => null,
        };
    }

    /**
     * Has the former release started again, by the controller code in its own source where that
     * code can take it.
     *
     * @param array<string,mixed> $instance
     * @return bool false when nothing was tried; otherwise the saved phase is ready or blocked
     */
    private function restore(array &$instance, string $failedRevision): bool
    {
        $previous = $instance['release'] ?? null;
        $failed = self::failedStep($instance, $failedRevision);
        if ($failed === null || $previous === null) {
            return false;
        }
        if (!$this->bringsController($instance, $previous)) {
            return $this->restartPrevious($instance, $failedRevision);
        }
        try {
            $this->handOver($instance, ReleaseHandover::RESTORE, $previous, ['failed_revision' => $failedRevision])
                || throw new WorkflowError('Its controller code found nothing to restore.');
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
        $this->operation = $this->store->tryLock($identity);
        if ($this->operation !== null) {
            return $this->operation;
        }
        // From before the notice on, which a person can answer with Ctrl-C at once.
        $signals = new SignalScope();
        $wait = function () use ($identity, $signals): FileLock {
            while (($lock = $this->store->tryLock($identity)) === null) {
                usleep(200_000);
                $signals->dispatch();
                if (($signal = $signals->receivedSignal()) !== null) {
                    throw new CommandFailure('Stopped while waiting for another operation on this instance.', 128 + $signal);
                }
            }
            return $lock;
        };
        try {
            $this->notify('Waiting for another operation on this instance to end: ' . match ($phase = $this->store->load($identity)['phase'] ?? 'unknown') {
                'preparing' => 'it builds a release.',
                'checkpointing' => 'it copies the database and rehearses the migrations on the copy.',
                'database_mutating' => 'it migrates the database, which must not be interrupted.',
                'preflight', 'quiescing', 'activating' => 'it replaces the running release.',
                default => 'its phase is ' . $phase . '.',
            } . (($process = $this->store->operation($identity)['process'] ?? null) === null ? '' : ' Process ' . $process . ' does it.'));
            return $this->operation = $this->runner instanceof DeadlineExecutor ? $this->runner->outsideDeadline($wait) : $wait();
        } finally {
            $signals->close();
        }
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
    public function activate(array &$instance, array $release, bool $workersRemoved = false, bool $withoutFallback = false): void
    {
        $contract = ReleaseContract::fromArray($release);
        $contract->validateInputs($instance);
        foreach (['state_mounts', 'volumes', 'postgres_image', 'redis_image'] as $field) {
            $instance[$field] = $release['effective'][$field];
        }
        $previous = $instance['release'] ?? null;
        $adopting = self::adopting($instance);
        foreach (['postgres_image', 'redis_image'] as $key) {
            if (!empty($instance[$key])) {
                $release['images'][$key]['resolvedId'] = $instance[$key];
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
            // While the previous release serves, the preflight runs on the files that its own code
            // wrote: what this code renders could replace its data services under it. Of a release
            // that does not serve nothing can be disturbed, and only the prepared one is sure to start.
            if (!$this->serves($instance, $previous)) {
                $instance = array_replace($instance, $this->runtime->write($instance, $release));
            }
            $this->runtime->dependencies($instance);
            $this->gateway->start($instance);
            $catalog = $this->database->inspect($instance, $release);
            if (!$workersRemoved) {
                $this->assertNoOrphanedWorkerRegistration($instance, $catalog);
            }
            $this->assertImages($instance, $release, $withoutFallback);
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
     * The last look before the release that serves is stopped. A build takes long enough for the
     * daemon to lose images of either release meanwhile.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    private function assertImages(array $instance, array $release, bool $withoutFallback): void
    {
        $fallback = !$withoutFallback && !empty($instance['readiness']) ? $instance['release'] : null;
        foreach (array_filter([$release, $fallback]) as $needed) {
            $lost = $this->lostImages($instance, $needed);
            if ($lost !== []) {
                throw new ReleaseNotTried('The Docker daemon no longer holds ' . self::listed($lost) . ' of release ' . $needed['revision'] . '. Release ' . $release['revision'] . ' was not started, and nothing was stopped.');
            }
        }
    }

    /**
     * Whether a release runs on the generated files as its own code left them.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    private function serves(array $instance, array $release): bool
    {
        if (empty($instance['readiness']) || ($instance['running_revision'] ?? null) !== $release['revision']
            || ($instance['generated_inputs']['release'] ?? null) !== $release['sourceDigest'] || !$this->resolves($instance, $release)) {
            return false;
        }
        try {
            ReleaseContract::validateGeneratedInputs($instance);
            return true;
        } catch (WorkflowError) {
            return false;
        }
    }

    /**
     * Starts again what ended of a release that served, by the controller code in its own source,
     * and leaves the rest running. What was found missing goes to the journal and to `last_repair`.
     *
     * @param array<string,mixed> $instance
     */
    private function repair(array &$instance): RepairOutcome
    {
        $release = $instance['release'] ?? null;
        if ($release === null || $release['revision'] !== $instance['running_revision']) {
            return RepairOutcome::NeedsWholeRelease;
        }
        $services = $this->runtime->missing($instance);
        $missing = [
            ...($services ?? ['services' => 'the Compose file is older than the services of today']),
            ...($this->workers->running($instance) ? [] : [self::WORKERS => $this->workerEndings($instance)]),
        ];
        if ($missing === []) {
            return RepairOutcome::Repaired;
        }
        $serves = $services !== null && array_intersect(array_keys($missing), ComposeRuntime::SITE_SERVICES) === [];
        $last = $instance['last_repair'] ?? null;
        $lastEnded = $last === null ? 0 : strtotime($last['ended_at'] ?? $last['found_at']);
        $repeated = $last !== null && time() - $lastEnded < self::REPAIR_LASTS ? $last['repeated'] + 1 : 0;
        if ($serves && $repeated > 0) {
            $next = $lastEnded + (self::REPAIR_PAUSES[$repeated - 1] ?? self::REPAIR_PAUSES[array_key_last(self::REPAIR_PAUSES)]);
            if (time() < $next) {
                if (!isset($last['next_at'])) {
                    $this->save($instance, ['last_repair' => [...$last, 'missing_again' => $missing, 'next_at' => date(DATE_ATOM, $next)]]);
                    $this->notify('Missing again: ' . self::listed($missing) . '. The site is up, and the next start follows after ' . date(DATE_ATOM, $next) . '.');
                }
                return RepairOutcome::Waits;
            }
        }
        $inPlace = $services !== null && $this->serves($instance, $release) && $this->bringsController($instance, $release)
            && ReleaseHandover::offers($release['source'], ReleaseHandover::REPAIR);
        // The whole release can need more than one check, as when the daemon lost its images. It is one case until then.
        if (!$inPlace && $last !== null && $last['ended_at'] === null && $last['scope'] === self::WHOLE_RELEASE) {
            return RepairOutcome::NeedsWholeRelease;
        }
        $this->save($instance, ['last_repair' => ['found_at' => date(DATE_ATOM), 'missing' => $missing,
            'scope' => $inPlace ? 'only what was missing' : self::WHOLE_RELEASE, 'repeated' => $repeated, 'ended_at' => null, 'result' => null]]);
        $this->notify('Release ' . $release['revision'] . ' runs without ' . self::listed($missing) . ($inPlace ? '. Only this starts again' . ($serves ? '; the site stays up.' : '.') : '. It has to start as a whole.'));
        if (!$inPlace) {
            return RepairOutcome::NeedsWholeRelease;
        }
        try {
            $this->store->recoverReceipts($instance['id'], $this->connections->environment(), self::cleanupBudget($instance), workers: false);
            $this->handOver($instance, ReleaseHandover::REPAIR, $release, ['missing' => array_keys($missing)]);
        } catch (\Throwable $error) {
            $instance = $this->required($instance['id']);
            $this->notify('What was missing did not start: ' . self::cause($error) . ($serves ? ' The site stays up.' : ' The release has to start as a whole.'));
            if (!$serves && !self::stopped($error)) {
                $this->save($instance, ['last_repair' => [...$instance['last_repair'], 'scope' => self::WHOLE_RELEASE, 'failure' => self::cause($error)]]);
                return RepairOutcome::NeedsWholeRelease;
            }
            $this->endRepair($instance, self::cause($error));
            throw $error;
        }
        $this->endRepair($instance);
        return RepairOutcome::Repaired;
    }

    /**
     * Completes the record of a repair that is under way, if there is one.
     *
     * @param array<string,mixed> $instance
     */
    private function endRepair(array &$instance, ?string $failure = null): void
    {
        $repair = $instance['last_repair'] ?? null;
        if ($repair === null || $repair['ended_at'] !== null) {
            return;
        }
        $seconds = time() - strtotime($repair['found_at']);
        $this->save($instance, ['last_repair' => [...$repair, 'ended_at' => date(DATE_ATOM), 'result' => $failure === null ? 'started' : 'failed', ...($failure === null ? [] : ['failure' => $failure])]]);
        if ($failure === null) {
            $this->notify('Started again after ' . $seconds . ' s: ' . implode(', ', array_keys($repair['missing'])) . ' (' . $repair['scope'] . ').');
        }
    }

    /** @param array<string,mixed> $instance */
    private function workerEndings(array $instance): string
    {
        try {
            $endings = $this->workers->endings($instance);
        } catch (WorkflowError|CommandFailure $error) {
            return 'why is unknown: ' . self::cause($error);
        }
        $units = array_map(static fn(string $unit, string $ending): string => $unit . ': ' . $ending, array_keys($endings), $endings);
        return implode('; ', $units);
    }

    /** @param array<string,string> $missing */
    private static function listed(array $missing): string
    {
        $parts = array_map(static fn(string $part, string $ending): string => $part . ' (' . $ending . ')', array_keys($missing), $missing);
        return implode(', ', $parts);
    }

    /**
     * The step `repair` of a handover. The pair needs the database and Redis, so it comes last; the
     * old boot retires first, because two of them cannot hold the lease. Until the new one is ready
     * the web server queues what it would do.
     *
     * @param array<string,mixed> $instance
     * @param list<string> $missing
     */
    private function startMissing(array &$instance, array $missing): bool
    {
        $release = $instance['release'];
        ReleaseContract::fromArray($release)->validateInputs($instance);
        if (in_array(self::WORKERS, $missing, true)) {
            $this->workers->assertRetirable($instance);
        }
        $services = array_diff($missing, [self::WORKERS]) |> array_values(...);
        $site = array_intersect($missing, ComposeRuntime::SITE_SERVICES) !== [];
        if ($site) {
            // What ended the site, such as a restart of the host, can have ended the shared gateway as well.
            $this->gateway->start($instance);
        }
        $this->runtime->startMissing($instance, $services);
        $readiness = $site ? $this->awaitWeb($instance) : $instance['readiness'];
        if (in_array(self::WORKERS, $missing, true)) {
            $this->workers->retire($instance);
            $this->workers->prepare($instance, $release);
            $this->workers->start($instance);
            $this->workers->ready($instance);
        }
        $this->save($instance, ['readiness' => array_replace($readiness, ['workers_ready' => true])]);
        return true;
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
        $this->assertDatabaseSettled($instance);
        ReleaseContract::validateGeneratedInputs($instance);
        $this->assertWorkersRetirable($instance, $workersRemoved);
        $blocked = in_array($instance['phase'] ?? null, self::INTERRUPTED_PHASES, true);
        $this->freeze($instance, route: is_file($this->store->root . '/gateway/state.json'), phase: $blocked ? 'blocked' : 'stopping', retire: $retire);
        $this->runtime->down($instance);
        $this->gateway->remove($instance);
        $this->save($instance, ['phase' => $blocked ? 'blocked' : 'stopped', 'readiness' => null]);
    }

    /**
     * Refuses while a helper of an interrupted attempt still changes the database. It outlives a
     * launcher that was killed, and nobody holds the operation lock for it then. Removing it, or
     * stopping its database, would abandon the change half done.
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
                throw new WorkflowError('An interrupted attempt still changes the database in container ' . implode(', ', $running) . '. Nothing was changed; repeat the command when it has ended.');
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
     * watches. A revision that came to `master` since then is tried in its place at once, because it
     * can be the one that mends it. Every try is saved before it starts, so that one that is killed
     * counts as well. The record of a recovery that succeeded stays until the next release starts.
     *
     * @param array<string,mixed> $instance
     * @return bool false when the attempt needs a person
     */
    private function recoverAutomatically(array $instance): bool
    {
        $prepared = $instance['prepared_release']['revision'] ?? null;
        if ($prepared === null || !self::databaseUntouched($instance)) {
            return false;
        }
        try {
            $master = $this->head($instance);
        } catch (WorkflowError|CommandFailure $error) {
            if (self::stopped($error)) {
                throw $error;
            }
            $master = $prepared;
        }
        // The prepared release can be the former one, which did not start in place of the failed one.
        $newer = !in_array($master, [$prepared, $instance['failed_revision'] ?? null], true);
        $revision = $newer ? $master : $prepared;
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
        $cause = $instance['failure_cause'] ?? $instance['handover']['error'] ?? 'The activation ended without an error, as when the host shuts down.';
        $this->save($instance, ['phase' => 'blocked', 'failure_cause' => $cause, 'automatic_recovery' => [...$record, 'next_at' => self::nextRecovery($attempt)]]);
        $this->notify($name . ' starts. ' . ($newer ? 'It is newer than release ' . $prepared . ', whose' : 'Its') . ' activation failed before any database change: ' . $cause);
        try {
            $started = $this->reactivate($instance, anew: $newer);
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
     * @param bool $anew whether the revision that `master` has now takes the prepared release's place
     * @return bool false when the instance was disabled while its release was prepared anew
     */
    private function reactivate(array $instance, bool $workersRemoved = false, bool $anew = false): bool
    {
        $identity = $instance['id'];
        $enabled = $this->store->enabled($identity);
        try {
            $release = $instance['prepared_release'];
            $bringsController = $this->bringsController($instance, $release);
            if (!$bringsController) {
                ReleaseContract::fromArray($release)->validateInputs($instance);
            }
            if ($workersRemoved) {
                $this->workers->assertRemoved($instance);
            }
            $this->assertDatabaseSettled($instance);
            // The worker lifecycle ends its own operators; its IPC receipt names a volume in use.
            $this->store->recoverReceipts($identity, $this->connections->environment(), self::cleanupBudget($instance), workers: false);
            if ($anew || $this->isBehindItsDatabase($instance, $release) || (!self::adopting($instance) && empty($instance['database_mutation_started']) && !$this->resolves($instance, $release))) {
                // The attempt left the database as it was, so a release prepared anew can replace
                // one whose images left the daemon.
                return $this->deliver($instance, null, $workersRemoved, whileEnabled: $enabled);
            }
            return $bringsController
                ? $this->handOver($instance, ReleaseHandover::RESUME, $release, ['workers_removed' => $workersRemoved])
                : $this->resume($instance, $release, $workersRemoved);
        } catch (\Throwable $error) {
            try {
                $current = $this->required($identity);
                $this->save($current, ['failure_cause' => self::cause($error)]);
                $revision = $current['prepared_release']['revision'] ?? null;
                if ($revision !== null && ($current['release']['revision'] ?? null) !== $revision) {
                    $this->restore($current, $revision);
                }
                if (($current['phase'] ?? null) !== 'ready') {
                    $this->save($current, ['phase' => 'blocked', 'failure' => 'Recovery was not confirmed; retain the saved attempt and checkpoint.']);
                }
            } catch (\Throwable) {
                // The error of the recovery is the one to report.
            }
            throw $error;
        }
    }

    /**
     * Whether the database of a preview has migrations that its interrupted release does not know.
     * The release cannot start then, and only one that is built from the worktree of now can.
     *
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     */
    private function isBehindItsDatabase(array $instance, array $release): bool
    {
        if ($instance['kind'] !== 'preview' || empty($instance['database_mutation_started'])) {
            return false;
        }
        $this->runtime->dependencies($instance);
        try {
            $this->database->inspect($instance, $release);
            return false;
        } catch (WorkflowError) {
            return true;
        }
    }

    /** @param array<string,mixed> $instance */
    private static function adopting(array $instance): bool
    {
        return !empty($instance['adoption']) && empty($instance['ownership_transferred']);
    }

    /**
     * @param array<string,mixed> $instance
     * @param array<string,mixed> $release
     * @return true
     */
    private function resume(array &$instance, array $release, bool $workersRemoved): bool
    {
        ReleaseContract::fromArray($release)->validateInputs($instance);
        $adopting = self::adopting($instance);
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
            return true;
        }
        $this->save($instance, ['migration_hashes' => $catalog['migration_hashes']]);
        $this->freeze($instance, retire: $this->retirement($release, $workersRemoved));
        if (($instance['initialization'] ?? null) === 'initializing') {
            $instance = array_replace($instance, $this->bootstrap->initialize($instance, $release));
        }
        $this->startRelease($instance, $release);
        return true;
    }

    /**
     * Does the step that another controller handed to this code, which comes from the source of
     * the release, and reports to that controller through the record. A release that became ready
     * brings its controller to the automatic updates as well.
     *
     * @param array<string,mixed> $instance the record with the handover, as `ReleaseHandover::accept()` returns it
     */
    public function carryOut(array $instance): void
    {
        $handover = $instance['handover'];
        $identity = $instance['id'];
        try {
            $started = match ($handover['step']) {
                ReleaseHandover::START => $this->start(
                    $instance,
                    $handover['retained'] ? $instance['release'] : null,
                    $handover['workers_removed'],
                    $handover['while_enabled'],
                    ['revision' => $handover['revision'], 'source' => $handover['source']],
                    $handover['without_fallback'],
                ),
                ReleaseHandover::RESUME => $this->resume($instance, $instance['prepared_release'], $handover['workers_removed']),
                ReleaseHandover::RESTORE => $this->restartPrevious($instance, $handover['failed_revision']),
                ReleaseHandover::REPAIR => $this->startMissing($instance, $handover['missing']),
                ReleaseHandover::REBUILD => $this->rebuild($instance, $handover['missing']),
                default => throw new WorkflowError('Unknown handover step: ' . $handover['step']),
            };
        } catch (\Throwable $error) {
            $current = $this->required($identity);
            $this->save($current, ['handover' => [...$handover, 'error' => self::cause($error), 'untried' => $error instanceof ReleaseNotTried]]);
            throw $error;
        }
        $current = $this->required($identity);
        if (!$started) {
            $this->save($current, ['handover' => [...$handover, 'declined' => true]]);
            return;
        }
        if (in_array($handover['step'], [ReleaseHandover::RESTORE, ReleaseHandover::REPAIR, ReleaseHandover::REBUILD], true) || ($handover['retained'] ?? false) || ($current['phase'] ?? null) !== 'ready') {
            return;
        }
        try {
            new ControllerPayload($this->store->root)->replace($handover['source'], $handover['revision']);
        } catch (\RuntimeException $error) {
            $this->notify('The automatic updates keep their former controller: ' . $error->getMessage());
        }
    }
}
