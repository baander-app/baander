<?php

declare(strict_types=1);

namespace Baander\Process\Execution;

use Baander\Filesystem\PrivateDirectory;
use RuntimeException;
use Swoole\Process;

final class RunningProcess
{
    private const float PIPE_DRAIN_GRACE = 0.25;
    private const float DESCENDANT_GRACE = 0.25;
    private const int MAX_BYTES_PER_DRAIN = 262_144;
    /** A host under load can stand still for seconds. A launcher that ends closes the pipe and is not waited for. */
    private const float GROUP_LAUNCH_SECONDS = 15;

    /** @var resource */
    private $process;
    /** @var array<int, resource> */
    private array $pipes;
    /** @var resource|null */
    private $log = null;
    /** @var resource|null */
    private $stderrLog = null;
    private float $started;
    private float $nextLook;
    private ?float $stopping = null;
    private ?float $exited = null;
    private bool $killed = false;
    private bool $timedOut = false;
    private bool $cancelled = false;
    private ?int $requestedSignal = null;
    private int $inputOffset = 0;
    private string $stdout = '';
    private string $stderr = '';
    private ?int $exitCode = null;
    private ?int $signal = null;
    private ?int $group = null;
    private int $pid;
    private bool $startedProcess = false;
    private ?ProcessResult $result = null;

    public function __construct(private readonly ProcessSpec $spec)
    {
        $this->started = self::now();
        $this->nextLook = $this->started + ($spec->watch->everySeconds ?? INF);
        try {
            if ($spec->logPath !== null) {
                $this->log = $this->openLog($spec->logPath);
            }
            if ($spec->stderrLogPath !== null) {
                $this->stderrLog = $this->openLog($spec->stderrLogPath);
            }
            if ($this->log !== null && $this->stderrLog !== null) {
                $stdout = fstat($this->log);
                $stderr = fstat($this->stderrLog);
                if ($stdout === false || $stderr === false || ($stdout['dev'] === $stderr['dev'] && $stdout['ino'] === $stderr['ino'])) {
                    throw new RuntimeException('Separate process logs must refer to different files.');
                }
            }
            if (!$spec->appendLog) {
                foreach ([$this->log, $this->stderrLog] as $log) {
                    if ($log !== null && !ftruncate($log, 0)) {
                        throw new RuntimeException('Cannot truncate private process log.');
                    }
                }
            }
        } catch (\Throwable $error) {
            $this->closeLog();
            throw $error;
        }
        $descriptors = $spec->passthrough
            ? [0 => STDIN, 1 => STDOUT, 2 => STDERR]
            : [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $argv = $spec->argv;
        if ($spec->processGroup) {
            $argv = ['setsid', 'bash', dirname(__DIR__, 2) . '/resources/process-group.sh', ...$argv];
            $descriptors[3] = ['pipe', 'w'];
            $descriptors[4] = ['pipe', 'r'];
        }
        $descriptors += $spec->descriptors;
        // Swoole's signalfd blocks these signals in the parent. exec preserves
        // that mask, so reset and unblock them before invoking the child.
        $argv = ['env', '--default-signal=INT,TERM', '--', ...$argv];
        $process = proc_open($argv, $descriptors, $pipes, $spec->cwd, $spec->environment, ['bypass_shell' => true]);
        if ($process === false) {
            $this->closeLog();
            throw new RuntimeException('Cannot start process: ' . $spec->argv[0]);
        }
        $this->process = $process;
        $this->startedProcess = true;
        $this->pipes = $pipes;
        $this->pid = proc_get_status($process)['pid'];
        foreach ($this->pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        if ($spec->processGroup) {
            try {
                $this->verifyGroup();
            } catch (\Throwable $error) {
                $this->cancel();
                $this->dispose();
                throw $error;
            }
        }
    }

    /** @internal */
    public function ignoresCancellation(): bool
    {
        return $this->spec->ignoreCancellation;
    }

    public function cancel(int $signal = 15): void
    {
        if ($this->result !== null || $this->stopping !== null) {
            return;
        }
        $this->cancelled = true;
        $this->requestedSignal = $signal;
        $this->stop($signal);
    }

    /** @internal Calls the watch when it is due. An error in it concerns the looking, and the process goes on. */
    public function look(): void
    {
        $now = self::now();
        if ($this->spec->watch === null || $now < $this->nextLook || $this->stopping !== null) {
            return;
        }
        // Counted from the end of the look, so that a slow one is not followed by another at once.
        $this->nextLook = INF;
        try {
            ($this->spec->watch->look)($now - $this->started);
        } catch (\Throwable) {
        } finally {
            $this->nextLook = self::now() + $this->spec->watch->everySeconds;
        }
    }

    /** @internal Serviced by the owning runner's local reactor. */
    public function pump(): void
    {
        if ($this->result !== null) {
            return;
        }
        $now = self::now();
        $this->drain(1);
        $this->drain(2);
        if (isset($this->pipes[0])) {
            $input = $this->spec->stdin ?? '';
            if ($this->inputOffset < strlen($input)) {
                $written = @fwrite($this->pipes[0], substr($input, $this->inputOffset, 65_536));
                if ($written === false) {
                    $this->closePipe(0);
                } else {
                    $this->inputOffset += $written;
                }
            }
            if ($this->inputOffset >= strlen($input)) {
                $this->closePipe(0);
            }
        }
        if ($this->exited === null) {
            if ($this->group !== null) {
                // Leave the leader waitable until the final group signal. Its PID
                // cannot be recycled into an unrelated group while it is a zombie.
                $stat = file_get_contents('/proc/' . $this->pid . '/stat');
                $ended = $stat !== false && self::finished(self::statFields($stat));
            } else {
                $status = proc_get_status($this->process);
                $ended = !$status['running'];
                if ($ended) {
                    $this->cacheStatus($status);
                }
            }
            if ($ended) {
                $this->exited = $now;
                $this->closePipe(0);
                if ($this->group !== null && $this->stopping === null) {
                    $this->stop(15);
                }
            }
        }
        if ($this->exited === null && $this->stopping === null && $this->spec->timeout !== null && $now - $this->started >= $this->spec->timeout) {
            $this->timedOut = true;
            $this->stop(15);
        }
        if ($this->stopping !== null && !$this->killed) {
            $killAt = $this->stopping + $this->spec->terminationGrace;
            if ($this->exited !== null) {
                $killAt = min($killAt, $this->exited + self::DESCENDANT_GRACE);
            }
            if ($now >= $killAt) {
                $this->sendSignal(9);
                $this->killed = true;
            }
        }
        if ($this->exited !== null) {
            $drained = !isset($this->pipes[1]) && !isset($this->pipes[2]);
            $settled = $drained && ($this->group === null || $this->killed || !$this->groupHasLiveMember());
            if ($settled || $now - $this->exited >= self::PIPE_DRAIN_GRACE + min(self::DESCENDANT_GRACE, $this->spec->terminationGrace)) {
                if ($this->group !== null) {
                    if (!$this->killed) {
                        $this->sendSignal(9);
                        $this->killed = true;
                    }
                    // waitpid cannot reap the leader yet, and PHP reports such a status as exit code -1.
                    $status = proc_get_status($this->process);
                    if ($status['running']) {
                        return;
                    }
                    $this->cacheStatus($status);
                }
                $this->finish();
            }
        }
    }

    /** @internal */
    public function result(): ?ProcessResult
    {
        return $this->result;
    }

    private function verifyGroup(): void
    {
        $identity = '';
        $deadline = self::now() + self::GROUP_LAUNCH_SECONDS;
        while (!str_contains($identity, "\n") && self::now() < $deadline) {
            $chunk = fread($this->pipes[3], 64);
            if ($chunk !== false) {
                $identity .= $chunk;
            }
            if (feof($this->pipes[3])) {
                break;
            }
            usleep(1000);
        }
        $this->closePipe(3);
        $stat = @file_get_contents('/proc/' . $this->pid . '/stat');
        // Fields after comm are state, parent PID, process group and session.
        $fields = $stat === false ? [] : explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
        if (trim($identity) !== (string) $this->pid || ($fields[2] ?? '') !== (string) $this->pid || ($fields[3] ?? '') !== (string) $this->pid) {
            throw new RuntimeException('Process-group launcher did not establish an owned session.');
        }
        $this->group = $this->pid;
        if (fwrite($this->pipes[4], "owned\n") !== 6) {
            throw new RuntimeException('Cannot acknowledge owned process group.');
        }
        $this->closePipe(4);
    }

    private function stop(int $signal): void
    {
        $this->stopping = self::now();
        $this->sendSignal($signal);
        $this->closePipe(0);
    }

    private function sendSignal(int $signal): void
    {
        if ($this->group === null && $this->exited !== null) {
            return;
        }
        // A group can disappear between observing its leader and escalation.
        // Consume only this call's warning; other failures remain actionable.
        $warning = '';
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $sent = Process::kill($this->group === null ? $this->pid : -$this->group, $signal);
        } finally {
            restore_error_handler();
        }
        if (!$sent && !str_contains($warning, 'No such process[3]')) {
            throw new RuntimeException('Cannot signal owned process: ' . $warning);
        }
    }

    private function groupHasLiveMember(): bool
    {
        // Without procfs, as on macOS, group membership cannot be read, and the
        // descendant grace applies as before.
        $stats = is_dir('/proc/self') ? glob('/proc/[0-9]*/stat', GLOB_NOSORT) : false;
        if ($stats === false) {
            return true;
        }
        $group = (string) $this->group;
        // Processes exit between listing and reading. An installed error handler still
        // sees @-suppressed warnings, and one that throws would escape the timer callback
        // that pumps this process.
        set_error_handler(static fn(): bool => true);
        try {
            foreach ($stats as $path) {
                $stat = file_get_contents($path);
                if ($stat === false) {
                    continue;
                }
                // The third field after comm is the process group.
                $fields = self::statFields($stat);
                if (($fields[2] ?? '') === $group && !self::finished($fields)) {
                    return true;
                }
            }
        } finally {
            restore_error_handler();
        }
        return false;
    }

    /** @return list<string> the fields of a /proc/<pid>/stat line after comm, starting with the state */
    private static function statFields(string $stat): array
    {
        return explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
    }

    /**
     * A thread-group leader is in state Z from the moment its own thread exits, but waitpid
     * reaps it only once the group's other threads are gone. num_threads, the eighteenth
     * field after comm, still counts those threads.
     *
     * @param list<string> $fields
     */
    private static function finished(array $fields): bool
    {
        return ($fields[0] ?? '') === 'Z' && (int) ($fields[17] ?? 1) <= 1;
    }

    private function drain(int $descriptor): void
    {
        if (!isset($this->pipes[$descriptor])) {
            return;
        }
        $chunk = stream_get_contents($this->pipes[$descriptor], self::MAX_BYTES_PER_DRAIN);
        if ($chunk !== false && $chunk !== '') {
            $log = $descriptor === 2 && $this->stderrLog !== null ? $this->stderrLog : $this->log;
            if ($log === null && $this->spec->logPath === null && ($descriptor === 1 || $this->spec->stderrLogPath === null)) {
                if ($descriptor === 1) {
                    $this->stdout .= $chunk;
                } else {
                    $this->stderr .= $chunk;
                }
            }
            if ($log !== null) {
                $remaining = $chunk;
                while ($remaining !== '') {
                    $written = fwrite($log, $remaining);
                    if ($written === false || $written === 0) {
                        $this->closeLog();
                        throw new RuntimeException('Cannot write process log.');
                    }
                    $remaining = substr($remaining, $written);
                }
            }
        }
        if (feof($this->pipes[$descriptor])) {
            $this->closePipe($descriptor);
        }
    }

    /** @param array{exitcode: int, signaled: bool, termsig: int, ...} $status */
    private function cacheStatus(array $status): void
    {
        $this->exitCode = $status['exitcode'];
        $this->signal = $status['signaled'] ? $status['termsig'] : null;
    }

    private function finish(): void
    {
        foreach (array_keys($this->pipes) as $descriptor) {
            $this->closePipe($descriptor);
        }
        $closedCode = proc_close($this->process);
        $this->closeLog();
        $this->result = new ProcessResult(
            exitCode: $this->signal !== null ? 128 + $this->signal : ($this->exitCode ?? $closedCode),
            signal: $this->signal,
            timedOut: $this->timedOut,
            cancelled: $this->cancelled,
            stdout: $this->stdout,
            stderr: $this->stderr,
            duration: self::now() - $this->started,
            requestedSignal: $this->requestedSignal,
        );
    }

    private function closePipe(int $descriptor): void
    {
        if (isset($this->pipes[$descriptor])) {
            fclose($this->pipes[$descriptor]);
            unset($this->pipes[$descriptor]);
        }
    }

    /** @return resource */
    private function openLog(string $path)
    {
        PrivateDirectory::ensure(dirname($path));
        PrivateDirectory::assertNoSymlinks($path);
        $mask = umask(0077);
        try {
            $log = fopen($path, $this->spec->appendLog ? 'a+b' : 'c+b');
        } finally {
            umask($mask);
        }
        if ($log === false) {
            throw new RuntimeException('Cannot open process log: ' . $path);
        }
        $opened = fstat($log);
        $named = lstat($path);
        $owner = stat('/proc/self');
        if ($opened === false || $named === false || $owner === false
            || $opened['ino'] !== $named['ino'] || $opened['dev'] !== $named['dev']
            || ($opened['mode'] & 0170000) !== 0100000 || $opened['uid'] !== $owner['uid']
        ) {
            fclose($log);
            throw new RuntimeException('Process log must be an owned regular file: ' . $path);
        }
        if (!chmod($path, 0600)) {
            fclose($log);
            throw new RuntimeException('Cannot prepare private process log: ' . $path);
        }
        return $log;
    }

    private function closeLog(): void
    {
        foreach ([$this->log, $this->stderrLog] as $log) {
            if (is_resource($log)) {
                fclose($log);
            }
        }
        $this->log = null;
        $this->stderrLog = null;
    }

    /** @internal Release a child when its owner's wait fails. */
    public function dispose(): void
    {
        $this->cancel();
        $this->closeLog();
        $deadline = self::now() + max(1, $this->spec->terminationGrace + self::PIPE_DRAIN_GRACE + 0.25);
        while ($this->result === null && self::now() < $deadline) {
            $this->pump();
            usleep(1000);
        }
    }

    public function __destruct()
    {
        if ($this->startedProcess && $this->result === null) {
            $this->cancel();
            $this->dispose();
        }
        $this->closeLog();
    }

    private static function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
