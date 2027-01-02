<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\WorkerRuntimeConfiguration;
use App\Shared\Application\Port\WorkerSupervisorRunnerInterface;
use App\Shared\Infrastructure\Doctrine\DatabaseTimeZoneGuard;
use App\Shared\Infrastructure\Doctrine\Platform\ConnectionRefusal;
use App\Shared\Infrastructure\Messaging\WorkerTransportConfiguration;
use App\Shared\Infrastructure\Worker\Autoscaling\AdmissionLedger;
use App\Shared\Infrastructure\Worker\Autoscaling\CgroupResourceSampler;
use App\Shared\Infrastructure\Worker\Autoscaling\ResourceChannel;
use Baander\Core\EnvironmentVariable;
use Baander\Core\PhpRole;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Resident-role PID-1 runtime. A role that exits cleanly with no descendants restarts under its
 * restart policy, and so does control-loops once no process it left remains; any other exit
 * drains the unit, whose replacement requires external deployment recovery.
 */
#[Exclude]
final readonly class WorkerSupervisorRunner implements WorkerSupervisorRunnerInterface
{
    /** Worker ID of the compact layout's control process, which hosts the relay, scheduler and media loops. */
    public const string CONTROL_LOOPS = 'control-loops';
    private const string TRANSPORTS_FILE = '/config/messenger_transports.php';

    public function __construct(private string $projectDirectory, private string $databaseUrl, private string $controlDatabaseUrl)
    {
        if (!str_starts_with($projectDirectory, '/') || realpath($projectDirectory) !== $projectDirectory
            || !is_file($projectDirectory . '/bin/console') || !is_file($projectDirectory . '/bin/worker-lease-agent.php')
            || !is_file($projectDirectory . '/bin/worker-autoscaler.php')
            || !is_file($projectDirectory . '/bin/worker-native.php') || !is_file($projectDirectory . '/bin/worker-scheduler.php') || !is_file($projectDirectory . '/bin/worker-media.php') || !is_file($projectDirectory . '/bin/worker-media-job.php')
            || !is_file($projectDirectory . '/bin/worker-control-loops.php')
            || !is_file($projectDirectory . self::TRANSPORTS_FILE)
            || $databaseUrl === '' || str_contains($databaseUrl, "\0")
            || $controlDatabaseUrl === '' || str_contains($controlDatabaseUrl, "\0")
        ) {
            throw new \InvalidArgumentException('Worker runner requires a trusted canonical project with console/lease/scheduler/media entrypoints, its transport configuration and database and control database URLs.');
        }
    }

    public function run(WorkerRuntimeConfiguration $configuration): int
    {
        if (!function_exists('posix_getpid') || posix_getpid() !== 1 || !function_exists('pcntl_signal')
            || !function_exists('pcntl_signal_get_handler') || !function_exists('pcntl_async_signals') || !function_exists('pcntl_exec')
        ) {
            throw new \RuntimeException('Worker supervisor must run as deployment PID 1 with pcntl and posix support.');
        }
        $environment = $this->environment();
        if (!is_dir($configuration->lockDirectory) && !mkdir($configuration->lockDirectory, 0700)) {
            throw new \RuntimeException('Cannot create private worker lock directory.');
        }
        $lock = LocalSupervisorLock::acquire($configuration->lockDirectory, 'worker-' . $configuration->unit . '-' . hash('xxh128', $configuration->namespace));
        $previousAsync = pcntl_async_signals(true);
        $previousTerm = pcntl_signal_get_handler(SIGTERM);
        $previousInt = pcntl_signal_get_handler(SIGINT);
        $stopRequested = false;
        $stop = static function () use (&$stopRequested): void { $stopRequested = true; };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        try {
            $startedAt = hrtime(true) / 1e9;
            // Children connect through both URLs (the control URL logs in as its own role), so
            // neither may default to another zone. Once per unit start, before any child exists.
            foreach (array_unique(['application' => $this->databaseUrl, 'control' => $this->controlDatabaseUrl]) as $connection => $databaseUrl) {
                $answered = DatabaseTimeZoneGuard::awaitUtcDefaultAt(
                    $databaseUrl,
                    $startedAt + WorkerPeerHandshake::STARTUP_SECONDS,
                    static function () use (&$stopRequested): bool { return $stopRequested; },
                    fn (?ConnectionRefusal $refusal) => $this->log(['event' => 'worker_supervisor_database', 'connection' => $connection]
                        + ($refusal === null ? ['state' => 'no_answer'] : ['state' => 'refused', 'refusal' => $refusal->value])),
                );
                if (!$answered) {
                    $this->stoppedSummary(0, 0, ['reason' => 'stop_requested', 'trigger' => ['reason' => 'database_no_answer', 'connection' => $connection]]);
                    return 0;
                }
            }
            $environment[EnvironmentVariable::DATABASE_URL] = $this->databaseUrl;
            $environment[EnvironmentVariable::DATABASE_CONTROL_URL] = $this->controlDatabaseUrl;
            $environment[EnvironmentVariable::BAANDER_WORKER_NAMESPACE] = $configuration->namespace;
            $environment[EnvironmentVariable::BAANDER_WORKER_BOOT_ID] = $configuration->bootId;
            $peer = new WorkerPeerHandshake($configuration->ipcDirectory, $configuration->namespace, $configuration->bootId, $configuration->unit, $startedAt, $configuration->deploymentProfile,
                static fn (): float => hrtime(true) / 1e9);
            $environment[EnvironmentVariable::BAANDER_NATIVE_SOCKET] = $peer->socketPath();
            $environment[EnvironmentVariable::BAANDER_WORKER_UNIT] = $configuration->unit;
            $environment[EnvironmentVariable::BAANDER_DEPLOYMENT_PROFILE] = $configuration->deploymentProfile->toJson();
            $environment[EnvironmentVariable::BAANDER_WORKER_AUTOSCALING_PROFILE] = $configuration->autoscaling->toJson();
            $environment[EnvironmentVariable::BAANDER_WORKER_IPC_DIRECTORY] = $configuration->ipcDirectory;
            $readiness = $this->readinessReporter($configuration, $environment);
            $native = null;
            $nativeReady = false;
            $epoch = null;
            $admittedAt = null;
            $ledger = null;
            $resourceChannel = null;
            $resourceSampler = $configuration->unit === 'execution' ? new CgroupResourceSampler() : null;
            $nextResourceSample = 0.0;
            $launchAttempts = 0;
            $definitions = $this->definitions($configuration);
            $roles = array_column($definitions, null, 'id');
            $namespaceScan = PidNamespaceScan::fromProc($this->projectDirectory . '/bin/worker-lease-agent.php');
            $authority = $configuration->unit === 'control'
                ? LeaseAuthority::control($configuration->namespace, $configuration->bootId)
                : LeaseAuthority::observer($configuration->namespace, $configuration->bootId);
            $runtime = new LeasedWorkerRuntime($definitions, $configuration->childProcessCeiling,
                $authority,
                function (WorkerDefinition $definition, WorkerLaunchIdentity $identity) use ($authority, $environment, $configuration, &$stopRequested, &$launchAttempts): WorkerChildProcess {
                    if ($stopRequested) {
                        throw new \RuntimeException('Worker admission stopped.');
                    }
                    $childEnvironment = $this->childEnvironment($environment, $definition, $configuration, $identity, $authority, hrtime(true) / 1e9);
                    ++$launchAttempts;
                    return WorkerChildProcess::start($definition->argv, $definition->directory, STDOUT, STDERR, $childEnvironment);
                },
                fn (array $request, float $now): LeaseAgentProcess => LeaseAgentProcess::start($request, $this->projectDirectory, $now, environment: $environment),
                admissionGate: function () use ($authority, $configuration, $environment, $peer, $resourceSampler, &$native, &$nativeReady, &$epoch, &$admittedAt, &$ledger, &$resourceChannel, &$nextResourceSample): bool {
                    $now = hrtime(true) / 1e9;
                    $lease = $authority->lease($now);
                    if ($lease === null) {
                        return false;
                    }
                    $epoch = $lease->epoch;
                    if ($configuration->unit === 'control' && $ledger === null) {
                        // Create once before execution can observe ready authority.
                        $ledger = new AdmissionLedger($configuration->ipcDirectory, $lease, $configuration->autoscaling, $configuration->deploymentProfile);
                        $ledger->initialize($now);
                    }
                    if ($resourceSampler !== null && $now >= $nextResourceSample) {
                        $resourceChannel ??= new ResourceChannel($configuration->ipcDirectory, $lease);
                        $resourceChannel->publish($resourceSampler->sample($now));
                        $nextResourceSample = $now + $configuration->autoscaling->sampleIntervalMs / 1000;
                    }
                    if ($configuration->unit === 'execution') {
                        if ($native === null) {
                            $nativeEnvironment = $environment;
                            $nativeEnvironment[EnvironmentVariable::BAANDER_WORKER_LEASE_EPOCH] = (string) $epoch;
                            $nativeEnvironment[EnvironmentVariable::BAANDER_WORKER_ID] = 'native';
                            $nativeEnvironment[EnvironmentVariable::BAANDER_WORKER_ROLES] = WorkerRoles::NATIVE;
                            $nativeEnvironment[EnvironmentVariable::BAANDER_WORKER_GENERATION] = '1';
                            $native = WorkerChildProcess::start($this->nativeCommand($configuration), $this->projectDirectory, STDOUT, STDERR, $nativeEnvironment);
                        }
                        if (!$native->poll($now)) {
                            throw new \RuntimeException('Native execution manager exited.');
                        }
                        if (!$nativeReady && file_exists($peer->socketPath())) {
                            // This loop renews the lease as well, so it asks again in its next pass instead of waiting.
                            $client = new NativeExecutionClient($peer->socketPath(), $configuration->namespace, $configuration->bootId, $epoch, 'supervisor', 1, $configuration->deploymentProfile, answerSeconds: 1.0);
                            try {
                                $nativeReady = ($client->handshake()['ready'] ?? false) === true;
                            } catch (NativeExecutionException $error) {
                                $error->unanswered || throw $error;
                            }
                        }
                    }
                    $peer->publish($epoch, $configuration->unit === 'control' || $nativeReady, false, $now);
                    if (($configuration->unit === 'control' || $nativeReady) && $peer->ready($epoch, $now)) {
                        $admittedAt = $now;
                        return true;
                    }
                    return false;
                });
            $drainStarted = null;
            $exitCode = 0;
            /** @var array<string, mixed>|null $cause */
            $cause = null;
            $reported = false;
            $retirementProbe = null;
            $retirementProbed = false;
            BootstrapMemory::release();
            while (true) {
                if ($drainStarted === null && hrtime(true) / 1e9 >= $startedAt + WorkerPeerHandshake::STARTUP_SECONDS && $launchAttempts === 0) {
                    $stopRequested = true;
                    $exitCode = 1;
                    $cause ??= ['reason' => 'no_launch'];
                }
                if ($stopRequested && $drainStarted === null) {
                    $drainStarted = hrtime(true) / 1e9;
                    try {
                        $runtime->requestDrain();
                    } catch (\Throwable) {
                        $exitCode = 1;
                    }
                }
                $passStarted = hrtime(true) / 1e9;
                try {
                    // Execution cannot observe before control has committed and published authority.
                    if ($drainStarted !== null || $configuration->unit !== 'execution' || $epoch !== null || $peer->ready(null, hrtime(true) / 1e9)) {
                        $runtime->tick();
                    }
                } catch (\Throwable $error) {
                    $exitCode = 1;
                    // Source location only: messages may carry connection details.
                    $cause ??= ['reason' => 'management_failed', 'error' => $error::class, 'source' => basename($error->getFile()) . ':' . $error->getLine()];
                    $drainStarted ??= hrtime(true) / 1e9;
                    try {
                        $runtime->requestDrain();
                    } catch (\Throwable) {
                        // Retain the bounded outer teardown when management fails.
                    }
                }
                if ($drainStarted === null) {
                    $leftovers = $this->confirmCleanExits($runtime, $roles, $namespaceScan);
                    $failedWorkers = $this->failedWorkers($runtime);
                    if ($runtime->failureCode() !== null || $failedWorkers !== []) {
                        $exitCode = 1;
                        $cause ??= ['reason' => 'role_failed', 'failure' => $runtime->failureCode(), 'workers' => $failedWorkers]
                            + ($runtime->leaseEvidence() === null ? [] : ['lease' => $runtime->leaseEvidence()])
                            + ($leftovers === [] ? [] : ['leftover' => array_slice($leftovers, 0, 16)]);
                        $drainStarted = hrtime(true) / 1e9;
                        try {
                            $runtime->requestDrain();
                        } catch (\Throwable) {
                            // Continue bounded direct-child reaping; ownership stays reserved.
                        }
                    }
                }
                $admittedThisPass = $admittedAt !== null && $admittedAt >= $passStarted;
                if ($drainStarted === null && $admittedThisPass && $epoch !== null) {
                    try {
                        $readiness->tick($runtime, $native, $epoch);
                    } catch (\Throwable) {
                        // A record that cannot be written goes stale, which the operator reads as not ready.
                    }
                }
                if ($drainStarted !== null) {
                    try {
                        if ($epoch !== null) {
                            $readiness->withdraw($epoch);
                        }
                    } catch (\Throwable) {
                        // The drain proceeds; the record goes stale.
                    }
                    try {
                        $peer->publish($epoch ?? 1, false, true, hrtime(true) / 1e9);
                        $native?->requestStop(hrtime(true) / 1e9, 30.0);
                    } catch (\Throwable) {
                        $exitCode = 1;
                    }
                    if ($exitCode !== 0 && !$reported) {
                        // Before the children are reaped: the drain can pass its limit, and the operator can stop
                        // it. And after every child was told to end, because the log's disk can hold this up.
                        $reported = true;
                        $this->draining($launchAttempts, $cause);
                    }
                    $nativeReaped = $native === null || !$native->poll(hrtime(true) / 1e9);
                    if ($runtime->areDirectChildrenReaped() && $nativeReaped) {
                        // A retirement request fails the lease, the children's authority and the peer
                        // before the operator's stop signal arrives; one observe tells it from a fault.
                        // Started only now, so the helper takes the lease agent's reserved process slot.
                        if ($exitCode === 1 && !$retirementProbed) {
                            $retirementProbed = true;
                            $retirementProbe = $this->retirementProbe($configuration, $environment);
                        }
                        if ($retirementProbe?->poll(hrtime(true) / 1e9) === false) {
                            if (($retirementProbe->takeResult()['category'] ?? null) === LeaseAgentProcess::RETIRING) {
                                $exitCode = 0;
                                $cause = ['reason' => 'retirement_requested', 'trigger' => $cause];
                            }
                            $retirementProbe = null;
                        }
                        if ($retirementProbe === null) {
                            $this->stoppedSummary($launchAttempts, $exitCode, $cause ?? ($stopRequested ? ['reason' => 'stop_requested'] : null));
                            return $exitCode;
                        }
                    }
                    if (hrtime(true) / 1e9 >= $drainStarted + 35.0) {
                        // Replacing this PHP process avoids potentially blocking proc_close
                        // destructors. Fresh PID 1 exits and its namespace owns final teardown.
                        pcntl_exec(PHP_BINARY, ['-r', 'exit(1);']);
                        throw new \RuntimeException('Cannot exit the deployment boundary after its drain deadline.');
                    }
                }
                // The tick admits, reaps and renews; nothing it owns has a deadline inside a
                // quarter-second - restart policies are 30 s, lease renew-ahead margins are
                // multiples of seconds - so a 50 ms cadence keeps every bound with room.
                usleep(50_000);
            }
        } catch (\Throwable $error) {
            // Before the loop, or what it does not handle itself.
            $this->draining($launchAttempts ?? 0, ['reason' => 'supervisor_failed', 'error' => $error::class, 'source' => basename($error->getFile()) . ':' . $error->getLine()]);
            throw $error;
        } finally {
            pcntl_signal(SIGTERM, $previousTerm);
            pcntl_signal(SIGINT, $previousInt);
            pcntl_async_signals($previousAsync);
            $lock->release();
        }
    }

    /**
     * The supervisor observes its own unit with the endpoints its children use, against the
     * argument vectors it launches them with.
     *
     * @param array<string, string> $environment
     */
    private function readinessReporter(WorkerRuntimeConfiguration $configuration, array $environment): WorkerReadinessReporter
    {
        $endpoints = array_intersect_key($environment, array_flip([EnvironmentVariable::REDIS_URL, EnvironmentVariable::MESSENGER_TRANSPORT_DSN]));
        $autoscaling = $configuration->autoscaling->toJson();
        $deploymentProfile = $configuration->deploymentProfile->toJson();

        return new WorkerReadinessReporter(
            new WorkerReadinessRecord($configuration->ipcDirectory, $configuration->namespace, $configuration->bootId, $configuration->unit,
                $configuration->autoscaling, $configuration->deploymentProfile),
            fn (int $epoch): array => WorkerReadinessObservation::observe($configuration->namespace, $configuration->bootId, $epoch, $configuration->unit,
                $autoscaling, $this->projectDirectory, $deploymentProfile, $endpoints),
            static fn (): float => hrtime(true) / 1e9,
        );
    }

    /**
     * The native execution daemon runs without the kernel and reads its role ini.
     *
     * @return list<string>
     */
    private function nativeCommand(WorkerRuntimeConfiguration $configuration): array
    {
        return [PHP_BINARY, ...PhpRole::NativeManager->arguments(), '-d', 'memory_limit=' . $configuration->deploymentProfile->nativeManagerHeapMiB() . 'M',
            $this->projectDirectory . '/bin/worker-native.php'];
    }

    /** @param array<string, string> $environment */
    private function retirementProbe(WorkerRuntimeConfiguration $configuration, array $environment): ?LeaseAgentProcess
    {
        try {
            return LeaseAgentProcess::start(
                ['action' => 'observe', 'sequence' => 1, 'namespace' => $configuration->namespace, 'bootId' => $configuration->bootId, 'epoch' => null, 'ttlSeconds' => 1, 'timeoutSeconds' => LeaseAuthority::FIRST_ATTEMPT_SECONDS],
                $this->projectDirectory,
                hrtime(true) / 1e9,
                environment: $environment,
            );
        } catch (\Throwable) {
            // Without an answer the failure status stands.
            return null;
        }
    }

    /**
     * A role that exited with status 0 and reserves no descendant processes leaves nothing to
     * contain. control-loops reserves the media children and exits cleanly only after reaping
     * them, so its clean exit counts as contained when the PID namespace holds no live process
     * outside the tracked children. A clean exit of any other role that reserves descendants
     * stays unconfirmed and drains the unit.
     *
     * @param array<string, WorkerDefinition> $definitions
     * @return list<int> Processes a control-loops exit left outside the tracked children.
     */
    private function confirmCleanExits(LeasedWorkerRuntime $runtime, array $definitions, PidNamespaceScan $namespaceScan): array
    {
        $snapshot = $runtime->snapshot();
        $leftovers = [];
        foreach ($snapshot as $id => $worker) {
            if ($worker['pid'] !== null || $worker['containmentPending'] !== true || !is_array($worker['identity'])
                || $worker['exitCode'] !== 0 || $worker['terminationSignal'] !== null || $worker['errorCode'] !== null
            ) {
                continue;
            }
            if ($id === self::CONTROL_LOOPS) {
                $tracked = array_column($snapshot, 'pid') |> array_filter(...) |> array_values(...);
                try {
                    $leftovers = $namespaceScan->untracked($tracked);
                } catch (\Throwable) {
                    // An unreadable namespace confirms nothing.
                    continue;
                }
                if ($leftovers !== []) {
                    continue;
                }
            } elseif (($definitions[$id] ?? null)?->descendantProcessReservation !== 0) {
                continue;
            }
            $runtime->acknowledgeContainment(new WorkerLaunchIdentity(...$worker['identity']));
        }

        return $leftovers;
    }

    /** @return list<array{id: string, state: mixed, exitCode: mixed, terminationSignal: mixed, errorCode: mixed}> */
    private function failedWorkers(LeasedWorkerRuntime $runtime): array
    {
        $failedWorkers = [];
        foreach ($runtime->snapshot() as $id => $worker) {
            // A clean exit waiting out its restart delay is a recycle, not a failure.
            if (in_array($worker['state'], ['awaiting_containment', 'exhausted'], true)
                || ($worker['exitCode'] ?? 0) !== 0 || $worker['terminationSignal'] !== null || $worker['errorCode'] !== null
            ) {
                $failedWorkers[] = ['id' => $id, 'state' => $worker['state'], 'exitCode' => $worker['exitCode'],
                    'terminationSignal' => $worker['terminationSignal'], 'errorCode' => $worker['errorCode']];
            }
        }
        return $failedWorkers;
    }

    /**
     * Best-effort bounded diagnostics after direct reaping; never a readiness or containment receipt.
     *
     * @param array<string, mixed>|null $cause The first reason the unit drained, when it was not asked to stop.
     */
    private function stoppedSummary(int $launchAttempts, int $exitCode, ?array $cause): void
    {
        $this->log(['event' => 'worker_supervisor_stopped', 'launchAttempts' => $launchAttempts, 'exitCode' => $exitCode, 'cause' => $cause]);
        if ($exitCode !== 0) {
            $this->logEnd('The worker unit ended on its own; the pair needs a new start.', 'ERROR', 'worker_supervisor_stopped', $launchAttempts, $cause);
        } elseif (($cause['reason'] ?? null) === 'retirement_requested') {
            $this->logEnd('The worker unit ended because its deployment retired it.', 'INFO', 'worker_supervisor_stopped', $launchAttempts, $cause);
        }
    }

    /**
     * Says why the unit ends, as soon as it is known and before the children are reaped. Whether the
     * deployment's retirement is behind it shows only after that.
     *
     * @param array<string, mixed>|null $cause
     */
    private function draining(int $launchAttempts, ?array $cause): void
    {
        $this->log(['event' => 'worker_supervisor_draining', 'launchAttempts' => $launchAttempts, 'cause' => $cause]);
        $this->logEnd('The worker unit stops its work.', 'WARNING', 'worker_supervisor_draining', $launchAttempts, $cause);
    }

    /**
     * The container's output goes with the container, which the next start of the pair removes. The
     * boot's directory on the log volume stays, so a unit that fails writes its reason to the
     * error.log there as well, as a record of the application's own log format.
     *
     * @param 'ERROR'|'INFO'|'WARNING' $level
     * @param array<string, mixed>|null $cause
     */
    private function logEnd(string $message, string $level, string $event, int $launchAttempts, ?array $cause): void
    {
        $directory = getenv(EnvironmentVariable::BAANDER_LOG_DIR);
        if (!is_string($directory) || !str_starts_with($directory, '/')) {
            return;
        }
        try {
            $record = json_encode([
                'message' => $message,
                'context' => ['event' => $event, 'unit' => getenv(EnvironmentVariable::BAANDER_WORKER_UNIT) ?: null, 'launchAttempts' => $launchAttempts, 'cause' => $cause],
                'level' => ['INFO' => 200, 'WARNING' => 300, 'ERROR' => 400][$level], 'level_name' => $level, 'channel' => 'worker',
                'datetime' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'), 'extra' => new \stdClass(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (is_dir($directory) || @mkdir($directory, 0777, true) || is_dir($directory)) {
                @file_put_contents($directory . '/error.log', $record . "\n", FILE_APPEND);
            }
        } catch (\Throwable) {
            // Diagnostic failure cannot delay the deployment exit.
        }
    }

    /** @param array<string, mixed> $record */
    private function log(array $record): void
    {
        $blocked = stream_get_meta_data(STDOUT)['blocked'];
        try {
            if (stream_set_blocking(STDOUT, false)) {
                fwrite(STDOUT, json_encode($record, JSON_THROW_ON_ERROR) . "\n");
            }
        } catch (\Throwable) {
            // Diagnostic failure cannot reopen admission or delay the deployment exit.
        } finally {
            stream_set_blocking(STDOUT, $blocked);
        }
    }

    /** @return list<WorkerDefinition> */
    private function definitions(WorkerRuntimeConfiguration $configuration): array
    {
        if ($this->receivers() !== ['async', 'scheduler']) {
            throw new \RuntimeException('Worker units require the async and scheduler receiver catalog.');
        }
        $heap = $configuration->deploymentProfile->phpHeapMiB() . 'M';

        return $configuration->unit === 'execution'
            ? $this->executionDefinitions($configuration, $heap)
            : $this->controlDefinitions($configuration, $heap);
    }

    /**
     * The split layout consumes each queue in its own process. In compact the first consumer
     * takes the scheduler queue before async: Messenger's worker polls its receivers in the order
     * given and starts again from the first after each message, so due scheduled work waits only
     * behind the message in hand.
     *
     * @return list<WorkerDefinition>
     */
    private function executionDefinitions(WorkerRuntimeConfiguration $configuration, string $heap): array
    {
        $compact = $configuration->deploymentProfile->isCompact();
        $helpers = WorkerRuntimeConfiguration::CONSUMER_DESCENDANTS;
        // The process that takes the scheduler queue also owns the scheduled console child.
        $schedulerHelpers = $helpers + ($configuration->scheduledConsoleReservationBytes > 0 ? 1 : 0);
        $consume = fn (string ...$receivers): array => [PHP_BINARY, '-d', 'memory_limit=' . $heap, $this->projectDirectory . '/bin/console',
            'messenger:consume', ...$receivers, '--memory-limit=' . $heap, '--keepalive=30', '--no-interaction'];
        $definitions = [];
        foreach ($configuration->autoscaling->consumerIds() as $slot => $id) {
            $definitions[] = $compact && $slot === 0
                ? new WorkerDefinition($id, $consume('scheduler', 'async'), $this->projectDirectory, 30.0,
                    descendantProcessReservation: $schedulerHelpers, roles: [WorkerRoles::CONSUMER, WorkerRoles::SCHEDULED_CONSUMER])
                : new WorkerDefinition($id, $consume('async'), $this->projectDirectory, 30.0,
                    descendantProcessReservation: $helpers, roles: [WorkerRoles::CONSUMER]);
        }
        if (!$compact) {
            $definitions[] = new WorkerDefinition('scheduled-consumer', $consume('scheduler'), $this->projectDirectory, 30.0,
                descendantProcessReservation: $schedulerHelpers, roles: [WorkerRoles::SCHEDULED_CONSUMER]);
        }

        return $definitions;
    }

    /**
     * The split layout runs the relay, scheduler and media manager as separate processes; compact
     * hosts them in control-loops. A fixed consumer count leaves the autoscaler nothing to scale.
     * The autoscaler runs without the kernel and reads its role ini; the others boot the kernel
     * and read the default configuration.
     *
     * @return list<WorkerDefinition>
     */
    private function controlDefinitions(WorkerRuntimeConfiguration $configuration, string $heap): array
    {
        $php = [PHP_BINARY, '-d', 'memory_limit=' . $heap];
        // Media children run every command through the native daemon, so each slot adds one process.
        $mediaChildren = $configuration->deploymentProfile->mediaChildSlots();
        $definitions = $configuration->deploymentProfile->isCompact()
            ? [
                new WorkerDefinition(self::CONTROL_LOOPS, [...$php, $this->projectDirectory . '/bin/worker-control-loops.php'], $this->projectDirectory, 30.0,
                    descendantProcessReservation: $mediaChildren, roles: [WorkerRoles::RELAY, WorkerRoles::SCHEDULER, WorkerRoles::MEDIA]),
            ]
            : [
                new WorkerDefinition('relay', [...$php, $this->projectDirectory . '/bin/console', 'app:outbox:consume', '--time-limit=86400', '--no-interaction'],
                    $this->projectDirectory, 30.0),
                new WorkerDefinition('scheduler', [...$php, $this->projectDirectory . '/bin/worker-scheduler.php'], $this->projectDirectory, 30.0),
                new WorkerDefinition('media', [...$php, $this->projectDirectory . '/bin/worker-media.php'], $this->projectDirectory, 30.0,
                    descendantProcessReservation: $mediaChildren),
            ];
        if (!$configuration->autoscaling->isFixed()) {
            $definitions[] = new WorkerDefinition('autoscaler', [PHP_BINARY, ...PhpRole::Autoscaler->arguments(), '-d', 'memory_limit=' . $heap, $this->projectDirectory . '/bin/worker-autoscaler.php'],
                $this->projectDirectory, 30.0);
        }

        return $definitions;
    }

    private function receivers(): mixed
    {
        $transports = require $this->projectDirectory . self::TRANSPORTS_FILE;
        return is_array($transports) ? $transports['receivers'] ?? null : null;
    }

    /**
     * @param array<string, string> $environment
     * @return array<string, string>
     */
    private function childEnvironment(array $environment, WorkerDefinition $definition, WorkerRuntimeConfiguration $configuration, WorkerLaunchIdentity $identity, LeaseAuthority $authority, float $now): array
    {
        $lease = $authority->lease($now);
        if ($lease === null || $lease->namespace !== $identity->deploymentId || $lease->bootId !== $identity->supervisorBootId
            || $identity->deploymentId !== $configuration->namespace || $identity->supervisorBootId !== $configuration->bootId
            || $identity->workerId !== $definition->id
        ) {
            throw new \RuntimeException('Worker admission requires current committed deployment authority and matching launch identity.');
        }
        $environment[EnvironmentVariable::BAANDER_WORKER_NAMESPACE] = $identity->deploymentId;
        $environment[EnvironmentVariable::BAANDER_WORKER_BOOT_ID] = $identity->supervisorBootId;
        $environment[EnvironmentVariable::BAANDER_WORKER_ID] = $identity->workerId;
        $environment[EnvironmentVariable::BAANDER_WORKER_ROLES] = WorkerRoles::encode($definition->roles);
        $environment[EnvironmentVariable::BAANDER_WORKER_GENERATION] = (string) $identity->generation;
        $environment[EnvironmentVariable::BAANDER_WORKER_LEASE_EPOCH] = (string) $lease->epoch;
        $environment[EnvironmentVariable::MESSENGER_CONSUMER_NAME] = 'worker-' . substr(hash('xxh128', $identity->deploymentId), 0, 16) . '-' . $identity->supervisorBootId . '-' . $identity->workerId . '-' . $identity->generation;
        return $this->roleEnvironment($environment, $definition, $configuration);
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        $environment = [];
        foreach ([getenv(), $_ENV, $_SERVER] as $source) {
            foreach ($source as $name => $value) {
                if (is_string($name) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $name) === 1 && is_scalar($value)) {
                    $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
                    if (!str_contains($text, "\0")) {
                        $environment[$name] = $text;
                    }
                }
            }
        }
        // Values resolved by the parent are external configuration in a fresh
        // child. Parent Dotenv provenance would incorrectly permit overriding
        // explicit launch identity when the child's kernel loads its own files.
        unset($environment['SYMFONY_DOTENV_VARS']);
        // Only the admitted scheduled-consumer role may receive a nested console reservation.
        $environment[EnvironmentVariable::BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES] = '0';
        WorkerTransportConfiguration::validate($environment, required: true);
        return $environment;
    }

    /**
     * @param array<string, string> $environment
     * @return array<string, string>
     */
    private function roleEnvironment(array $environment, WorkerDefinition $definition, WorkerRuntimeConfiguration $configuration): array
    {
        $scheduled = in_array(WorkerRoles::SCHEDULED_CONSUMER, $definition->roles, true);
        $environment[EnvironmentVariable::BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES] = (string) ($scheduled ? $configuration->scheduledConsoleReservationBytes : 0);
        return $environment;
    }
}
