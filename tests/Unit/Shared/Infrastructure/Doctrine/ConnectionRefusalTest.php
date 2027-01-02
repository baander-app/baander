<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Platform\ConnectionRefusal;
use Doctrine\DBAL\Driver\Exception as DriverFault;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The texts are those of PostgreSQL 18 and of the pooler in Baander's image, each behind SQLSTATE 08006. */
final class ConnectionRefusalTest extends TestCase
{
    /** @return iterable<string,array{?ConnectionRefusal,string}> */
    public static function answers(): iterable
    {
        yield 'a wrong password' => [ConnectionRefusal::Password, 'FATAL:  password authentication failed for user "baander"'];
        yield 'a wrong password at the pooler' => [ConnectionRefusal::Password, 'FATAL:  SASL authentication failed'];
        yield 'an unknown database' => [ConnectionRefusal::Database, 'FATAL:  database "nowhere" does not exist'];
        yield 'an unknown database at the pooler' => [ConnectionRefusal::Database, 'FATAL:  no such database: nowhere'];
        yield 'an unknown role' => [ConnectionRefusal::Role, 'FATAL:  role "nobody" does not exist'];
        yield 'a role that may not log in' => [ConnectionRefusal::Role, 'FATAL:  role "baander_control" is not permitted to log in'];
        yield 'an address without an entry' => [ConnectionRefusal::Address, 'FATAL:  no pg_hba.conf entry for host "172.20.0.4", user "baander", database "baander", no encryption'];
        yield 'a stopped server' => [null, "Connection refused\n\tIs the server running on that host and accepting TCP/IP connections?"];
        yield 'a server that starts' => [null, 'FATAL:  the database system is starting up'];
        yield 'a full server' => [null, 'FATAL:  sorry, too many clients already'];
        yield 'the queue of the pooler' => [null, "FATAL:  query_wait_timeout\nserver closed the connection unexpectedly"];
        yield 'a closed database' => [null, 'FATAL:  database "baander" is not currently accepting connections'];
    }

    #[DataProvider('answers')]
    public function testOnlyARefusalForGoodCounts(?ConnectionRefusal $refusal, string $text): void
    {
        $fault = new class ('SQLSTATE[08006] [7] connection to server at "db.baander.app" (172.20.0.3), port 5432 failed: ' . $text) extends \Exception implements DriverFault {
            public function getSQLState(): string
            {
                return '08006';
            }
        };
        self::assertSame($refusal, ConnectionRefusal::of(new ConnectionException($fault, null)));
        self::assertNull(ConnectionRefusal::of(new \RuntimeException($text)), 'Only an error of the connection counts.');
    }
}
