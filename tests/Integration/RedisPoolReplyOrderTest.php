<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Redis\RedisClientFactory;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;

/**
 * Whose reply a borrower reads after Redis stalled past the read timeout. phpredis leaves the
 * socket open when EVAL's reply times out, so on a reused connection every later command would
 * read the reply of the command before it.
 */
final class RedisPoolReplyOrderTest extends TestCase
{
    public function testEachBorrowReadsItsOwnReplyAfterAnEvalTimedOut(): void
    {
        $pool = new RedisClientFactory((string) getenv('REDIS_URL'));
        // CLIENT PAUSE is outside the application user's ACL. UNPAUSE waits for the end of the
        // pause, because a pause stops every client.
        $admin = new RedisClientFactory((string) getenv('REDIS_TEST_ADMIN_DSN'));
        $redis = $admin->createStandaloneConnection();
        $redis->setOption(Redis::OPT_READ_TIMEOUT, 10.0);
        $evaluate = static fn (string $reply): mixed => $pool->borrow(static fn (Redis $redis): mixed => $redis->eval('return ARGV[1]', [$reply], 0));

        try {
            self::assertSame('before', $evaluate('before'));
            self::assertTrue($redis->rawCommand('CLIENT', 'PAUSE', (string) (int) (RedisClientFactory::TIMEOUT_SECONDS * 1500), 'ALL'));
            try {
                $evaluate('late');
                self::fail('The paused Redis answered.');
            } catch (RedisException $exception) {
                self::assertSame('socket error on read socket', $exception->getMessage());
            }
            self::assertTrue($redis->rawCommand('CLIENT', 'UNPAUSE'));

            self::assertSame(['first', 'second', 'third'], array_map($evaluate, ['first', 'second', 'third']));
        } finally {
            $redis->close();
            $pool->dispose();
        }
    }
}
