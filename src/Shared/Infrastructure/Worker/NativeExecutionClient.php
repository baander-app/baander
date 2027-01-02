<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Swoole\Async;
use App\Shared\Application\DTO\DeploymentProfile;
use Baander\Core\EnvironmentVariable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class NativeExecutionClient implements NativeExecutionClientInterface
{
    /**
     * How long a request waits for its reply on one connection. The daemon and its clients can stand
     * still for seconds with the host, and a request that is given up leaves a command in doubt.
     */
    public const float ANSWER_SECONDS = 10.0;
    /** A longer gap between two looks at the connection is a pause of this process, which the peer had no part in. */
    private const float PAUSE_SECONDS = 0.5;
    /** What all pauses together can add to one request. A process that keeps standing still must not wait for ever. */
    private const float PAUSES_SECONDS = 30.0;

    /** @var array<string, true> the commands of this process that were submitted and not released, by client, generation and attempt */
    private static array $open = [];

    private int $nextAttempt = 0;

    public function __construct(
        private readonly string $socketPath,
        private readonly string $namespace,
        private readonly string $bootId,
        private readonly int $leaseEpoch,
        private readonly string $clientId,
        private readonly int $clientGeneration,
        private readonly DeploymentProfile $deploymentProfile,
        private readonly ?int $niceness = null,
        private readonly float $answerSeconds = self::ANSWER_SECONDS,
        private readonly float $pausesSeconds = self::PAUSES_SECONDS,
    ) {
        if ($namespace === '' || preg_match('/^[a-f0-9]{32}$/D', $bootId) !== 1
            || $leaseEpoch < 1 || preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $clientId) !== 1 || $clientGeneration < 1
        ) {
            throw new \InvalidArgumentException('Invalid native execution session.');
        }
    }

    /** @param ?int $niceness the priority this client's commands run at, or null for the daemon's own */
    public static function fromEnvironment(string $clientId, int $generation = 1, ?int $niceness = null): self
    {
        return new self(
            getenv(EnvironmentVariable::BAANDER_NATIVE_SOCKET) ?: '',
            getenv(EnvironmentVariable::BAANDER_WORKER_NAMESPACE) ?: '',
            getenv(EnvironmentVariable::BAANDER_WORKER_BOOT_ID) ?: '',
            (int) getenv(EnvironmentVariable::BAANDER_WORKER_LEASE_EPOCH),
            $clientId,
            $generation,
            DeploymentProfile::fromEnvironment(),
            $niceness,
        );
    }

    /**
     * Whether the daemon can still run a command of this process. Without one, this process can end
     * at any time and leaves nothing behind.
     */
    public static function hasOpenCommands(): bool
    {
        return self::$open !== [];
    }

    /** @return array<string, mixed> */
    public function handshake(): array
    {
        return $this->request('handshake');
    }

    /** @param list<string> $argv */
    public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
    {
        $attempt ??= $this->nextAttempt + 1;
        $this->nextAttempt = max($this->nextAttempt, $attempt);
        $submission = ['argv' => $argv, 'timeout' => $executionTimeoutSeconds, 'attempt' => $attempt];
        self::$open[$this->command($attempt)] = true;
        try {
            $reply = $this->request('submit', $this->niceness === null ? $submission : [...$submission, 'niceness' => $this->niceness]);
        } catch (NativeExecutionException $error) {
            if (!$error->uncertain) {
                unset(self::$open[$this->command($attempt)]);
            }
            throw $error;
        }
        if (!is_string($reply['token'] ?? null)) {
            throw new NativeExecutionException('Native submission returned no handle.');
        }

        return new NativeExecutionHandle($reply['token'], $attempt);
    }

    /** @return array<string, mixed> */
    public function inspect(NativeExecutionHandle $handle): array
    {
        return $this->request('inspect', ['token' => $handle->token, 'attempt' => $handle->attempt]);
    }

    /** @return array<string, mixed> */
    public function signal(NativeExecutionHandle $handle, string $signal): array
    {
        return $this->request('signal', ['token' => $handle->token, 'attempt' => $handle->attempt, 'signal' => $signal]);
    }

    public function release(NativeExecutionHandle $handle): bool
    {
        $released = ($this->request('release', ['token' => $handle->token, 'attempt' => $handle->attempt])['released'] ?? false) === true;
        if ($released) {
            unset(self::$open[$this->command($handle->attempt)]);
        }

        return $released;
    }

    private function command(int $attempt): string
    {
        return $this->clientId . ':' . $this->clientGeneration . ':' . $attempt;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function request(string $operation, array $payload = []): array
    {
        $correlation = bin2hex(random_bytes(16));
        $identity = ['namespace' => $this->namespace, 'bootId' => $this->bootId, 'epoch' => $this->leaseEpoch,
            'clientId' => $this->clientId, 'generation' => $this->clientGeneration,
            'deploymentProfile' => $this->deploymentProfile->toJson(), 'limits' => NativeExecutionProtocol::limits($this->deploymentProfile)];
        $frame = NativeExecutionProtocol::encode(['id' => $correlation, ...$identity, 'operation' => $operation, ...$payload], NativeExecutionProtocol::REQUEST_BYTES);
        $looked = self::now();
        $deadline = $looked + $this->answerSeconds;
        $latest = $deadline + $this->pausesSeconds;
        $socket = @stream_socket_client('unix://' . $this->socketPath, $errno, $error, 0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if ($socket === false) {
            throw new NativeExecutionException('Native execution socket is unavailable.', unanswered: true);
        }
        stream_set_blocking($socket, false);
        $written = 0;
        $received = '';
        try {
            while (true) {
                $now = self::now();
                $deadline = min($latest, $deadline + ($now - $looked > self::PAUSE_SECONDS ? $now - $looked : 0.0));
                $looked = $now;
                if ($now >= $deadline) {
                    throw new NativeExecutionException('Native execution RPC deadline exceeded.', unanswered: true);
                }
                if ($written < strlen($frame)) {
                    $count = @fwrite($socket, substr($frame, $written));
                    if ($count === false) {
                        throw new NativeExecutionException('Native execution request write failed.', unanswered: true);
                    }
                    $written += $count;
                }
                $chunk = @fread($socket, 65_536);
                if ($chunk === false) {
                    throw new NativeExecutionException('Native execution reply read failed.', unanswered: true);
                }
                $received .= $chunk;
                if (strlen($received) > NativeExecutionProtocol::RESPONSE_BYTES) {
                    throw new NativeExecutionException('Native execution reply exceeds its byte limit.');
                }
                if (str_contains($received, "\n")) {
                    $reply = NativeExecutionProtocol::decode($received, NativeExecutionProtocol::RESPONSE_BYTES);
                    if (($reply['id'] ?? null) !== $correlation || ($reply['namespace'] ?? null) !== $this->namespace
                        || ($reply['bootId'] ?? null) !== $this->bootId || ($reply['epoch'] ?? null) !== $this->leaseEpoch
                        || ($reply['deploymentProfile'] ?? null) !== $this->deploymentProfile->toJson()
                        || ($reply['limits'] ?? null) !== NativeExecutionProtocol::limits($this->deploymentProfile)
                    ) {
                        throw new NativeExecutionException('Native execution reply identity mismatch.');
                    }
                    if (($reply['ok'] ?? null) !== true) {
                        throw new NativeExecutionException(is_string($reply['error'] ?? null) ? $reply['error'] : 'Native execution request rejected.', ($reply['uncertain'] ?? true) !== false);
                    }
                    foreach (['stdout', 'stderr'] as $field) {
                        if (isset($reply[$field . '64'])) {
                            $encoded = $reply[$field . '64'];
                            $decoded = is_string($encoded) ? base64_decode($encoded, true) : false;
                            if ($decoded === false || strlen($decoded) > NativeExecutionProtocol::OUTPUT_BYTES) {
                                throw new NativeExecutionException('Native output encoding is invalid.');
                            }
                            $reply[$field] = $decoded;
                            unset($reply[$field . '64']);
                        }
                    }

                    return $reply;
                }
                if (feof($socket)) {
                    throw new NativeExecutionException('Native execution peer closed without a reply.', unanswered: true);
                }
                Async::sleep(0.001);
            }
        } finally {
            fclose($socket);
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
