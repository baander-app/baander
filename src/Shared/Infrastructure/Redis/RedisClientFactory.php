<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Redis;

use InvalidArgumentException;
use Redis;
use SensitiveParameter;
use Swoole\Coroutine;
use Throwable;

/**
 * Connection pool for Redis connections, coroutine-aware via Swoole.
 *
 * Provides two APIs:
 *   - borrow(callable): short-lived ops, auto-returns connection after callback
 *   - checkout()/release(): long-lived ops, explicit return with orphan reclamation
 *
 * Pool health is maintained via ping validation on idle connections,
 * idle timeout eviction, and orphan reclamation for checked-out connections
 * whose coroutine has exited. A connection whose last borrow ended less than
 * TRUST_SECONDS ago is reused without a ping.
 *
 * phpredis leaves the socket open when some replies time out, EVAL's among them,
 * and the late reply then answers the next command. So a borrow that throws closes
 * its connection, and the ping carries a token that its reply has to repeat.
 *
 * Every connection carries a connect timeout and a read timeout of
 * TIMEOUT_SECONDS, so a Redis that accepts connections but does not answer
 * fails the borrowing request within a bound instead of blocking its
 * coroutine until TCP gives up. The Symfony cache pools in
 * config/packages/cache.yaml use the same value.
 */
class RedisClientFactory
{
    /** Connect timeout and read timeout, in seconds, of every connection this factory opens. */
    public const float TIMEOUT_SECONDS = 1.0;

    /** How long after its last answer an idle connection is reused without a ping. */
    public const float TRUST_SECONDS = 1.0;

    /** @var array{host: string, port: int, user: string|null, password: string|null} */
    private readonly array $parsed;

    /** @var list<array{redis: Redis, idleSince: float, answered: bool}> Idle connections, and whether every command of the last use is known to be answered */
    private array $idle = [];

    /** @var array<int, Redis> Connections checked out, keyed by spl_object_id */
    private array $checkedOut = [];

    /** @var array<int, int> Map of spl_object_id => coroutine ID for orphan tracking */
    private array $checkoutCids = [];

    private readonly int $maxSize;
    private readonly int $idleTimeoutSeconds;

    /** @var callable(): Redis */
    private readonly mixed $connectionFactory;

    /** @var callable(): int */
    private readonly mixed $getCidFn;

    /** @var callable(int): bool */
    private readonly mixed $cidExistsFn;

    /**
     * @param string $dsn Redis DSN (redis[s]://[user:pass@]host[:port]), user and password percent-encoded, an IPv6 host in brackets
     * @param int $maxSize Maximum connections in the pool
     * @param int $idleTimeoutSeconds Seconds before idle connections are evicted
     * @param (callable(): Redis)|null $connectionFactory Supplies a ready, connected client (for testing); the default connects a fresh client with the timeouts
     * @param (callable(): int)|null $getCidFn Override coroutine ID resolution (for testing)
     * @param (callable(int): bool)|null $cidExistsFn Override coroutine existence check (for testing)
     */
    public function __construct(
        #[SensitiveParameter]
        string $dsn,
        int $maxSize = 10,
        int $idleTimeoutSeconds = 30,
        ?callable $connectionFactory = null,
        ?callable $getCidFn = null,
        ?callable $cidExistsFn = null,
    ) {
        // Only @ ends the password, as in Symfony's Redis clients that read the same URL; an unencoded / is part of it.
        if (!preg_match('#^redis(?<tls>s?)://(?:(?<user>[^:@/]*):(?<pass>[^@]*)@)?(?<host>\[[\da-fA-F:.]+\]|[^:@/\[\]]+)(?::(?<port>\d+))?$#D', $dsn, $m)) {
            throw new InvalidArgumentException('Cannot parse Redis DSN.');
        }
        $user = rawurldecode($m['user']);
        $password = rawurldecode($m['pass']);

        $this->parsed = [
            'host'     => ($m['tls'] === '' ? '' : 'tls://') . $m['host'],
            'port'     => (int) ($m['port'] ?? 6379),
            'user'     => $user !== '' ? $user : null,
            'password' => $password !== '' ? $password : null,
        ];

        $this->maxSize = $maxSize;
        $this->idleTimeoutSeconds = $idleTimeoutSeconds;
        $this->connectionFactory = $connectionFactory ?? fn(): Redis => $this->connect(new Redis());
        $this->getCidFn = $getCidFn ?? static fn(): int => \extension_loaded('swoole') && Coroutine::getCid() > 0
            ? Coroutine::getCid()
            : -1;
        $this->cidExistsFn = $cidExistsFn ?? static fn(int $cid): bool => \extension_loaded('swoole')
            ? Coroutine::exists($cid)
            : true;
    }

    /**
     * Executes a callback with a pooled Redis connection.
     *
     * The connection returns to the pool when the callback returns, and is closed when
     * the callback throws.
     *
     * @template T
     * @param callable(Redis): T $callback
     * @return T
     */
    public function borrow(callable $callback): mixed
    {
        $redis = $this->checkoutRaw();
        try {
            $result = $callback($redis);
        } catch (Throwable $exception) {
            $this->forget($redis);
            $this->closeConnection($redis);

            throw $exception;
        }
        $this->returnConnection($redis, true);

        return $result;
    }

    /**
     * Checks out a connection from the pool for long-lived use.
     *
     * The caller MUST call release() on the returned wrapper when done.
     * If release() is not called, the connection will be reclaimed as an orphan
     * on the next pool interaction.
     */
    public function checkout(): ManagedRedisConnection
    {
        $this->reclaimOrphans();

        $cid = ($this->getCidFn)();
        $redis = $this->getIdleOrCreate($cid);

        return new ManagedRedisConnection(
            redis: $redis,
            pool: $this,
            coroutineId: $cid,
        );
    }

    /**
     * Returns a connection to the idle pool (called by ManagedRedisConnection::release() or borrow()).
     *
     * @param bool $answered whether every command of its last use is known to be answered; otherwise the next checkout pings it first
     */
    public function returnConnection(Redis $redis, bool $answered = false): void
    {
        $this->forget($redis);
        $this->idle[] = ['redis' => $redis, 'idleSince' => microtime(true), 'answered' => $answered];
    }

    /**
     * Closes all connections and clears the pool. Call on worker shutdown.
     */
    public function dispose(): void
    {
        foreach ($this->idle as $entry) {
            $this->closeConnection($entry['redis']);
        }
        foreach ($this->checkedOut as $redis) {
            $this->closeConnection($redis);
        }

        $this->idle = [];
        $this->checkedOut = [];
        $this->checkoutCids = [];
    }

    /**
     * @return array{active: int, idle: int, total: int}
     */
    public function getMetrics(): array
    {
        return [
            'active' => count($this->checkedOut),
            'idle'   => count($this->idle),
            'total'  => count($this->checkedOut) + count($this->idle),
        ];
    }

    // --- Internal ---

    private function checkoutRaw(): Redis
    {
        $this->reclaimOrphans();

        $cid = ($this->getCidFn)();
        return $this->getIdleOrCreate($cid);
    }

    private function getIdleOrCreate(int $cid): Redis
    {
        $now = microtime(true);

        // Try to reuse an idle connection, evicting stale ones
        while (count($this->idle) > 0) {
            $entry = array_pop($this->idle);
            $redis = $entry['redis'];

            // Evict if idle too long
            $idleSeconds = $now - $entry['idleSince'];
            if ($idleSeconds >= $this->idleTimeoutSeconds) {
                $this->closeConnection($redis);
                continue;
            }

            if (($entry['answered'] && $idleSeconds < self::TRUST_SECONDS) || $this->validateConnection($redis)) {
                $oid = spl_object_id($redis);
                $this->checkedOut[$oid] = $redis;
                $this->checkoutCids[$oid] = $cid;
                return $redis;
            }
            $this->closeConnection($redis);
        }

        // Create new if under max
        $totalCount = count($this->checkedOut) + count($this->idle);
        if ($totalCount >= $this->maxSize) {
            throw new RedisPoolExhaustedException($this->maxSize, count($this->checkedOut));
        }

        $redis = ($this->connectionFactory)();
        $oid = spl_object_id($redis);
        $this->checkedOut[$oid] = $redis;
        $this->checkoutCids[$oid] = $cid;

        return $redis;
    }

    private function reclaimOrphans(): void
    {
        foreach ($this->checkoutCids as $oid => $cid) {
            if ($cid > 0 && !($this->cidExistsFn)($cid)) {
                // Coroutine no longer exists — reclaim connection
                $redis = $this->checkedOut[$oid] ?? null;
                unset($this->checkedOut[$oid], $this->checkoutCids[$oid]);
                if ($redis !== null) {
                    $this->idle[] = ['redis' => $redis, 'idleSince' => microtime(true), 'answered' => false];
                }
            }
        }
    }

    /** Ends the tracking of a checked-out connection. */
    private function forget(Redis $redis): void
    {
        $oid = spl_object_id($redis);
        unset($this->checkedOut[$oid], $this->checkoutCids[$oid]);
    }

    private function validateConnection(Redis $redis): bool
    {
        $token = bin2hex(random_bytes(8));
        try {
            return $redis->ping($token) === $token;
        } catch (Throwable) {
            return false;
        }
    }

    private function closeConnection(Redis $redis): void
    {
        try {
            $redis->close();
        } catch (Throwable) {
            // ignore — connection may already be dead
        }
    }

    /**
     * Creates a Redis connection outside the pool.
     * Caller is responsible for closing the connection when done.
     */
    public function createStandaloneConnection(): Redis
    {
        return ($this->connectionFactory)();
    }

    /**
     * Connects a Redis client to the parsed DSN with the connect and read timeouts and
     * authenticates it as the DSN's user, or as `default` when the DSN names none.
     *
     * The read timeout goes through connect(): phpredis builds the socket there, so an
     * OPT_READ_TIMEOUT set before connecting would not survive it.
     */
    public function connect(Redis $redis): Redis
    {
        $redis->connect($this->parsed['host'], $this->parsed['port'], self::TIMEOUT_SECONDS, null, 0, self::TIMEOUT_SECONDS);

        if ($this->parsed['password'] !== null) {
            $redis->auth($this->parsed['user'] === null ? $this->parsed['password'] : [$this->parsed['user'], $this->parsed['password']]);
        }

        return $redis;
    }
}
