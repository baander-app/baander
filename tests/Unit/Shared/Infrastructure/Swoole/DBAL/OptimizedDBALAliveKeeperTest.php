<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole\DBAL;

use App\Shared\Infrastructure\Swoole\DBAL\OptimizedDBALAliveKeeper;
use Closure;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DBAL\DBALAliveKeeper;

final class OptimizedDBALAliveKeeperTest extends TestCase
{
    private float $now = 100.0;
    private bool $isDown = false;
    /** @var list<Connection> */
    private array $pinged = [];
    private OptimizedDBALAliveKeeper $keeper;

    protected function setUp(): void
    {
        // A test double would keep the connections it was called with.
        $ping = new class ($this->ping(...)) implements DBALAliveKeeper {
            /** @param Closure(Connection): void $ping */
            public function __construct(private readonly Closure $ping)
            {
            }

            public function keepAlive(Connection $connection, string $connectionName): void
            {
                ($this->ping)($connection);
            }
        };
        $this->keeper = new OptimizedDBALAliveKeeper($ping, 10, fn (): float => $this->now);
    }

    private function ping(Connection $connection): void
    {
        $this->pinged[] = $connection;
        if ($this->isDown) {
            throw new RuntimeException('database is down');
        }
    }

    public function testEachConnectionIsPingedOncePerIntervalHoweverOftenTheOthersAreUsed(): void
    {
        $busy = $this->createStub(Connection::class);
        $idle = $this->createStub(Connection::class);
        $this->keeper->keepAlive($busy, 'default');
        $this->keeper->keepAlive($idle, 'default');
        self::assertSame([$busy, $idle], $this->pinged);

        for ($i = 0; $i < 9; ++$i) {
            ++$this->now;
            $this->keeper->keepAlive($busy, 'default');
        }
        self::assertCount(2, $this->pinged);

        ++$this->now;
        $this->keeper->keepAlive($busy, 'default');
        $this->keeper->keepAlive($idle, 'default');
        self::assertSame([$busy, $idle, $busy, $idle], $this->pinged);
    }

    public function testAPingThatFailedIsRepeatedAtTheNextUse(): void
    {
        $connection = $this->createStub(Connection::class);
        $this->isDown = true;
        try {
            $this->keeper->keepAlive($connection, 'default');
            self::fail('The failure of the ping was swallowed.');
        } catch (RuntimeException $error) {
            self::assertSame('database is down', $error->getMessage());
        }

        $this->isDown = false;
        $this->keeper->keepAlive($connection, 'default');

        self::assertCount(2, $this->pinged);
    }

    public function testAConnectionThatIsGoneIsForgotten(): void
    {
        $connection = $this->createStub(Connection::class);
        $this->keeper->keepAlive($connection, 'default');
        $answered = new ReflectionProperty($this->keeper, 'answeredAt')->getValue($this->keeper);
        self::assertCount(1, $answered);

        $this->pinged = [];
        unset($connection);

        self::assertCount(0, $answered);
    }
}
