<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Infrastructure\Doctrine\Platform\BaanderExceptionConverter;
use App\Shared\Infrastructure\Doctrine\Platform\UnansweredQuery;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\API\PostgreSQL\ExceptionConverter;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnansweredQueryTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function errors(): iterable
    {
        yield 'a connection that the network ended' => ['HY000', 'SQLSTATE[HY000]: General error: 7 could not receive data from server: Connection timed out', true];
        yield 'libpq on a dead connection' => ['HY000', 'SQLSTATE[HY000]: General error: 7 no connection to the server', true];
        yield 'no server connection came free in the pooler' => ['HY000', 'SQLSTATE[HY000]: General error: 7 FATAL:  query_wait_timeout', true];
        yield 'nothing listens' => ['08006', 'SQLSTATE[08006] [7] connection to server at "db.baander.app", port 5432 failed: Connection refused', true];
        yield 'too many connections' => ['53300', 'FATAL:  sorry, too many clients already', true];
        yield 'the server stops' => ['57P01', 'FATAL:  terminating connection due to administrator command', true];
        yield 'the time limit of a statement' => ['57014', 'ERROR:  canceling statement due to statement timeout', true];
        yield 'the time limit of a lock' => ['55P03', 'ERROR:  canceling statement due to lock timeout', true];
        yield 'a deadlock' => ['40P01', 'ERROR:  deadlock detected', true];
        yield 'a wrong password' => ['08006', 'SQLSTATE[08006] [7] FATAL:  password authentication failed for user "baander"', false];
        yield 'a text that is no number' => ['22P02', 'ERROR:  invalid input syntax for type integer: "a"', false];
        yield 'a missing value' => ['23502', 'ERROR:  null value in column "id"', false];
        yield 'an error that a function raises' => ['P0001', 'ERROR:  raised', false];
        yield 'a damaged index' => ['XX002', 'ERROR:  index "users_pkey" contains unexpected zero page', false];
        yield 'a table that does not exist' => ['42P01', 'ERROR:  relation "queue" does not exist', false];
        yield 'an error without a state' => ['HY000', 'SQLSTATE[HY000]: General error: 7 unexpected', false];
    }

    #[DataProvider('errors')]
    public function testOnlyWhatIsListedCountsAsNoAnswer(string $state, string $message, bool $unanswered): void
    {
        $failure = new class($message, $state, 7) extends AbstractException {};
        $error = new BaanderExceptionConverter(new ExceptionConverter())->convert($failure, null);

        self::assertSame($unanswered, UnansweredQuery::caused($error));
        self::assertSame($unanswered, UnansweredQuery::caused(new \RuntimeException('The adapter failed.', previous: $error)));
    }

    /** Doctrine's own refusals and every other error say nothing about the database. */
    public function testAnErrorOfTheCodeIsAnAnswer(): void
    {
        self::assertFalse(UnansweredQuery::caused(CommitFailedRollbackOnly::new()));
        self::assertFalse(UnansweredQuery::caused(new \RuntimeException('could not receive data from server: Connection timed out')));
    }
}
