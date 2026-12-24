<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use App\Shared\Infrastructure\Redis\RedisClientFactory;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * The durable consumers' heartbeats, kept in Redis so the web container can read them.
 *
 * Redis is the worker's own transport: with Redis down the worker cannot work either,
 * so an unreachable Redis makes this check not available and leaves the alert to the
 * Redis check. The hash has no expiry; an entry's age alone tells a live consumer from
 * a dead one.
 *
 * Each worker slot owns one field, which its replacement and the slot's next boot
 * overwrite. A boot with fewer slots leaves its predecessor's other fields behind, so
 * only the boot that reported last is judged.
 */
final readonly class MessengerWorkerHealth
{
    public const string COMPONENT = 'messenger';
    public const string KEY = 'baander:messenger:consumer_heartbeats';
    /** The field of a consumer started without the worker supervisor. */
    public const string STANDALONE = 'standalone';
    private const array PHASES = ['starting', 'idle', 'busy', 'stopped'];
    private const int IDLE_WINDOW_SECONDS = 45;
    /** Three of the consumer's 30-second keepalive intervals, which refresh a busy heartbeat. */
    private const int BUSY_WINDOW_SECONDS = 90;

    public function __construct(
        private RedisClientFactory $redis,
        private ClockInterface $clock,
        private WorkerHeartbeatSightingInterface $sighting,
    ) {
    }

    /** @throws Throwable when Redis does not store the heartbeat */
    public function record(string $consumer, string $boot, string $phase, ?float $queueAge = null, ?int $lastDeliveryAt = null): void
    {
        if (!in_array($phase, self::PHASES, true)) {
            throw new \InvalidArgumentException('Invalid worker phase.');
        }
        $value = json_encode([
            'boot' => $boot, 'phase' => $phase, 'at' => $this->clock->now()->getTimestamp(),
            'lastDeliveryQueueAgeSeconds' => $queueAge, 'lastDeliveryAt' => $lastDeliveryAt,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if ($this->redis->borrow(static fn (\Redis $redis): mixed => $redis->hSet(self::KEY, $consumer, $value)) === false) {
            throw new \RuntimeException('Redis did not store the worker heartbeat.');
        }
    }

    public function check(): HealthCheckResult
    {
        $started = microtime(true);
        try {
            $values = $this->redis->borrow(static fn (\Redis $redis): mixed => $redis->hGetAll(self::KEY));
        } catch (Throwable $e) {
            return $this->result(HealthStatus::NotAvailable, $started, ['reason' => 'Redis unreachable', 'error' => $e->getMessage()]);
        }
        if (!is_array($values) || $values === []) {
            return $this->sighting->wasSeen()
                ? $this->result(HealthStatus::Unhealthy, $started, ['reason' => 'Worker heartbeat disappeared'])
                : $this->result(HealthStatus::NotAvailable, $started, ['reason' => 'No worker has reported a heartbeat']);
        }
        $this->sighting->markSeen();
        $heartbeats = [];
        foreach ($values as $consumer => $value) {
            $heartbeat = self::decode($value);
            if ($heartbeat === null) {
                return $this->result(HealthStatus::Unhealthy, $started, ['reason' => 'Worker heartbeat invalid', 'consumer' => (string) $consumer]);
            }
            $heartbeats[(string) $consumer] = $heartbeat;
        }

        return $this->judge(self::latestBoot($heartbeats), $started);
    }

    /**
     * The worst consumer decides: one that no longer reports is unhealthy however fresh
     * the others are.
     *
     * @param non-empty-array<string, array{boot: string, phase: string, at: int, queueAge: ?float, deliveredAt: ?int}> $heartbeats
     */
    private function judge(array $heartbeats, float $started): HealthCheckResult
    {
        $now = $this->clock->now()->getTimestamp();
        $consumers = [];
        $deciding = null;
        $delivered = null;
        foreach ($heartbeats as $consumer => $heartbeat) {
            $age = $now - $heartbeat['at'];
            $status = self::status($heartbeat['phase'], $age);
            $consumers[$consumer] = ['status' => $status->value, 'phase' => $heartbeat['phase'], 'heartbeatAgeSeconds' => $age,
                'lastDeliveryQueueAgeSeconds' => $heartbeat['queueAge'], 'lastDeliveryAt' => $heartbeat['deliveredAt']];
            $rank = [self::severity($status), $age];
            if ($deciding === null || $rank > $deciding['rank']) {
                $deciding = ['rank' => $rank, 'consumer' => $consumer, 'status' => $status];
            }
            if ($delivered === null || ($heartbeat['deliveredAt'] ?? 0) > ($delivered['deliveredAt'] ?? 0)) {
                $delivered = $heartbeat;
            }
        }
        ['consumer' => $consumer, 'status' => $status] = $deciding;
        $age = $consumers[$consumer]['heartbeatAgeSeconds'];

        return $this->result($status, $started, [
            ...$status === HealthStatus::Unhealthy ? ['reason' => sprintf('%s has not reported for %d seconds', $consumer, $age)] : [],
            'consumer' => $consumer, 'phase' => $consumers[$consumer]['phase'], 'heartbeatAgeSeconds' => $age,
            'lastDeliveryQueueAgeSeconds' => $delivered['queueAge'], 'lastDeliveryAt' => $delivered['deliveredAt'],
            'consumers' => $consumers,
        ]);
    }

    private static function status(string $phase, int $age): HealthStatus
    {
        // A heartbeat from the future (clock skew between containers) counts as fresh.
        $fresh = $age <= ($phase === 'busy' ? self::BUSY_WINDOW_SECONDS : self::IDLE_WINDOW_SECONDS);

        // The consumer writes 'stopped' on every recycle at its memory limit. A fresh
        // one may be followed by its replacement's 'starting', so it neither alerts nor
        // ends an alert; a stale one means no replacement came.
        return match (true) {
            !$fresh => HealthStatus::Unhealthy,
            $phase === 'stopped' => HealthStatus::NotAvailable,
            default => HealthStatus::Healthy,
        };
    }

    private static function severity(HealthStatus $status): int
    {
        return match ($status) {
            HealthStatus::Unhealthy => 2,
            HealthStatus::NotAvailable => 1,
            HealthStatus::Healthy => 0,
        };
    }

    /**
     * @param non-empty-array<string, array{boot: string, phase: string, at: int, queueAge: ?float, deliveredAt: ?int}> $heartbeats
     * @return non-empty-array<string, array{boot: string, phase: string, at: int, queueAge: ?float, deliveredAt: ?int}>
     */
    private static function latestBoot(array $heartbeats): array
    {
        ksort($heartbeats);
        $latest = array_first($heartbeats);
        foreach ($heartbeats as $heartbeat) {
            if ($heartbeat['at'] > $latest['at']) {
                $latest = $heartbeat;
            }
        }

        /** @var non-empty-array<string, array{boot: string, phase: string, at: int, queueAge: ?float, deliveredAt: ?int}> the latest heartbeat's boot holds at least that one */
        return array_filter($heartbeats, static fn (array $heartbeat): bool => $heartbeat['boot'] === $latest['boot']);
    }

    /** @return array{boot: string, phase: string, at: int, queueAge: ?float, deliveredAt: ?int}|null */
    private static function decode(mixed $value): ?array
    {
        $data = is_string($value) ? json_decode($value, true, 4) : null;
        if (!is_array($data) || !is_string($data['boot'] ?? null) || !is_int($data['at'] ?? null)
            || !in_array($data['phase'] ?? null, self::PHASES, true)) {
            return null;
        }
        $queueAge = $data['lastDeliveryQueueAgeSeconds'] ?? null;
        $deliveredAt = $data['lastDeliveryAt'] ?? null;

        return ['boot' => $data['boot'], 'phase' => $data['phase'], 'at' => $data['at'],
            'queueAge' => is_float($queueAge) ? $queueAge : null, 'deliveredAt' => is_int($deliveredAt) ? $deliveredAt : null];
    }

    /** @param array<string, mixed> $details */
    private function result(HealthStatus $status, float $started, array $details): HealthCheckResult
    {
        return new HealthCheckResult(self::COMPONENT, $status, (microtime(true) - $started) * 1000, $details);
    }
}
