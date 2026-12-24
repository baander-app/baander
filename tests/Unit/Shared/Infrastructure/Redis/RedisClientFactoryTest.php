<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Redis;

use App\Shared\Infrastructure\Redis\ManagedRedisConnection;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Infrastructure\Redis\RedisPoolExhaustedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Redis;

final class RedisClientFactoryTest extends TestCase
{
    /** @var list<Redis> */
    private array $mockConnections = [];

    private int $nextCid = 1;

    private int $totalCreated = 0;

    private function createFactory(
        int $maxSize = 10,
        int $idleTimeoutSeconds = 30,
        ?callable $cidExistsFn = null,
    ): RedisClientFactory {
        $mocks = &$this->mockConnections;
        $nextCidRef = &$this->nextCid;
        $totalCreated = &$this->totalCreated;

        return new RedisClientFactory(
            dsn: 'redis://localhost:6379',
            maxSize: $maxSize,
            idleTimeoutSeconds: $idleTimeoutSeconds,
            connectionFactory: function () use (&$mocks, &$totalCreated): Redis {
                $totalCreated++;
                if (count($mocks) === 0) {
                    throw new \LogicException('No mock connections available');
                }
                return array_shift($mocks);
            },
            getCidFn: function () use (&$nextCidRef): int { return $nextCidRef; },
            cidExistsFn: $cidExistsFn ?? fn(int $cid) => false,
        );
    }

    private function addMockConnection(Redis $redis): void
    {
        $this->mockConnections[] = $redis;
    }

    /** @param array{idleSince?: float, answered?: bool} $changes */
    private function changeIdleConnection(RedisClientFactory $factory, array $changes): void
    {
        $idle = new \ReflectionProperty($factory, 'idle');
        $idle->setValue($factory, array_map(static fn (array $entry): array => [...$entry, ...$changes], $idle->getValue($factory)));
    }

    /** @return ($expectCalls is true ? Redis&MockObject : Redis&Stub) */
    private function createMockRedis(bool $expectCalls = false): Redis&Stub
    {
        $redis = $expectCalls ? $this->createMock(Redis::class) : $this->createStub(Redis::class);
        $redis->method('ping')->willReturnArgument(0);
        return $redis;
    }

    public function testMalformedDsnDoesNotExposeCredentialsInTheExceptionOrItsTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $dsn = 'redis://default:private-fixture-password@redis.baander.app:6379/other';
            try {
                new RedisClientFactory($dsn);
                self::fail('A Redis DSN with a path must be rejected.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Cannot parse Redis DSN.', $error->getMessage());
                self::assertNull($error->getPrevious());
                self::assertInstanceOf(\SensitiveParameterValue::class, $error->getTrace()[0]['args'][0] ?? null);
                self::assertStringNotContainsString($dsn, $error->getMessage() . $error->getTraceAsString());
                self::assertStringNotContainsString('private-fixture-password', $error->getMessage() . $error->getTraceAsString());
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    // --- borrow() tests ---

    public function test_borrow_returns_callback_result(): void
    {
        $factory = $this->createFactory();
        $this->addMockConnection($this->createMockRedis());

        $result = $factory->borrow(fn(Redis $r) => 'hello');

        $this->assertSame('hello', $result);
    }

    public function test_borrow_reuses_idle_connection(): void
    {
        $factory = $this->createFactory();
        $redis1 = $this->createMockRedis();
        $this->addMockConnection($redis1);

        // First borrow
        $factory->borrow(fn(Redis $r) => null);

        // Second borrow should reuse — no new mock added
        $captured = null;
        $factory->borrow(function (Redis $r) use (&$captured): void {
            $captured = $r;
        });

        $this->assertSame($redis1, $captured);
        $this->assertSame(1, $this->totalCreated);
    }

    /** Its unread reply would answer the next command. */
    public function test_a_borrow_that_throws_closes_its_connection(): void
    {
        $factory = $this->createFactory();
        $timedOut = $this->createMockRedis(expectCalls: true);
        $timedOut->method('eval')->willThrowException(new \RedisException('socket error on read socket'));
        $timedOut->expects($this->once())->method('close');
        $next = $this->createMockRedis();
        $this->addMockConnection($timedOut);
        $this->addMockConnection($next);

        try {
            $factory->borrow(fn(Redis $r): mixed => $r->eval('return 1'));
            self::fail('The failure must reach the borrower.');
        } catch (\RedisException $exception) {
            $this->assertSame('socket error on read socket', $exception->getMessage());
        }

        $this->assertSame(['active' => 0, 'idle' => 0, 'total' => 0], $factory->getMetrics());
        $this->assertSame($next, $factory->borrow(fn(Redis $r) => $r));
    }

    // --- checkout() tests ---

    public function test_checkout_returns_managed_connection(): void
    {
        $factory = $this->createFactory();
        $this->addMockConnection($this->createMockRedis());
        $this->nextCid = 42;

        $conn = $factory->checkout();

        $this->assertInstanceOf(ManagedRedisConnection::class, $conn);
    }

    public function test_release_returns_connection_to_idle_pool(): void
    {
        $factory = $this->createFactory();
        $this->addMockConnection($this->createMockRedis());
        $this->nextCid = 42;

        $conn = $factory->checkout();
        $conn->release();

        // Should be back in idle pool
        $metrics = $factory->getMetrics();
        $this->assertSame(0, $metrics['active']);
        $this->assertSame(1, $metrics['idle']);

        // Next borrow should reuse — no mock added
        $factory->borrow(fn(Redis $r) => null);
        $this->assertSame(1, $this->totalCreated);
    }

    public function test_pool_exhausted_throws(): void
    {
        // cidExists returns true for all cids so orphan reclaim doesn't steal them
        $factory = $this->createFactory(maxSize: 1, cidExistsFn: fn(int $cid) => true);
        $this->addMockConnection($this->createMockRedis());
        $this->nextCid = 42;

        // Checkout the only connection
        $conn = $factory->checkout();

        // Don't release — pool is exhausted (1/1)
        $this->nextCid = 99;

        $this->expectException(RedisPoolExhaustedException::class);
        $factory->borrow(fn(Redis $r) => null);
    }

    public function test_orphan_reclamation(): void
    {
        $factory = $this->createFactory(maxSize: 2);
        $this->addMockConnection($this->createMockRedis());
        $this->addMockConnection($this->createMockRedis());

        // Checkout with cid 100, then "forget" to release
        $this->nextCid = 100;
        $factory->checkout();

        // cidExists always returns false, so orphan will be reclaimed
        // Next checkout with a new cid should reclaim the orphan
        $this->nextCid = 200;
        $conn = $factory->checkout();

        // Should have reclaimed the orphan — only 1 new connection created
        $this->assertSame(1, $this->totalCreated);
    }

    /** @return iterable<string, array{array{idleSince?: float, answered?: bool}, bool}> what changes about the idle connection, and whether it is pinged before its reuse */
    public static function idleConnections(): iterable
    {
        yield 'answered just now' => [[], false];
        yield 'answered a while ago' => [['idleSince' => microtime(true) - RedisClientFactory::TRUST_SECONDS], true];
        yield 'last use may have left a reply unread' => [['answered' => false], true];
    }

    /** @param array{idleSince?: float, answered?: bool} $entry */
    #[DataProvider('idleConnections')]
    public function test_only_a_connection_that_answered_recently_is_reused_without_a_ping(array $entry, bool $pinged): void
    {
        $factory = $this->createFactory(cidExistsFn: fn(int $cid) => true);
        $redis = $this->createMock(Redis::class);
        $redis->expects($pinged ? $this->once() : $this->never())->method('ping')->willReturnArgument(0);
        $this->addMockConnection($redis);
        $factory->borrow(fn(Redis $r) => null);
        $this->changeIdleConnection($factory, $entry);

        $this->assertSame($redis, $factory->borrow(fn(Redis $r) => $r));
    }

    /** @return iterable<string, array{string|bool}> what a ping reads that is not its own reply */
    public static function repliesToEarlierCommands(): iterable
    {
        yield 'a status' => [true];
        yield 'the pong of a ping without a token' => ['PONG'];
        yield 'nothing' => [false];
    }

    #[DataProvider('repliesToEarlierCommands')]
    public function test_a_connection_that_answers_a_ping_with_another_reply_is_dropped(string|bool $reply): void
    {
        $factory = $this->createFactory();
        $behind = $this->createMock(Redis::class);
        $behind->method('ping')->willReturn($reply);
        $behind->expects($this->once())->method('close');
        $next = $this->createMockRedis();
        $this->addMockConnection($behind);
        $this->addMockConnection($next);
        $factory->checkout()->release();

        $this->assertSame($next, $factory->borrow(fn(Redis $r) => $r));
    }

    /** A dead socket fails one use, which closes it; the next one connects again. */
    public function test_a_connection_that_dies_between_two_uses_fails_one_of_them(): void
    {
        $factory = $this->createFactory(cidExistsFn: fn(int $cid) => true);
        $dead = $this->createMock(Redis::class);
        $dead->method('get')->willThrowException(new \RedisException('Connection lost'));
        $dead->expects($this->once())->method('close');
        $healthy = $this->createMockRedis();
        $this->addMockConnection($dead);
        $this->addMockConnection($healthy);
        $factory->borrow(fn(Redis $r) => null);

        try {
            $factory->borrow(fn(Redis $r): mixed => $r->get('key'));
            self::fail('The first use of the dead connection must report its failure.');
        } catch (\RedisException $exception) {
            $this->assertSame('Connection lost', $exception->getMessage());
        }

        $this->assertSame($healthy, $factory->borrow(fn(Redis $r) => $r));
        $this->assertSame(2, $this->totalCreated);
    }

    public function test_a_released_checkout_and_a_reclaimed_orphan_are_pinged_before_their_next_use(): void
    {
        $factory = $this->createFactory();
        $redis = $this->createMock(Redis::class);
        $redis->expects($this->exactly(2))->method('ping')->willReturnArgument(0);
        $this->addMockConnection($redis);

        $factory->checkout()->release();
        $orphan = $factory->checkout();
        $this->assertSame($redis, $factory->borrow(fn(Redis $r) => $r));
        $orphan->release();
    }

    public function test_dispose_closes_all(): void
    {
        $factory = $this->createFactory(maxSize: 5, cidExistsFn: fn(int $cid) => true);

        $redis1 = $this->createMockRedis(expectCalls: true);
        $redis1->expects($this->once())->method('close');
        $this->addMockConnection($redis1);

        $redis2 = $this->createMockRedis(expectCalls: true);
        $redis2->expects($this->once())->method('close');
        $this->addMockConnection($redis2);

        // Checkout two connections under different cids (no release)
        $this->nextCid = 10;
        $conn1 = $factory->checkout();

        $this->nextCid = 20;
        $conn2 = $factory->checkout();

        // Both are checked out
        $metrics = $factory->getMetrics();
        $this->assertSame(2, $metrics['active']);

        $factory->dispose();

        $metrics = $factory->getMetrics();
        $this->assertSame(0, $metrics['active']);
        $this->assertSame(0, $metrics['idle']);
        $this->assertSame(0, $metrics['total']);
    }

    public function test_idle_eviction_closes_stale_connection(): void
    {
        $factory = $this->createFactory(maxSize: 5, idleTimeoutSeconds: 1, cidExistsFn: fn(int $cid) => true);

        $staleRedis = $this->createMockRedis(expectCalls: true);
        $staleRedis->expects($this->once())->method('close');
        $this->addMockConnection($staleRedis);

        // Borrow and return — connection goes to idle
        $factory->borrow(fn(Redis $r) => null);
        $this->assertSame(1, $this->totalCreated);

        // Manually age the idle entry so it exceeds the 1-second timeout
        $this->changeIdleConnection($factory, ['idleSince' => microtime(true) - 2]);

        // Add a healthy replacement
        $this->addMockConnection($this->createMockRedis());

        // Next borrow should evict the stale connection and create a new one
        $factory->borrow(fn(Redis $r) => 'ok');
        $this->assertSame(2, $this->totalCreated);
    }

    public function test_getMetrics_returns_active_idle_total(): void
    {
        $factory = $this->createFactory(maxSize: 5);
        $this->addMockConnection($this->createMockRedis());

        $metrics = $factory->getMetrics();
        $this->assertSame(0, $metrics['active']);
        $this->assertSame(0, $metrics['idle']);
        $this->assertSame(0, $metrics['total']);

        $this->nextCid = 1;
        $conn = $factory->checkout();

        $metrics = $factory->getMetrics();
        $this->assertSame(1, $metrics['active']);
        $this->assertSame(0, $metrics['idle']);
        $this->assertSame(1, $metrics['total']);
    }

    // --- connection setup ---

    public function test_connect_applies_the_connect_and_read_timeouts_and_authenticates(): void
    {
        $redis = $this->createMock(Redis::class);
        $redis->expects($this->once())
            ->method('connect')
            ->with('redis.baander.app', 6380, RedisClientFactory::TIMEOUT_SECONDS, null, 0, RedisClientFactory::TIMEOUT_SECONDS)
            ->willReturn(true);
        $redis->expects($this->once())->method('auth')->with(['default', 'secret'])->willReturn(true);

        $factory = new RedisClientFactory(
            dsn: 'redis://default:secret@redis.baander.app:6380',
            getCidFn: static fn (): int => -1,
            cidExistsFn: static fn (int $cid): bool => true,
        );

        $this->assertSame($redis, $factory->connect($redis));
        $this->assertSame(1.0, RedisClientFactory::TIMEOUT_SECONDS);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function endpointDsns(): iterable
    {
        yield 'TLS' => ['rediss://default:secret@redis.baander.app:6380', 'tls://redis.baander.app', 6380];
        yield 'default port' => ['redis://redis.baander.app', 'redis.baander.app', 6379];
        yield 'TLS, default port' => ['rediss://:secret@redis.baander.app', 'tls://redis.baander.app', 6379];
        yield 'IPv6' => ['redis://[::1]:6380', '[::1]', 6380];
        yield 'IPv6 with TLS, default port' => ['rediss://default:secret@[fd00::10]', 'tls://[fd00::10]', 6379];
    }

    #[DataProvider('endpointDsns')]
    public function test_connect_uses_the_endpoint_of_the_dsn(string $dsn, string $host, int $port): void
    {
        $redis = $this->createMock(Redis::class);
        $redis->expects($this->once())
            ->method('connect')
            ->with($host, $port, RedisClientFactory::TIMEOUT_SECONDS, null, 0, RedisClientFactory::TIMEOUT_SECONDS)
            ->willReturn(true);
        $redis->method('auth')->willReturn(true);

        new RedisClientFactory($dsn)->connect($redis);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedDsns(): iterable
    {
        yield 'another scheme' => ['tls://redis.baander.app:6379'];
        yield 'a path' => ['redis://redis.baander.app:6379/1'];
        yield 'no host' => ['rediss://default:secret@:6379'];
        yield 'an unbracketed IPv6 host' => ['redis://fd00::10:6379'];
        yield 'an empty port' => ['redis://redis.baander.app:'];
        yield 'a line end' => ["redis://redis.baander.app:6379\n"];
    }

    #[DataProvider('refusedDsns')]
    public function test_a_dsn_that_is_not_one_endpoint_is_refused(string $dsn): void
    {
        $this->expectExceptionMessage('Cannot parse Redis DSN.');

        new RedisClientFactory($dsn);
    }

    /** @return iterable<string, array{string, string|list<string>|null}> */
    public static function credentialDsns(): iterable
    {
        yield 'named user, encoded password' => ['redis://baander:p%40ss%25word%3A1@redis.baander.app:6380', ['baander', 'p@ss%word:1']];
        yield 'base64 password with an unencoded slash' => ['redis://baander:k9/Qz+w2=@redis.baander.app:6380', ['baander', 'k9/Qz+w2=']];
        yield 'encoded user' => ['redis://app%2Dusr:secret@redis.baander.app:6380', ['app-usr', 'secret']];
        yield 'password only' => ['redis://:secret@redis.baander.app:6380', 'secret'];
        yield 'no credentials' => ['redis://redis.baander.app:6380', null];
    }

    /** @param string|list<string>|null $auth */
    #[DataProvider('credentialDsns')]
    public function test_connect_authenticates_as_the_dsn_user_with_the_decoded_password(string $dsn, string|array|null $auth): void
    {
        $redis = $this->createMock(Redis::class);
        $redis->method('connect')->willReturn(true);
        if ($auth === null) {
            $redis->expects($this->never())->method('auth');
        } else {
            $redis->expects($this->once())->method('auth')->with($auth)->willReturn(true);
        }

        $factory = new RedisClientFactory(dsn: $dsn, getCidFn: static fn (): int => -1, cidExistsFn: static fn (int $cid): bool => true);

        $this->assertSame($redis, $factory->connect($redis));
    }

    public function test_an_injected_connection_factory_supplies_a_ready_client_that_is_not_reconnected(): void
    {
        $redis = $this->createMock(Redis::class);
        $redis->expects($this->never())->method('connect');
        $redis->expects($this->never())->method('auth');

        $factory = new RedisClientFactory(
            dsn: 'redis://default:secret@redis.baander.app:6380',
            connectionFactory: static fn (): Redis => $redis,
            getCidFn: static fn (): int => -1,
            cidExistsFn: static fn (int $cid): bool => true,
        );

        $this->assertSame($redis, $factory->borrow(static fn (Redis $r): Redis => $r));
    }

    public function test_cache_pool_dsns_carry_the_same_timeouts_as_the_factory(): void
    {
        $yaml = file_get_contents(__DIR__ . '/../../../../../config/packages/cache.yaml');
        $this->assertIsString($yaml);
        preg_match_all('#%env\(REDIS_URL\)%\S*#', $yaml, $matches);
        $this->assertNotSame([], $matches[0]);

        $expected = sprintf('timeout=%d&read_timeout=%d', RedisClientFactory::TIMEOUT_SECONDS, RedisClientFactory::TIMEOUT_SECONDS);
        foreach ($matches[0] as $dsn) {
            $this->assertStringEndsWith('?' . $expected . "'", $dsn, sprintf('Cache pool DSN %s lacks the Redis timeouts.', $dsn));
        }
    }

    public function test_borrow_callback_receives_redis_instance(): void
    {
        $factory = $this->createFactory();
        $redis = $this->createMockRedis();
        $this->addMockConnection($redis);

        $factory->borrow(function (Redis $r) use ($redis): void {
            $this->assertSame($redis, $r);
        });
    }
}
