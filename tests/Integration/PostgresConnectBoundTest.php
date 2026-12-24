<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A pdo_pgsql connect to an address that does not answer ends within libpq's
 * tcp_user_timeout, on DoctrineBundle's connection and on a dedicated one, in a process that
 * loads the swoole extension, where pdo_pgsql does not apply connect_timeout. An open
 * connection probes its peer, so a wait for a result ends too once the host is gone.
 *
 * The address is a loopback listener whose accept queue is full: the kernel drops every
 * further SYN, as nothing answers at a stopped container's address, so the connect stays in
 * SYN_SENT until the bound ends it.
 */
final class PostgresConnectBoundTest extends KernelTestCase
{
    /** Covers scheduling; the kernel ends the connect at the bound, not at a later SYN retransmit. */
    private const float MARGIN_SECONDS = 2.0;

    /** @var list<resource> */
    private array $listener = [];

    protected function tearDown(): void
    {
        array_map(fclose(...), $this->listener);
        $this->listener = [];
        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testTheApplicationConnectionEndsAConnectThatGetsNoAnswerWithinTheBound(): void
    {
        $this->assertConnectEndsWithinTheBound(DriverManager::getConnection($this->silentParams(), $this->applicationConnection()->getConfiguration()));
    }

    public function testADedicatedConnectionEndsAConnectThatGetsNoAnswerWithinTheBound(): void
    {
        $this->assertConnectEndsWithinTheBound(DedicatedConnectionFactory::fromParams($this->silentParams()));
    }

    public function testAnOpenConnectionProbesItsPeerAfterTheIdleBound(): void
    {
        $params = $this->applicationConnection()->getParams();
        unset($params['dama.connection_key']);
        $before = self::socketInodes();

        $connection = DedicatedConnectionFactory::fromParams($params);
        $connection->executeQuery('SELECT 1');
        $opened = array_diff(self::socketInodes(), $before);
        self::assertCount(1, $opened);
        $timers = self::keepaliveTimers();
        $inode = array_first($opened);

        self::assertArrayHasKey($inode, $timers, 'The connection has no pending keepalive probe.');
        self::assertLessThanOrEqual(BaanderDriverMiddleware::KEEPALIVE_IDLE_SECONDS, $timers[$inode]);
        $connection->close();
    }

    /** @return list<string> the inodes of this process's open sockets */
    private static function socketInodes(): array
    {
        $links = array_map(static fn (string $fd): string => (string) @readlink($fd), glob('/proc/self/fd/*') ?: []);

        return preg_replace('/^socket:\[(\d+)]$|^.*$/', '$1', $links)
            |> array_filter(...)
            |> array_values(...);
    }

    /** @return array<string, float> seconds until the next keepalive probe, by socket inode */
    private static function keepaliveTimers(): array
    {
        $timers = [];
        foreach (['/proc/self/net/tcp', '/proc/self/net/tcp6'] as $table) {
            foreach (@file($table) ?: [] as $row) {
                // Column 5 is `timer:clock ticks left`, 02 the keepalive timer; the kernel reports 100 ticks a second.
                $columns = preg_split('/\s+/', trim($row));
                if (is_array($columns) && str_starts_with($columns[5] ?? '', '02:')) {
                    $timers[$columns[9]] = hexdec(substr($columns[5], 3)) / 100;
                }
            }
        }

        return $timers;
    }

    private function applicationConnection(): Connection
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /**
     * The application connection's parameters, aimed at a listener that never answers. Without
     * DAMA's key the static driver opens a connection instead of returning the test's own.
     *
     * @return array<string, mixed>
     */
    private function silentParams(): array
    {
        $server = stream_socket_server(
            'tcp://127.0.0.1:0',
            $errorCode,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 0]]),
        );
        self::assertIsResource($server, $error);
        $address = stream_socket_get_name($server, false);
        self::assertIsString($address);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        // With a backlog of 0, this connection fills the accept queue.
        $filler = stream_socket_client('tcp://127.0.0.1:' . $port, $errorCode, $error, 2);
        self::assertIsResource($filler, $error);
        $this->listener = [$server, $filler];

        $params = $this->applicationConnection()->getParams();
        unset($params['dama.connection_key']);

        return ['host' => '127.0.0.1', 'port' => $port] + $params;
    }

    private function assertConnectEndsWithinTheBound(Connection $connection): void
    {
        self::assertTrue(extension_loaded('swoole'), 'Every Baander process loads the swoole extension; the bound is measured under it.');
        $bound = BaanderDriverMiddleware::TCP_USER_TIMEOUT_MILLISECONDS / 1000;
        $start = hrtime(true);
        try {
            $connection->executeQuery('SELECT 1');
            self::fail('A connect to a listener that never answers succeeded.');
        } catch (ConnectionException) {
        }
        $elapsed = (hrtime(true) - $start) / 1e9;

        // The kernel counts the bound from the SYN in whole jiffies, so it can end a few milliseconds short.
        self::assertGreaterThan($bound - 0.1, $elapsed, 'The connect ended before the bound, so nothing held it in SYN_SENT.');
        self::assertLessThan($bound + self::MARGIN_SECONDS, $elapsed);
    }
}
