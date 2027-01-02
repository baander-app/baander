<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Baander\Deployment\Database\MigrationProgress;
use PgSql\Connection;
use PHPUnit\Framework\TestCase;

/** What PostgreSQL itself says about a session that carries the name of the migrations. */
final class MigrationProgressTest extends TestCase
{
    private const int LOCK = 2_027_010_209;
    /** Only a session that hangs reaches it. */
    private const int LONGEST_SECONDS = 60;

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            pg_cancel_query($connection);
            pg_close($connection);
        }
    }

    public function testTheOperatorReadsWhatTheMigrationsWaitForAndWhatTheyWorkOn(): void
    {
        $observer = $this->connect('baander.app-observer');
        self::assertStringEndsWith('They have no session in PostgreSQL at the moment.', $this->report($observer));

        $backup = $this->connect('baander.app-backup');
        pg_query($backup, 'BEGIN');
        pg_query($backup, 'SELECT pg_advisory_xact_lock(' . self::LOCK . ')');
        $migration = $this->connect(MigrationProgress::SESSION['PGAPPNAME']);
        pg_query($migration, 'BEGIN');
        self::assertTrue(pg_send_query($migration, "SELECT\n    pg_advisory_xact_lock(" . self::LOCK . ')'));
        $this->await($observer, "SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND NOT granted AND pid = " . pg_get_pid($migration));
        self::assertStringEndsWith(
            'they have waited for a lock of session ' . pg_get_pid($backup) . ' (baander.app-backup), whose transaction began less than a minute ago.'
            . ' The waiting statement: "SELECT pg_advisory_xact_lock(' . self::LOCK . ')".',
            $this->report($observer),
        );

        pg_query($backup, 'COMMIT');
        self::finish($migration);
        self::assertStringContainsString('has waited for the migration program', $this->report($observer));

        self::assertTrue(pg_send_query($migration, 'SELECT pg_sleep(' . 2 * self::LONGEST_SECONDS . ')'));
        $this->await($observer, "SELECT 1 FROM pg_stat_activity WHERE wait_event = 'PgSleep' AND pid = " . pg_get_pid($migration));
        self::assertStringEndsWith('PostgreSQL has worked for less than a minute on this statement: "SELECT pg_sleep(' . 2 * self::LONGEST_SECONDS . ')".', $this->report($observer));
    }

    private function connect(string $application): Connection
    {
        $url = parse_url((string) getenv('OUTBOX_TEST_DATABASE_URL'));
        self::assertIsArray($url);
        $parameters = ['host' => $url['host'] ?? '', 'port' => (string) ($url['port'] ?? 5432), 'dbname' => ltrim($url['path'] ?? '', '/'),
            'user' => rawurldecode($url['user'] ?? ''), 'password' => rawurldecode($url['pass'] ?? ''), 'application_name' => $application];
        $assignment = static fn (string $name, string $value): string => $name . "='" . addcslashes($value, "'\\") . "'";
        $assignments = array_map($assignment, array_keys($parameters), $parameters);
        $connection = pg_connect(implode(' ', $assignments), PGSQL_CONNECT_FORCE_NEW);
        self::assertInstanceOf(Connection::class, $connection);

        return $this->connections[] = $connection;
    }

    private function report(Connection $observer): string
    {
        $lines = [];
        new MigrationProgress(static function (string $sql) use ($observer): ?array {
            self::assertTrue(pg_send_query($observer, $sql));
            $row = null;
            while (($result = pg_get_result($observer)) !== false) {
                self::assertSame('', pg_result_error($result));
                $value = pg_num_rows($result) === 1 ? pg_fetch_result($result, 0, 0) : null;
                $row = is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $row;
            }

            return is_array($row) ? $row : null;
        }, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        })->report(600);
        self::assertCount(1, $lines);

        return $lines[0];
    }

    private function await(Connection $observer, string $condition): void
    {
        $deadline = microtime(true) + self::LONGEST_SECONDS;
        do {
            self::assertLessThan($deadline, microtime(true), 'PostgreSQL never reported: ' . $condition);
            usleep(1000);
            $result = pg_query($observer, $condition);
            self::assertNotFalse($result);
        } while (pg_num_rows($result) === 0);
    }

    private static function finish(Connection $connection): void
    {
        while (($result = pg_get_result($connection)) !== false) {
            self::assertSame('', pg_result_error($result));
        }
    }
}
