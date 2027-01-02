<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use PHPUnit\Framework\TestCase;

/** PostgreSQL ends the connection in the middle of a transaction whose caller notes the error of one item and goes on. */
final class LostTransactionTest extends TestCase
{
    private Connection $connection;
    private Connection $other;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->connection = DedicatedConnectionFactory::fromUrl($url);
        $this->other = DedicatedConnectionFactory::fromUrl($url);
        $this->other->executeStatement('CREATE TABLE IF NOT EXISTS public.lost_transaction_items (name text)');
        $this->other->executeStatement('TRUNCATE public.lost_transaction_items');
    }

    protected function tearDown(): void
    {
        if (isset($this->other)) {
            $this->other->executeStatement('DROP TABLE IF EXISTS public.lost_transaction_items');
            $this->other->close();
            $this->connection->close();
        }
    }

    public function testNoItemAfterTheLossStays(): void
    {
        $noted = [];
        try {
            $this->connection->transactional(function () use (&$noted): void {
                foreach (['first', 'second', 'third', 'fourth'] as $name) {
                    try {
                        if ($name === 'second') {
                            $this->other->fetchOne('SELECT pg_terminate_backend(?, 5000)', [$this->connection->fetchOne('SELECT pg_backend_pid()')]);
                        }
                        $this->connection->executeStatement('INSERT INTO public.lost_transaction_items VALUES (?)', [$name]);
                    } catch (ConnectionLost) {
                        $noted[] = $name;
                    }
                }
            });
            self::fail('Part of a transaction was committed.');
        } catch (ConnectionLost) {
            self::assertSame(['second', 'third', 'fourth'], $noted);
        }
        self::assertSame([], $this->other->fetchFirstColumn('SELECT name FROM public.lost_transaction_items'));
        $this->connection->executeStatement("INSERT INTO public.lost_transaction_items VALUES ('later')");
        self::assertSame(['later'], $this->other->fetchFirstColumn('SELECT name FROM public.lost_transaction_items'));
    }
}
