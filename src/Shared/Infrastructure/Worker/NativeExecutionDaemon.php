<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Fresh execution-container CLI process; all native process ownership stays here. */
#[Exclude]
final class NativeExecutionDaemon
{
    /**
     * Commands yield CPU to the unit's supervisor, lease helper, consumers and this daemon; a
     * background command asks for NativeMediaCommand::BACKGROUND_NICENESS instead.
     */
    public const int COMMAND_NICENESS = 10;

    /** @var array<string, NativeExecutionAttempt> */
    private array $attempts = [];
    /** @var array<string, array{generation:int, highest:int}> */
    private array $clients = [];
    private bool $stopping = false;
    private bool $poisoned = false;
    /** @var array<string, int> */
    private readonly array $clientCommandCaps;

    public function __construct(private readonly string $namespace, private readonly string $bootId, private readonly int $epoch, private readonly DeploymentProfile $deploymentProfile)
    {
        if ($namespace === '' || preg_match('/^[a-f0-9]{32}$/D', $bootId) !== 1 || $epoch < 1) {
            throw new \InvalidArgumentException('Invalid native launcher identity.');
        }
        $this->clientCommandCaps = $deploymentProfile->nativeClientCommandCaps();
    }

    public function run(string $socketPath): int
    {
        $directory = dirname($socketPath);
        if (strlen($socketPath) > 107 || $socketPath === '') {
            throw new \RuntimeException('Invalid native launcher socket path.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true)) {
            clearstatcache(true, $directory);
            if (!is_dir($directory)) {
                throw new \RuntimeException('Native launcher socket directory could not be created.');
            }
        }
        if (is_link($directory) || fileowner($directory) !== posix_geteuid() || (fileperms($directory) & 0777) !== 0700
            || file_exists($socketPath) || is_link($socketPath)
        ) {
            throw new \RuntimeException('Native launcher requires a fresh socket in an owned private directory.');
        }
        // Clients connect as soon as they see the socket, and between bind() and listen() it refuses them.
        $unannounced = $directory . '/starting';
        $server = @stream_socket_server('unix://' . $unannounced, $errno, $error);
        if ($server === false) {
            throw new \RuntimeException('Native launcher could not bind its socket.');
        }
        if (!chmod($unannounced, 0600) || !rename($unannounced, $socketPath)) {
            fclose($server);
            @unlink($unannounced);
            throw new \RuntimeException('Native launcher could not restrict and announce its socket.');
        }
        stream_set_blocking($server, false);
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function (): void { $this->stopping = true; });
        pcntl_signal(SIGINT, function (): void { $this->stopping = true; });
        /** @var array<int, array{socket:resource, input:string, output:?string, written:int, deadline:float}> $peers */
        $peers = [];
        $peerLimit = $this->deploymentProfile->nativePeerLimit();
        BootstrapMemory::release();
        try {
            while (!$this->stopping && !$this->poisoned) {
                $this->tick();
                if ($this->stopping || $this->poisoned) {
                    break;
                }
                // At the cap further peers wait in the listen backlog; closing them would read as an uncertain failure.
                while (count($peers) < $peerLimit && ($peer = @stream_socket_accept($server, 0)) !== false) {
                    stream_set_blocking($peer, false);
                    $peers[(int) $peer] = ['socket' => $peer, 'input' => '', 'output' => null, 'written' => 0, 'deadline' => self::now() + 1];
                }
                foreach ($peers as $key => &$connection) {
                    // Its time can pass while this process stands still, so what it sent is read all the same.
                    $expired = self::now() >= $connection['deadline'];
                    $close = false;
                    if ($connection['output'] === null) {
                        $chunk = @fread($connection['socket'], 16_384);
                        if ($chunk === false || ($chunk === '' && feof($connection['socket']))) {
                            $close = true;
                        } else {
                            $connection['input'] .= $chunk;
                            if (strlen($connection['input']) > NativeExecutionProtocol::REQUEST_BYTES) {
                                $close = true;
                            } elseif (str_contains($connection['input'], "\n")) {
                                $connection['output'] = $this->reply($connection['input']);
                                $connection['deadline'] = self::now() + 1;
                                $expired = false;
                            }
                        }
                    }
                    if (!$close && $connection['output'] !== null) {
                        $sent = @fwrite($connection['socket'], substr($connection['output'], $connection['written'], 65_536));
                        if ($sent === false) {
                            $close = true;
                        } else {
                            $connection['written'] += $sent;
                            $close = $connection['written'] === strlen($connection['output']);
                        }
                    }
                    if ($close || $expired) {
                        fclose($connection['socket']);
                        unset($peers[$key]);
                    }
                }
                unset($connection);
                // Command output streams at the millisecond cadence; an idle daemon blocks on its
                // sockets instead, waking on a peer, a readable or writable connection, or the
                // nearest peer deadline. A delivered stop signal interrupts the select.
                $busy = false;
                foreach ($this->attempts as $attempt) {
                    if ($attempt->state === 'running') {
                        $busy = true;
                        break;
                    }
                }
                if ($busy) {
                    usleep(1_000);
                    continue;
                }
                $read = [$server];
                $write = [];
                foreach ($peers as $connection) {
                    if ($connection['output'] === null) {
                        $read[] = $connection['socket'];
                    } elseif ($connection['written'] < strlen($connection['output'])) {
                        $write[] = $connection['socket'];
                    }
                }
                $timeout = 0.5;
                foreach ($peers as $connection) {
                    $remaining = $connection['deadline'] - self::now();
                    if ($remaining < $timeout) {
                        $timeout = max(0.0, $remaining);
                    }
                }
                $ignored = null;
                @stream_select($read, $write, $ignored, (int) $timeout, (int) (($timeout - (int) $timeout) * 1e6));
            }
        } finally {
            fclose($server);
            foreach ($peers as $connection) {
                fclose($connection['socket']);
            }
            $this->drain();
            @unlink($socketPath);
        }

        return $this->poisoned ? 1 : 0;
    }

    private function reply(string $frame): string
    {
        $id = null;
        try {
            $request = NativeExecutionProtocol::decode($frame, NativeExecutionProtocol::REQUEST_BYTES);
            $id = $request['id'] ?? null;
            if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
                throw new NativeExecutionException('Invalid native request correlation.', false);
            }
            $session = $this->session($request);
            $result = $this->operate($request, $session);
            $reply = ['ok' => true, ...$result];
        } catch (NativeExecutionException $error) {
            $reply = ['ok' => false, 'error' => $error->getMessage(), 'uncertain' => $error->uncertain];
        } catch (\Throwable) {
            $reply = ['ok' => false, 'error' => 'Native launcher failed to process request.', 'uncertain' => true];
            $this->poisoned = true;
        }

        foreach (['stdout', 'stderr'] as $field) {
            if (isset($reply[$field]) && is_string($reply[$field])) {
                $reply[$field . '64'] = base64_encode($reply[$field]);
                unset($reply[$field]);
            }
        }

        return NativeExecutionProtocol::encode(['id' => $id, 'namespace' => $this->namespace, 'bootId' => $this->bootId,
            'epoch' => $this->epoch, 'deploymentProfile' => $this->deploymentProfile->toJson(),
            'limits' => NativeExecutionProtocol::limits($this->deploymentProfile), ...$reply], NativeExecutionProtocol::RESPONSE_BYTES);
    }

    /** @param array<string, mixed> $request */
    private function session(array $request): string
    {
        if (($request['namespace'] ?? null) !== $this->namespace || ($request['bootId'] ?? null) !== $this->bootId
            || ($request['epoch'] ?? null) !== $this->epoch
            || ($request['deploymentProfile'] ?? null) !== $this->deploymentProfile->toJson()
            || ($request['limits'] ?? null) !== NativeExecutionProtocol::limits($this->deploymentProfile)
        ) {
            throw new NativeExecutionException('Native request authority mismatch.');
        }
        $client = $request['clientId'] ?? null;
        $generation = $request['generation'] ?? null;
        if (!is_string($client) || preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $client) !== 1 || !is_int($generation) || $generation < 1) {
            throw new NativeExecutionException('Invalid native client identity.', false);
        }
        if (!isset($this->clientCommandCaps[$client])) {
            throw new NativeExecutionException('Native client is not admitted by the deployment profile.', false);
        }
        $previous = $this->clients[$client] ?? null;
        if ($previous !== null && $generation < $previous['generation']) {
            throw new NativeExecutionException('Stale native client generation.');
        }
        if ($previous !== null && $generation > $previous['generation']) {
            foreach ($this->attempts as $attempt) {
                if ($attempt->session === $client . ':' . $previous['generation'] && $attempt->state === 'running') {
                    $this->poisoned = true;
                    throw new NativeExecutionException('A client generation changed with native work still owned.');
                }
            }
            foreach ($this->attempts as $token => $attempt) {
                if ($attempt->session === $client . ':' . $previous['generation']) {
                    unset($this->attempts[$token]);
                }
            }
        }
        if ($previous === null || $previous['generation'] !== $generation) {
            $this->clients[$client] = ['generation' => $generation, 'highest' => 0];
        }

        return $client . ':' . $generation;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function operate(array $request, string $session): array
    {
        $operation = $request['operation'] ?? null;
        $allowed = ['id', 'namespace', 'bootId', 'epoch', 'clientId', 'generation', 'operation', 'deploymentProfile', 'limits'];
        $allowed = match ($operation) {
            'submit' => [...$allowed, 'argv', 'timeout', 'attempt', 'niceness'],
            'inspect', 'release' => [...$allowed, 'token', 'attempt'],
            'signal' => [...$allowed, 'token', 'attempt', 'signal'],
            'handshake' => $allowed,
            default => throw new NativeExecutionException('Unsupported native operation.', false),
        };
        if (array_diff(array_keys($request), $allowed) !== []) {
            throw new NativeExecutionException('Unsupported native request fields.', false);
        }
        if ($operation === 'handshake') {
            return ['ready' => !$this->poisoned && !$this->stopping];
        }
        if ($operation === 'submit') {
            return $this->submit($request, $session);
        }
        $token = $request['token'] ?? null;
        $sequence = $request['attempt'] ?? null;
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1 || !is_int($sequence) || $sequence < 1) {
            throw new NativeExecutionException('Invalid native attempt identity.', false);
        }
        $attempt = $this->attempts[$token] ?? null;
        if ($attempt === null || $attempt->session !== $session || $attempt->attempt !== $sequence) {
            return ['state' => 'unknown', 'stdout' => '', 'stderr' => '', 'exitCode' => null, 'error' => 'Unknown native attempt.', 'released' => false];
        }
        if ($operation === 'release') {
            if ($attempt->state !== 'exited') {
                return ['released' => false];
            }
            unset($this->attempts[$token]);

            return ['released' => true];
        }
        if ($operation === 'signal') {
            $signal = match ($request['signal'] ?? null) {
                'pause' => SIGSTOP, 'resume' => SIGCONT, 'stop' => SIGKILL,
                default => throw new NativeExecutionException('Unsupported native signal.', false),
            };
            if ($attempt->state === 'running') {
                if (!posix_kill(-$attempt->pid, $signal)) {
                    // Admission can precede the child's setsid. Keep the captured signal
                    // pending without treating a missing group as successful containment.
                    $attempt->pendingSignal = $signal;
                    $attempt->signalDeadline ??= self::now() + 1;
                    if ($signal === SIGKILL) {
                        @proc_terminate($attempt->process, SIGKILL);
                    }
                } else {
                    $attempt->pendingSignal = null;
                    $attempt->signalDeadline = null;
                }
                if ($signal === SIGKILL) {
                    $attempt->stopDeadline ??= self::now() + 1;
                }
                $attempt->signalled($signal, self::now());
            }
        }
        if ($attempt->state === 'running') {
            self::readCpu($attempt);
        }

        return $attempt->snapshot();
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function submit(array $request, string $session): array
    {
        if ($this->stopping || $this->poisoned) {
            throw new NativeExecutionException('Native launcher has stopped admission.');
        }
        $argv = $request['argv'] ?? null;
        $timeout = $request['timeout'] ?? null;
        $sequence = $request['attempt'] ?? null;
        $client = $request['clientId'];
        if (!is_string($client) || !is_int($sequence) || $sequence < 1) {
            throw new NativeExecutionException('Invalid native submission attempt.', false);
        }
        $existing = null;
        foreach ($this->attempts as $candidate) {
            if ($candidate->session === $session && $candidate->attempt === $sequence) {
                $existing = $candidate;
                break;
            }
        }
        if ($existing === null) {
            if ($sequence <= $this->clients[$client]['highest']) {
                throw new NativeExecutionException('Native attempt was released, rejected or superseded.');
            }
            $this->clients[$client]['highest'] = $sequence;
        }
        if (!is_array($argv) || !array_is_list($argv) || $argv === [] || count($argv) > 512
            || (!is_int($timeout) && !is_float($timeout)) || !is_finite((float) $timeout) || $timeout <= 0 || $timeout > 86400
        ) {
            throw new NativeExecutionException('Invalid native submission.', false);
        }
        foreach ($argv as $argument) {
            if (!is_string($argument) || str_contains($argument, "\0")) {
                throw new NativeExecutionException('Native argv must contain only strings without NUL bytes.', false);
            }
        }
        $argv = NativeMediaCommand::admit($argv);
        $niceness = NativeMediaCommand::niceness($request['niceness'] ?? null);
        $fingerprint = hash('xxh3', json_encode([$argv, (float) $timeout, $niceness], JSON_THROW_ON_ERROR));
        if ($existing !== null) {
            if ($existing->fingerprint !== $fingerprint) {
                throw new NativeExecutionException('A native attempt cannot be reused for a different command.');
            }

            return $existing->snapshot();
        }
        $owned = array_filter($this->attempts, static fn (NativeExecutionAttempt $attempt): bool => $attempt->session === $session && $attempt->state === 'running') |> count(...);
        if ($owned >= $this->clientCommandCaps[$client]) {
            throw new NativeExecutionException('Native client command capacity is exhausted.', false);
        }
        $active = array_filter($this->attempts, static fn (NativeExecutionAttempt $attempt): bool => $attempt->state === 'running') |> count(...);
        if ($active >= $this->deploymentProfile->nativeCommandLimit() || count($this->attempts) >= $this->deploymentProfile->nativeResultLimit()) {
            throw new NativeExecutionException('Native command or result capacity is exhausted.', false);
        }
        $process = @proc_open([...self::launcher($niceness), ...LibraryInputs::hold($argv)], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, NativeMediaCommand::ENVIRONMENT, ['bypass_shell' => true]);
        if ($process === false) {
            $this->poisoned = true;
            throw new NativeExecutionException('Native command launch failed.');
        }
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $status = proc_get_status($process);
        $token = random_bytes(32) |> bin2hex(...);
        $attempt = new NativeExecutionAttempt($token, $session, $sequence, $fingerprint, $status['pid'], $process, $pipes, self::now() + $timeout);
        $this->attempts[$token] = $attempt;

        return $attempt->snapshot();
    }

    private function tick(): void
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt->state !== 'running') {
                continue;
            }
            if ($attempt->pendingSignal !== null) {
                if (posix_kill(-$attempt->pid, $attempt->pendingSignal)) {
                    $attempt->pendingSignal = null;
                    $attempt->signalDeadline = null;
                } elseif ($attempt->signalDeadline !== null && self::now() >= $attempt->signalDeadline) {
                    $this->poisoned = true;
                    $attempt->error = 'Native process group signalling was not proven.';
                }
            }
            foreach ([1, 2] as $index) {
                $chunk = @fread($attempt->pipes[$index], 65_536);
                if ($chunk === false) {
                    $this->poisoned = true;
                    $attempt->error = 'Native output drainage failed.';
                } elseif ($attempt->collect($index, $chunk)) {
                    // Too much output is the command's own failure: stop it as the deadline does.
                    $this->stop($attempt);
                }
            }
            if ($attempt->overdue(self::now()) && $attempt->stopDeadline === null) {
                $attempt->error = 'Native execution deadline exceeded.';
                $this->stop($attempt);
            }
            $reapedBefore = self::reapedChildrenCpu();
            $status = proc_get_status($attempt->process);
            if (!$status['running']) {
                // This status call reaped the command, so the growth of the reaped children's
                // CPU time is exactly what the command and its waited descendants consumed.
                $attempt->cpuSeconds = max($attempt->cpuSeconds, self::reapedChildrenCpu() - $reapedBefore);
                // Drain the remaining bounded pipe buffers before publishing the terminal receipt.
                foreach ([1, 2] as $index) {
                    $tail = stream_get_contents($attempt->pipes[$index], NativeExecutionProtocol::OUTPUT_BYTES + 1);
                    if ($tail === false) {
                        $attempt->error = 'Native output drainage failed.';
                        $this->poisoned = true;
                    } else {
                        $attempt->collect($index, $tail);
                    }
                    fclose($attempt->pipes[$index]);
                }
                $attempt->pipes = [];
                $attempt->exit($status['signaled'] ? 128 + $status['termsig'] : $status['exitcode']);
                proc_close($attempt->process);
                if (posix_kill(-$attempt->pid, 0)) {
                    @posix_kill(-$attempt->pid, SIGKILL);
                    $attempt->error = 'Native descendants remain after command exit.';
                    $this->poisoned = true;
                    $attempt->state = 'unknown';
                } else {
                    $attempt->state = 'exited';
                }
            } elseif ($attempt->stopDeadline !== null && self::now() >= $attempt->stopDeadline) {
                $this->poisoned = true;
            }
        }
    }

    /** A group not reaped by the stop deadline poisons the daemon: its stop outcome is unknown. */
    private function stop(NativeExecutionAttempt $attempt): void
    {
        if ($attempt->stopDeadline === null) {
            @posix_kill(-$attempt->pid, SIGKILL);
            $attempt->stopDeadline = self::now() + 1;
        }
    }

    private function drain(): void
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt->state === 'running') {
                @posix_kill(-$attempt->pid, SIGKILL);
                // Cover the short pre-setsid launch window as well.
                @proc_terminate($attempt->process, SIGKILL);
                $attempt->stopDeadline = self::now() + 1;
            }
        }
        $deadline = self::now() + 1;
        do {
            $this->tick();
            $active = array_filter($this->attempts, static fn (NativeExecutionAttempt $attempt): bool => $attempt->state === 'running');
            if ($active === []) {
                return;
            }
            usleep(1_000);
        } while (self::now() < $deadline);
        $this->poisoned = true;
        // Container containment owns any child the kernel has not made reapable.
    }

    /**
     * The command starts in its own session at the given niceness and with the media work
     * out-of-memory score, so host memory pressure kills it before this daemon. Each launcher
     * step replaces itself with the next one, as do the disc runtime's confine step of a disc
     * command and the step that opens the library files of another one: setsid is not a group
     * leader, so the command keeps the launched PID and leads its own process group.
     *
     * @return list<string>
     */
    public static function launcher(int $niceness = self::COMMAND_NICENESS): array
    {
        return ['/usr/bin/setsid', '/usr/bin/nice', '-n', (string) $niceness,
            '/usr/bin/choom', '-n', (string) OutOfMemoryKillOrder::MEDIA_WORK, '--'];
    }

    /**
     * Reads a running command's CPU time from /proc/<pid>/stat: user and system time of all
     * its threads plus that of descendants it has waited for. The launched PID is the command
     * itself because every launcher step executes the next one in place.
     */
    private static function readCpu(NativeExecutionAttempt $attempt): void
    {
        $stat = @file_get_contents('/proc/' . $attempt->pid . '/stat');
        $close = $stat === false ? false : strrpos($stat, ')');
        if ($stat === false || $close === false) {
            return;
        }
        // Fields after the command name start at the state (field 3), so utime, stime, cutime
        // and cstime (fields 14 to 17) sit at offsets 11 to 14.
        $fields = explode(' ', substr($stat, $close + 2) |> trim(...));
        if (count($fields) < 15) {
            return;
        }
        [$userTicks, $systemTicks, $childUserTicks, $childSystemTicks] = array_map(intval(...), array_slice($fields, 11, 4));
        $ticks = $userTicks + $systemTicks + $childUserTicks + $childSystemTicks;
        $attempt->cpuSeconds = max($attempt->cpuSeconds, $ticks / self::clockTicks());
    }

    private static function clockTicks(): int
    {
        static $ticks = null;
        if ($ticks === null) {
            $configured = posix_sysconf(POSIX_SC_CLK_TCK);
            $ticks = $configured > 0 ? $configured : 100;
        }

        return $ticks;
    }

    private static function reapedChildrenCpu(): float
    {
        $usage = getrusage(1);
        if ($usage === false) {
            return 0.0;
        }

        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1_000_000;
    }

    private static function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
