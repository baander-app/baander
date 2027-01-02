<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Infrastructure\Doctrine\Platform\BaanderConnection;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderPostgreSQLPlatform;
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

    /** As an import that notes the error of one file and goes on with the next one. */
    public function testNothingRunsOnANewConnectionUntilTheLostTransactionHasEnded(): void
    {
        $connection = $this->connectionThatDiesAtTheSecondStatement();
        $errors = [];
        $write = static function () use ($connection, &$errors): void {
            try {
                $connection->executeStatement('INSERT INTO songs VALUES (1)');
            } catch (ConnectionLost $error) {
                $errors[] = $error;
            }
        };
        try {
            $connection->transactional(static function () use ($connection, $write): void {
                $write();
                try {
                    $connection->transactional(static function () use ($write): void {
                        $write();
                        $write();
                    });
                } catch (ConnectionLost) {
                    // The step is noted as failed, and the import goes on.
                }
                self::assertTrue($connection->isTransactionActive());
                self::assertSame(1, $connection->getTransactionNestingLevel());
                $write();
            });
            self::fail('The transaction was committed in part.');
        } catch (ConnectionLost $error) {
            self::assertSame([$error, $error, $error], $errors);
        }
        self::assertFalse($connection->isTransactionActive());
        self::assertSame(1, $connection->executeStatement('INSERT INTO songs VALUES (2)'), 'After its end a new connection serves the next one.');
    }

    /** @return iterable<string, array{\Closure(Connection): void}> */
    public static function endsOfALostTransaction(): iterable
    {
        yield 'its caller rolls back' => [static function (Connection $connection): void { $connection->rollBack(); }];
        yield 'its caller closes the connection' => [static function (Connection $connection): void { $connection->close(); }];
        yield 'its caller commits' => [static function (Connection $connection): void {
            try {
                $connection->commit();
                self::fail('A lost transaction was committed.');
            } catch (ConnectionLost) {
            }
        }];
    }

    /** @param \Closure(Connection): void $end */
    #[DataProvider('endsOfALostTransaction')]
    public function testACallerEndsALostTransactionAsAnyOther(\Closure $end): void
    {
        $connection = $this->connectionThatDiesAtTheSecondStatement();
        $connection->beginTransaction();
        $connection->executeStatement('INSERT INTO songs VALUES (1)');
        foreach ([1, 2] as $try) {
            try {
                $connection->executeStatement('INSERT INTO songs VALUES (2)');
                self::fail('The statement ran outside of its transaction.');
            } catch (ConnectionLost) {
                self::assertTrue($connection->isTransactionActive(), 'Callers ask this before they roll back.');
            }
        }
        $end($connection);
        self::assertFalse($connection->isTransactionActive());
        $connection->transactional(static fn (): int|string => $connection->executeStatement('INSERT INTO songs VALUES (3)'));
    }

    private function connectionThatDiesAtTheSecondStatement(): Connection
    {
        $dying = $this->createStub(Driver\Connection::class);
        $statements = 0;
        $dying->method('exec')->willReturnCallback(static function (string $sql) use (&$statements): int {
            return !str_starts_with($sql, 'INSERT') || ++$statements === 1 ? 1
                : throw new class(self::PREFIX . 'could not receive data from server: Connection timed out', 'HY000', 7) extends AbstractException {};
        });
        $alive = $this->createStub(Driver\Connection::class);
        $alive->method('exec')->willReturn(1);
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::exactly(2))->method('connect')->willReturn($dying, $alive);
        $driver->method('getDatabasePlatform')->willReturn(new BaanderPostgreSQLPlatform());
        $driver->method('getExceptionConverter')->willReturn(new ExceptionConverter());

        return new BaanderConnection([], new BaanderDriverMiddleware()->wrap($driver));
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
