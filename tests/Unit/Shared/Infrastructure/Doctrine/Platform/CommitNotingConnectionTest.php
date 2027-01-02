<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Infrastructure\Doctrine\Platform\CommitNotingConnection;
use App\Shared\Infrastructure\Doctrine\Platform\CommittedWork;
use Closure;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Statement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

#[RequiresPhpExtension('swoole')]
final class CommitNotingConnectionTest extends TestCase
{
    /** @return iterable<string, array{Closure(Connection): mixed, bool}> */
    public static function requests(): iterable
    {
        $inTransaction = static fn (string $end, string ...$statements): Closure => static function (Connection $connection) use ($end, $statements): void {
            $connection->beginTransaction();
            array_walk($statements, static fn (string $sql) => $connection->prepare($sql)->execute());
            $connection->{$end}();
        };

        yield 'a committed transaction that wrote' => [$inTransaction('commit', 'SELECT 1 FROM a FOR UPDATE', 'INSERT INTO a VALUES (1)'), true];
        yield 'a committed transaction that only read and locked' => [$inTransaction('commit', 'SELECT 1 FROM a FOR UPDATE', 'WITH b AS (SELECT 1 FROM a FOR NO KEY UPDATE) SELECT 1 FROM b'), false];
        yield 'a transaction that was rolled back' => [$inTransaction('rollBack', 'DELETE FROM a'), false];
        yield 'an open transaction' => [static function (Connection $connection): void {
            $connection->beginTransaction();
            $connection->exec('UPDATE a SET b = 1');
        }, false];
        yield 'a prepared statement outside a transaction' => [static fn (Connection $connection) => $connection->prepare('UPDATE a SET b = ?')->execute(), true];
        yield 'a plain statement outside a transaction' => [static fn (Connection $connection) => $connection->exec("\n  WITH c AS (DELETE FROM a RETURNING 1) SELECT count(*) FROM c"), true];
        yield 'a query that reads' => [static fn (Connection $connection) => $connection->query('SELECT updated_at FROM a'), false];
        yield 'a transaction that reads after one that was rolled back' => [static function (Connection $connection) use ($inTransaction): void {
            $inTransaction('rollBack', 'DELETE FROM a')($connection);
            $inTransaction('commit', 'SELECT 1')($connection);
        }, false];
    }

    /** @param Closure(Connection): mixed $request */
    #[DataProvider('requests')]
    public function testARequestKnowsWhetherItHasCommittedAChange(Closure $request, bool $committed): void
    {
        $known = null;
        $ofTheNext = null;
        $connection = new CommitNotingConnection($this->createStub(Connection::class));
        Coroutine\run(static function () use ($connection, $request, &$known, &$ofTheNext): void {
            Coroutine::create(static function () use ($connection, $request, &$known): void {
                $request($connection);
                $known = CommittedWork::exists();
            });
            Coroutine::create(static function () use (&$ofTheNext): void {
                $ofTheNext = CommittedWork::exists();
            });
        });

        self::assertSame($committed, $known);
        self::assertFalse($ofTheNext, 'The next request begins without it.');
    }

    public function testAStatementThatFailedHasCommittedNothing(): void
    {
        $statement = $this->createStub(Statement::class);
        $statement->method('execute')->willThrowException(new class('SQLSTATE[55P03]: Lock not available', '55P03') extends AbstractException {});
        $driver = $this->createStub(Connection::class);
        $driver->method('prepare')->willReturn($statement);
        $known = null;
        Coroutine\run(static function () use ($driver, &$known): void {
            try {
                new CommitNotingConnection($driver)->prepare('UPDATE a SET b = 1')->execute();
            } catch (AbstractException) {
                $known = CommittedWork::exists();
            }
        });

        self::assertFalse($known);
    }
}
