<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use App\Shared\Application\PublicDiagnosticText;
use App\Shared\Application\Port\ServerControlException;
use App\Shared\Application\Port\ServerControlPortInterface;
use App\Shared\Application\Port\ServerControlResult;
use App\Shared\Application\Port\ServerDiagnosticsInterface;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Infrastructure\Swoole\Control\Operation\DebugCoroutinesOperation;
use App\Shared\Infrastructure\Swoole\Control\Operation\DebugSpansClearOperation;
use App\Shared\Infrastructure\Swoole\Control\Operation\DebugSpansOperation;
use App\Shared\Infrastructure\Swoole\Control\Operation\DebugStatsOperation;
use App\Shared\Infrastructure\Swoole\Control\Operation\DebugWorkersOperation;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Redis;
use Throwable;

/**
 * Reads the server diagnostics through the control channel. The Redis and database
 * figures live outside the workers, so they are read once, here.
 *
 * @phpstan-import-type PerWorker from ServerDiagnosticsInterface
 */
final readonly class ServerDiagnostics implements ServerDiagnosticsInterface
{
    private const float MEGABYTE = 1_048_576;

    public function __construct(
        private ServerControlPortInterface $serverControl,
        private RedisClientFactory $redisClientFactory,
        private Connection $connection,
    ) {
    }

    public function stats(): array
    {
        return $this->perWorker($this->serverControl->execute(DebugStatsOperation::NAME)) + [
            'redis' => $this->redis(),
            'database' => $this->database(),
        ];
    }

    public function coroutines(): array
    {
        return $this->perWorker($this->serverControl->execute(DebugCoroutinesOperation::NAME));
    }

    public function workers(): array
    {
        $workers = $this->single($this->serverControl->execute(DebugWorkersOperation::NAME));

        return is_array($workers) ? $workers : [];
    }

    public function spans(int $limit): array
    {
        $limit = max(0, min($limit, self::MAX_SPANS));
        $spans = $this->single($this->serverControl->execute(DebugSpansOperation::NAME, ['limit' => $limit]));

        /** @var list<array<string, mixed>> */
        return is_array($spans) ? array_values(PublicDiagnosticText::details($spans)) : [];
    }

    public function clearSpans(): void
    {
        $this->single($this->serverControl->execute(DebugSpansClearOperation::NAME));
    }

    /** @return PerWorker */
    private function perWorker(ServerControlResult $result): array
    {
        $workers = [];
        foreach ($result->results as $workerId => $data) {
            $workers[] = ['worker_id' => $workerId] + (is_array($data) ? $data : []);
        }
        $errors = [];
        foreach ($result->errors as $workerId => $error) {
            $errors[] = ['worker_id' => $workerId, 'error' => PublicDiagnosticText::redact($error)];
        }

        return ['workers' => $workers, 'missing_workers' => $result->missingWorkers, 'worker_errors' => $errors];
    }

    /** The answer of a server-wide operation, which a single worker gives. */
    private function single(ServerControlResult $result): mixed
    {
        foreach ($result->errors as $workerId => $error) {
            throw new ServerControlException(sprintf('worker %d: %s', $workerId, $error));
        }

        return $result->results === [] ? null : $result->results[array_key_first($result->results)];
    }

    /** @return array<string, mixed> */
    private function redis(): array
    {
        try {
            return $this->redisClientFactory->borrow(static function (Redis $redis): array {
                // Only the sections read below; INFO with several sections needs Redis 7.
                $info = $redis->info('clients', 'memory');
                // phpredis answers a bare PING with true; older versions return "+PONG".
                $pong = $redis->ping();

                return [
                    'connected' => true,
                    'ping' => $pong === true || $pong === '+PONG' || $pong === 'PONG',
                    'db_size' => $redis->dbSize(),
                    'connected_clients' => (int) ($info['connected_clients'] ?? 0),
                    'used_memory' => round(((int) ($info['used_memory'] ?? 0)) / self::MEGABYTE, 2),
                    'maxmemory' => round(((int) ($info['maxmemory'] ?? 0)) / self::MEGABYTE, 2),
                ];
            });
        } catch (Throwable $exception) {
            return self::disconnected($exception);
        }
    }

    /** @return array<string, mixed> */
    private function database(): array
    {
        try {
            return $this->connection->transactional(static function (Connection $connection): array {
                // PostgreSQL I/O does not yield, so this read is bounded like a Redis read.
                $connection->executeStatement("SET LOCAL statement_timeout = '1s'");
                [$counters] = $connection->fetchAllAssociative(<<<'SQL'
                    SELECT deadlocks, xact_commit + xact_rollback AS transactions, stats_reset
                    FROM pg_stat_database
                    WHERE datname = current_database()
                    SQL);

                return [
                    'connected' => true,
                    'deadlocks' => (int) $counters['deadlocks'],
                    'transactions' => (int) $counters['transactions'],
                    'stats_reset' => $counters['stats_reset'] === null ? null : new DateTimeImmutable($counters['stats_reset'])->format(DateTimeInterface::ATOM),
                ];
            });
        } catch (Throwable $exception) {
            return self::disconnected($exception);
        }
    }

    /** @return array{connected: false, error: string} */
    private static function disconnected(Throwable $exception): array
    {
        return ['connected' => false, 'error' => PublicDiagnosticText::redact($exception->getMessage())];
    }
}
