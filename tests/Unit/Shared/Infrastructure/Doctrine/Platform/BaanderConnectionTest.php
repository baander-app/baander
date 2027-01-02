<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Infrastructure\Doctrine\Platform\BaanderConnection;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Platform\ConnectionInUse;
use App\Shared\Infrastructure\Doctrine\Platform\ConnectionWaitExceeded;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\API\PostgreSQL\ExceptionConverter;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The messages are those of pdo_pgsql under Swoole 6.2.8 and PgBouncer 1.26. */
final class BaanderConnectionTest extends TestCase
{
    private const string PREFIX = 'SQLSTATE[HY000]: General error: 7 ';
    private const string CLOSED = "\nserver closed the connection unexpectedly\n\tThis probably means the server terminated abnormally\n\tbefore or while processing the request.";

    /** @return iterable<string, array{string, class-string<DriverException>}> */
    public static function unusableConnections(): iterable
    {
        yield 'no server connection came free' => [self::PREFIX . 'FATAL:  query_wait_timeout' . self::CLOSED, ConnectionWaitExceeded::class];
        yield 'the connection was lost in the middle' => [self::PREFIX . 'FATAL:  server conn crashed?' . self::CLOSED, ConnectionLost::class];
        yield 'the query was cancelled' => [self::PREFIX, ConnectionLost::class];
        yield 'the network gave no acknowledgement in time' => [self::PREFIX . "could not receive data from server: Connection timed out\n", ConnectionLost::class];
        yield 'the network refused what was sent' => [self::PREFIX . "could not send data to server: No route to host\n", ConnectionLost::class];
        yield 'libpq keeps the dead connection' => [self::PREFIX . "no connection to the server\n", ConnectionLost::class];
        yield 'an encrypted connection timed out' => [self::PREFIX . "SSL SYSCALL error: Connection timed out\n", ConnectionLost::class];
    }

    /** @param class-string<DriverException> $fault */
    #[DataProvider('unusableConnections')]
    public function testAnUnusableConnectionIsClosedAndItsTransactionForgotten(string $message, string $fault): void
    {
        $connection = $this->connectionThatFails($message);

        try {
            $connection->beginTransaction();
            self::fail('The driver failed.');
        } catch (DriverException $caught) {
            self::assertInstanceOf($fault, $caught);
        }
        self::assertFalse($connection->isConnected());
        self::assertSame(0, $connection->getTransactionNestingLevel());
    }

    /** The relay, the consumers and the queues of media work each keep one connection for as long as their process lives. */
    public function testTheNextQueryAfterALostConnectionRunsOnANewOne(): void
    {
        $dead = $this->createStub(Driver\Connection::class);
        $dead->method('exec')->willThrowException(new class(self::PREFIX . 'could not receive data from server: Connection timed out', 'HY000', 7) extends AbstractException {});
        $alive = $this->createStub(Driver\Connection::class);
        $alive->method('exec')->willReturn(1);
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::exactly(2))->method('connect')->willReturn($dead, $alive);
        $driver->method('getExceptionConverter')->willReturn(new ExceptionConverter());
        $connection = new BaanderConnection([], new BaanderDriverMiddleware()->wrap($driver));
        try {
            $connection->executeStatement('UPDATE users SET name = name');
            self::fail('The driver failed.');
        } catch (ConnectionLost) {
            self::assertSame(1, $connection->executeStatement('UPDATE users SET name = name'));
        }
    }

    /** @return iterable<string, array{string, class-string<DriverException>}> */
    public static function failedStatements(): iterable
    {
        yield 'an error of the statement' => [self::PREFIX . 'ERROR:  division by zero', DriverException::class];
        yield 'a text that names the other errors' => [self::PREFIX . 'ERROR:  invalid input: "query_wait_timeout"', DriverException::class];
        yield 'a text that names a lost connection' => [self::PREFIX . 'ERROR:  invalid input: "no connection to the server"', DriverException::class];
        yield 'another coroutine waits for its result' => [self::PREFIX . "another command is already in progress\n", ConnectionInUse::class];
    }

    /** @param class-string<DriverException> $fault */
    #[DataProvider('failedStatements')]
    public function testAnyOtherFailureKeepsTheConnection(string $message, string $fault): void
    {
        $connection = $this->connectionThatFails($message);

        try {
            $connection->executeStatement('SELECT 1');
            self::fail('The driver failed.');
        } catch (DriverException $caught) {
            self::assertSame($fault, $caught::class);
        }
        self::assertTrue($connection->isConnected());
    }

    private function connectionThatFails(string $message): Connection
    {
        $failure = new class($message, 'HY000', 7) extends AbstractException {};
        $session = $this->createStub(Driver\Connection::class);
        $session->method('beginTransaction')->willThrowException($failure);
        $session->method('exec')->willThrowException($failure);
        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($session);
        $driver->method('getExceptionConverter')->willReturn(new ExceptionConverter());

        return new BaanderConnection([], new BaanderDriverMiddleware()->wrap($driver));
    }
}
