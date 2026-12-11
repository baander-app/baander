<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole\ProcessPool;

use App\Shared\Infrastructure\Swoole\Async;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Swoole\Process;
use Swoole\Table;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use Throwable;

/**
 * Generic CPU process pool for offloading CPU-bound work from Swoole HTTP workers.
 *
 * Uses individual Swoole\Process objects (not Process\Pool) because Swoole
 * forbids creating Process\Pool after Server exists. Workers communicate via
 * unix socket pipes (write/read). Results are written directly to a shared
 * Swoole\Table by the worker processes — no push/pop needed, making this
 * compatible with containers that lack System V message queues.
 *
 * Handlers are identified by FQCN — workers instantiate fresh copies via
 * new $class(...$args). This avoids fragile serialize()/unserialize() of
 * service objects across process boundaries.
 *
 * Each worker leads a process group of its own, which the processes its jobs
 * start, such as FFmpeg, join. Stopping a worker's group stops what it started
 * with it, and the server's own process group is never signalled.
 */
final class CpuProcessPool implements Bootable, CpuProcessPoolInterface
{
    private const string SHUTDOWN_MESSAGE = "\0baander:cpu-pool:shutdown";
    /** Distinct dispatch limit keys the pool can track (a few job kinds use one). */
    private const int LIMIT_KEYS = 64;
    /**
     * Conflict proportion for the health and limit tables. With Swoole's default
     * (0.2) a table runs out of overflow rows before it holds `size` keys; 1.0
     * makes room for every key whatever it hashes to. Both tables are small.
     */
    private const float CONFLICT_PROPORTION = 1.0;
    private ?int $ownerPid = null;
    private ?int $healthTimerId = null;
    private ?int $healthTimerOwnerPid = null;
    private bool $shutdownActive = false;

    /** @var array<int, Process> */
    private array $workers = [];
    private bool $booted = false;
    private bool $shuttingDown = false;
    private ?Table $resultTable = null;
    private int $nextWorker = 0;
    private ?Table $healthTable = null;
    /** Jobs queued or running per dispatch limit key, shared with every forked process. */
    private ?Table $limitTable = null;
    private int $bootGeneration = 0;

    /** @var array<string, ProcessPoolWorkerInterface> */
    private array $handlerMap = [];

    /** @var string JSON-encoded handler registry: {type => {class, args}} */
    private string $handlerRegistry = '';

    /** @var string Directory where worker results are written as JSON files. */
    private readonly string $resultDir;

    /**
     * @param iterable<ProcessPoolWorkerInterface> $handlers
     * @param CoWrapper|null $coWrapper Releases the pooled logger after each health
     *        check tick. The container passes it; it is optional only for tests.
     */
    public function __construct(
        private readonly iterable $handlers,
        private readonly int $workerCount,
        private readonly LoggerInterface $logger,
        private readonly int $resultTableSize = 8192,
        ?string $resultDir = null,
        private readonly ?CoWrapper $coWrapper = null,
    )
    {
        $this->resultDir = $resultDir ?? sys_get_temp_dir() . '/baander_cpu_pool_results';
    }

    /** The pool that $locator holds; null without a locator or when it does not hold the pool. */
    public static function fromLocator(?ContainerInterface $locator): ?self
    {
        if ($locator === null || !$locator->has(self::class)) {
            return null;
        }

        return $locator->get(self::class);
    }

    public static function resultKey(string $type, string $jobId, ?int $segmentIndex = null): string
    {
        if ($segmentIndex !== null) {
            return sprintf('%s:%s:%d', $type, $jobId, $segmentIndex);
        }

        return sprintf('%s:%s', $type, $jobId);
    }

    public function boot(array $runtimeConfiguration = []): void
    {
        if ($this->booted) {
            return;
        }

        if (!function_exists('pcntl_waitid')) {
            throw new RuntimeException('CPU process pool requires pcntl_waitid for owned-child reaping.');
        }
        if ($this->workers !== [] || $this->shutdownActive) {
            throw new RuntimeException('CPU process pool still has workers awaiting shutdown.');
        }
        if ($this->workerCount < 1) {
            throw new RuntimeException('CPU process pool requires at least one worker.');
        }
        $this->workers = [];
        $this->shuttingDown = false;
        $this->nextWorker = 0;
        $this->handlerMap = [];

        foreach ($this->handlers as $handler) {
            foreach ($handler->supportedTypes() as $type) {
                $this->handlerMap[$type] = $handler;
            }
        }

        if ($this->handlerMap === []) {
            $this->logger->warning('CPU process pool has no registered handlers — pool not started');

            return;
        }

        $registry = [];
        foreach ($this->handlerMap as $type => $handler) {
            $registry[$type] = ['class' => $handler::class, 'args' => []];
        }
        $this->handlerRegistry = json_encode($registry, JSON_THROW_ON_ERROR);

        $this->ownerPid = getmypid();
        try {
            // Keep this table across reboots: inherited HTTP workers must see
            // shutdown and must never mistake a later generation for their own.
            if ($this->healthTable === null) {
                $this->healthTable = new Table($this->workerCount + 1, self::CONFLICT_PROPORTION);
                foreach (['generation', 'alive', 'pid'] as $column) {
                    $this->healthTable->column($column, Table::TYPE_INT);
                }
                if (!$this->healthTable->create()) {
                    throw new RuntimeException('Unable to create CPU pool health table.');
                }
            }
            ++$this->bootGeneration;
            $this->publishHealth('pool', false);

            // Shared result table must be created BEFORE fork.
            // Workers write results directly to this table — no IPC needed.
            $this->resultTable = new Table($this->resultTableSize);
            $this->resultTable->column('data', Table::TYPE_STRING, 65536);
            $this->resultTable->column('status', Table::TYPE_STRING, 32);
            $this->resultTable->create();

            // Limit counters start at zero with each generation: a stopped
            // generation's workers are gone, and so are the jobs they held.
            $this->limitTable = new Table(self::LIMIT_KEYS, self::CONFLICT_PROPORTION);
            $this->limitTable->column('count', Table::TYPE_INT);
            if (!$this->limitTable->create()) {
                throw new RuntimeException('Unable to create CPU pool limit table.');
            }

            // Results are also persisted as files: Swoole\Table can return corrupted
            // or empty data under concurrent access, so the file acts as the source
            // of truth. The table is kept as a fast hint for backwards compatibility.
            if (!is_dir($this->resultDir)) {
                @mkdir($this->resultDir, 0755, true);
            }

            for ($i = 0; $i < $this->workerCount; $i++) {
                $registry = $this->handlerRegistry;
                $table = $this->resultTable;
                $limits = $this->limitTable;

                $process = new Process(function (Process $worker) use ($registry, $table, $limits): void {
                    // The parent sets the group too; whichever runs first wins the race with shutdown.
                    posix_setpgid(0, 0);
                    $worker->name(sprintf('cpu-pool-worker-%d', $worker->id));

                    $handlers = json_decode($registry, true, 512, JSON_THROW_ON_ERROR);

                    while (true) {
                        $data = $worker->read();
                        if ($data === '' || $data === self::SHUTDOWN_MESSAGE) {
                            break;
                        }

                        if ($data === false) {
                            // Transient pipe read failure — do not treat as EOF.
                            // The next read should either return data or the real EOF.
                            error_log('[CpuProcessPool] Worker read returned false, retrying');
                            usleep(10_000);
                            continue;
                        }

                        $resultKey = '';
                        $limitKey = '';

                        try {
                            $job = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                            $type = $job['type'] ?? '';
                            $resultKey = $job['_result_key'] ?? '';
                            $limitKey = $job['_limit_key'] ?? '';

                            $entry = $handlers[$type] ?? null;
                            if ($entry === null) {
                                $this->writeResult($table, $resultKey, 'error', sprintf('No handler for job type: %s', $type));
                                continue;
                            }

                            $class = $entry['class'];
                            if (!class_exists($class)) {
                                $this->writeResult($table, $resultKey, 'error', sprintf('Handler class not found: %s', $class));
                                continue;
                            }

                            /** @var ProcessPoolWorkerInterface $handler */
                            $handler = new $class(...$entry['args']);
                            $result = $handler->handle($data);
                            $this->writeResult($table, $resultKey, 'ok', $result);
                        } catch (Throwable $e) {
                            $this->writeResult($table, $resultKey, 'error', $e->getMessage());
                        } finally {
                            if (is_string($limitKey) && $limitKey !== '') {
                                $limits->decr($limitKey, 'count');
                            }
                        }
                    }
                }, false, SWOOLE_IPC_UNIXSOCK);

                $pid = $process->start();
                if ($pid === false || $pid < 1) {
                    $process->close();
                    throw new RuntimeException('Unable to start CPU pool worker.');
                }
                @posix_setpgid($pid, $pid);
                $this->workers[$i] = $process;
                $this->publishHealth((string) $i, true, $pid);
            }

            $this->booted = true;
            $this->publishHealth('pool', true);
        } catch (Throwable $error) {
            try {
                $this->shutdown();
            } catch (Throwable $cleanupError) {
                $this->logger->error('CPU pool startup cleanup failed', ['error' => $cleanupError->getMessage()]);
            }
            throw $error;
        }

        // The boot-owning server process starts monitoring after the HTTP server forks.
        $this->logger->info('CPU process pool started', [
            'workers' => count($this->workers),
            'handlers' => array_keys($this->handlerMap),
        ]);
    }

    private function writeResult(?Table $table, string $key, string $status, string $data): void
    {
        if ($key === '') {
            return;
        }

        if ($table !== null) {
            if ($table->exists($key)) {
                $table->del($key);
            }

            // Best effort: the file below is the result. A full table makes set()
            // warn, and a warning turned into an exception would stop this worker.
            @$table->set($key, [
                'data'   => $data,
                'status' => $status,
            ]);
        }

        // Write the authoritative result to disk. The consumer reads this file,
        // so Swoole Table races/corruption cannot break completion detection.
        $filePath = $this->resultFilePath($key);
        $tmpPath = $filePath . '.tmp' . getmypid();
        $encoded = json_encode([
            'data'   => $data,
            'status' => $status,
        ], JSON_THROW_ON_ERROR);

        if (!is_dir($this->resultDir)) {
            @mkdir($this->resultDir, 0755, true);
        }

        $written = @file_put_contents($tmpPath, $encoded, LOCK_EX);
        if ($written === false) {
            error_log(sprintf('[CpuProcessPool] Failed to write result temp file: %s', $tmpPath));

            return;
        }

        if (!@rename($tmpPath, $filePath)) {
            error_log(sprintf('[CpuProcessPool] Failed to rename result file: %s -> %s', $tmpPath, $filePath));
            @unlink($tmpPath);
        }
    }

    private function resultFilePath(string $key): string
    {
        // Colons and other special characters are valid in most filesystems,
        // but keep the filename bounded by hashing the key.
        return $this->resultDir . '/' . hash('xxh128', $key) . '.json';
    }

    /**
     * Read and remove a worker result. Returns null if the result is not yet
     * available. This is the preferred way for consumers to wait for jobs:
     * it is immune to the Swoole Table corruption that can return false/empty
     * data for an existing key.
     *
     * @return array{data: string, status: string}|null
     */
    public function readResult(string $key): ?array
    {
        $filePath = $this->resultFilePath($key);
        if (!is_file($filePath)) {
            return null;
        }

        $raw = @file_get_contents($filePath);
        @unlink($filePath);
        // The row is never read again; without this the table fills up and keeps
        // up to 64 KB of shared memory per finished job.
        $this->resultTable?->del($key);

        if ($raw === false || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($decoded) || !isset($decoded['data']) || !isset($decoded['status'])) {
            return null;
        }

        if (!is_string($decoded['data']) || !is_string($decoded['status'])) {
            return null;
        }

        return ['data' => $decoded['data'], 'status' => $decoded['status']];
    }

    public function dispatch(string $payload, string $key): void
    {
        $this->send($payload, ['_result_key' => $key]);
    }

    public function dispatchWithinLimit(string $payload, string $resultKey, string $limitKey, int $limit): bool
    {
        if ($limit < 1 || $limitKey === '') {
            throw new \InvalidArgumentException('A dispatch limit needs a key and at least one slot.');
        }
        $limits = $this->limitTable;
        if ($limits === null || !$this->isRunning()) {
            throw new RuntimeException('CPU process pool is not running. Call boot() first.');
        }

        // incr is atomic across processes, so concurrent dispatchers never both
        // take the last slot. The table has room for far more keys than use it.
        // A full table makes incr() warn and fail for a new key. Swoole declares a
        // numeric result but returns false then (measured on Swoole 6.2.1), and
        // false is never above the limit, so the job would run without one. The
        // key has no row in that case; a key that has a row never fails.
        $count = @$limits->incr($limitKey, 'count');
        if (!$limits->exists($limitKey)) {
            $this->logger->warning('CPU pool limit table is full; treating the dispatch limit as reached', [
                'limitKey' => $limitKey,
            ]);

            return false;
        }
        if ($count > $limit) {
            $limits->decr($limitKey, 'count');

            return false;
        }

        try {
            $this->send($payload, ['_result_key' => $resultKey, '_limit_key' => $limitKey]);
        } catch (Throwable $error) {
            $limits->decr($limitKey, 'count');
            throw $error;
        }

        return true;
    }

    /** @param array<string, string> $fields added to the payload's JSON object */
    private function send(string $payload, array $fields): void
    {
        if (!$this->isRunning()) {
            throw new RuntimeException('CPU process pool is not running. Call boot() first.');
        }

        if ($this->shuttingDown) {
            throw new RuntimeException('CPU process pool is shutting down');
        }

        // Inject the pool's fields without a full decode/re-encode cycle.
        $payload = rtrim($payload);
        if (!str_ends_with($payload, '}')) {
            throw new RuntimeException('Invalid payload format: expected JSON object');
        }

        $injected = '';
        foreach ($fields as $name => $value) {
            $injected .= sprintf(',"%s":%s', $name, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        $payload = substr($payload, 0, -1) . $injected . '}';

        // Round-robin with dead-worker skip
        $workerId = $this->nextWorker % $this->workerCount;
        for ($attempt = 0; $attempt < $this->workerCount; $attempt++) {
            if ($this->workerIsAvailable($workerId)) {
                break;
            }
            $this->nextWorker++;
            $workerId = $this->nextWorker % $this->workerCount;
        }

        if (!$this->acceptingWork() || !$this->workerIsAvailable($workerId)) {
            throw new RuntimeException('All CPU pool workers are dead');
        }

        $this->nextWorker++;
        if ($this->workers[$workerId]->write($payload) !== strlen($payload)) {
            throw new RuntimeException('CPU pool worker did not accept the complete job.');
        }
    }

    public function startHealthCheck(): void
    {
        if ($this->ownerPid !== null && $this->ownerPid !== getmypid()) {
            throw new RuntimeException('Only the CPU pool owner may monitor its workers.');
        }
        if (!$this->booted || $this->workers === [] || $this->shuttingDown) {
            return;
        }
        if ($this->healthTimerId !== null && $this->healthTimerOwnerPid === getmypid()) {
            return;
        }

        $this->healthTimerOwnerPid = getmypid();
        $this->healthTimerId = Timer::tick(5000, function (): void {
            // Each tick runs in a new coroutine the swoole bundle does not manage, and
            // reaping an exited worker logs through the pooled logger.
            $this->coWrapper?->defer();
            if (!$this->booted || $this->shuttingDown) {
                $this->stopHealthCheck();
                return;
            }
            $this->reapExitedWorkers();
        });
    }

    /** Ends the owner's health check, which would otherwise keep the server master's event loop running. */
    public function stopHealthCheck(): void
    {
        if ($this->healthTimerId !== null && $this->healthTimerOwnerPid === getmypid()) {
            Timer::clear($this->healthTimerId);
        }
        $this->healthTimerId = null;
        $this->healthTimerOwnerPid = null;
    }

    public function shutdown(): void
    {
        if ($this->ownerPid !== null && $this->ownerPid !== getmypid()) {
            throw new RuntimeException('Only the CPU pool owner may shut down its workers.');
        }
        if ($this->shutdownActive) {
            return;
        }
        $this->shutdownActive = true;
        $this->shuttingDown = true;
        $this->booted = false;
        try {
            if ($this->healthTable !== null) {
                $this->publishHealth('pool', false);
            }
            $this->stopHealthCheck();
            // Account for exited/reaped children before sending to any PID.
            $this->reapExitedWorkers();
            foreach ($this->workers as $worker) {
                // A full datagram queue must not turn shutdown into a blocking
                // write. Failure falls through to bounded kill and reap below.
                try {
                    $sent = $worker->setTimeout(0.01) && @$worker->write(self::SHUTDOWN_MESSAGE) !== false;
                } catch (Throwable) {
                    // Runtime error handlers can turn a full/closed pipe's
                    // warning into an exception. Cleanup must still continue.
                    $sent = false;
                }
                if (!$sent) {
                    $this->logger->warning('Could not send CPU pool shutdown message', ['pid' => $worker->pid]);
                }
            }
            $this->killAllWorkers();
            if ($this->resultTable !== null) {
                $this->resultTable->destroy();
                $this->resultTable = null;
            }
            if ($this->limitTable !== null) {
                $this->limitTable->destroy();
                $this->limitTable = null;
            }
            $this->ownerPid = null;
            $this->logger->info('CPU process pool shut down');
        } finally {
            $this->shutdownActive = false;
        }
    }

    /**
     * Drain, then stop and reap only this pool's children within shared deadlines.
     *
     * A worker still running after the drain is busy with a job, and may wait for
     * a process it started, such as FFmpeg. Its process group gets SIGTERM, so
     * FFmpeg can stop on its own, then SIGKILL: the worker and every process it
     * started stop, even one that outlived the worker.
     */
    private function killAllWorkers(): void
    {
        $this->waitForWorkers(2.0);
        // reapExitedWorkers has just confirmed these are still our children.
        // Unreaped child PIDs cannot be reused between this check and the signal.
        $groups = $this->workerPids();
        $this->signalGroups($groups, SIGTERM);
        $this->waitForWorkers(0.5);
        // A group outlives its leader while a member runs, and its id is not reused until then.
        $this->signalGroups($groups, SIGKILL);
        $this->waitForWorkers(0.5);
        if ($this->workers !== []) {
            throw new RuntimeException('CPU pool shutdown could not confirm every child exit.');
        }
    }

    /** @param list<int> $groups worker PIDs, each its worker's process group */
    private function signalGroups(array $groups, int $signal): void
    {
        foreach ($groups as $group) {
            if (posix_kill(-$group, $signal) || !in_array($group, $this->workerPids(), true)) {
                continue;
            }
            // The worker is ours but leads no group: signal the worker alone.
            if (!posix_kill($group, $signal)) {
                $this->logger->warning('Could not stop CPU pool worker', ['pid' => $group, 'signal' => $signal]);
            }
        }
    }

    private function waitForWorkers(float $seconds): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
        do {
            $this->reapExitedWorkers();
            if ($this->workers === []) {
                return;
            }
            Async::sleep(0.01);
        } while (hrtime(true) < $deadline);
        $this->reapExitedWorkers();
    }

    private function reapExitedWorkers(): void
    {
        foreach ($this->workers as $workerId => $worker) {
            // Explicit PID and WNOHANG keep this safe in the server reactor.
            // Unlike waitpid, waitid remains available during Swoole coroutines.
            $info = [];
            $waited = pcntl_waitid(P_PID, $worker->pid, $info, WEXITED | WNOHANG);
            if (($waited && ($info['pid'] ?? 0) === $worker->pid)
                || (!$waited && pcntl_get_last_error() === PCNTL_ECHILD)) {
                // ECHILD includes a child already collected by Swoole. Never
                // signal that PID: it is no longer ours and may be reused.
                $this->publishHealth((string) $workerId, false, $worker->pid);
                $worker->close();
                unset($this->workers[$workerId]);
                if (!$this->shuttingDown) {
                    $this->logger->error('CPU pool worker exited', ['workerId' => $workerId, 'pid' => $worker->pid]);
                }
            } elseif (!$waited && pcntl_get_last_error() !== PCNTL_EINTR) {
                throw new RuntimeException('Unable to reap CPU pool child: ' . pcntl_strerror(pcntl_get_last_error()));
            }
        }
    }

    public function isRunning(): bool
    {
        if (!$this->acceptingWork()) {
            return false;
        }
        foreach (array_keys($this->workers) as $workerId) {
            if ($this->workerIsAvailable($workerId)) {
                return true;
            }
        }
        return false;
    }

    private function publishHealth(string $key, bool $alive, int $pid = 0): void
    {
        if ($this->healthTable === null || !$this->healthTable->set($key, [
            'generation' => $this->bootGeneration, 'alive' => (int) $alive, 'pid' => $pid,
        ])) {
            throw new RuntimeException('Unable to publish CPU pool health.');
        }
    }

    private function acceptingWork(): bool
    {
        $state = $this->healthTable?->get('pool');
        return $this->booted && !$this->shuttingDown && is_array($state)
            && $state['generation'] === $this->bootGeneration && $state['alive'] === 1;
    }

    private function workerIsAvailable(int $workerId): bool
    {
        $worker = $this->workers[$workerId] ?? null;
        $state = $this->healthTable?->get((string) $workerId);
        return $worker !== null && is_array($state)
            && $state['generation'] === $this->bootGeneration && $state['alive'] === 1
            && $state['pid'] === $worker->pid;
    }

    /**
     * The process ids of the pool's workers that have not been reaped.
     *
     * @return list<int>
     */
    public function workerPids(): array
    {
        return array_values(array_map(static fn (Process $worker): int => (int) $worker->pid, $this->workers));
    }

    public function getWorkerCount(): int
    {
        return $this->workerCount;
    }

    public function getResultTable(): ?Table
    {
        return $this->resultTable;
    }
}
