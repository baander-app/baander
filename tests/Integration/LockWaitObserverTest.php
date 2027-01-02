<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\RetagLockRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * The lock-wait observers of the race tests count a child's wait only when a session of the test
 * blocks it. A child that first waits behind an autovacuum worker, which is not a client backend,
 * is still watched until it waits on the row the test holds, and a wait that never counts fails
 * with the lock and the sessions that block it.
 *
 * The autovacuum case waits for the server's own autovacuum round, which visits a database once
 * per autovacuum_naptime (60 s by default), so it takes up to about a minute.
 */
final class LockWaitObserverTest extends TestCase
{
    private const string HOLD = 'SELECT id FROM held WHERE id = 1 FOR UPDATE';

    private Connection $observer;
    private Connection $gate;
    private string $schema;

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'lock_wait_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->observer->executeStatement('CREATE TABLE held (id integer PRIMARY KEY)');
        $this->observer->executeStatement('INSERT INTO held (id) VALUES (1)');
        $this->gate = ArtistImportIdentityRace::connect($this->schema, 'lock_wait_gate');
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
            proc_close($child['process']);
            fclose($child['output']);
        }
        if (isset($this->gate)) {
            while ($this->gate->isTransactionActive()) {
                $this->gate->rollBack();
            }
            $this->gate->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    public function testAWaitBehindAnAutovacuumWorkerIsPassedOverForTheRowTheTestHolds(): void
    {
        $worker = $this->autovacuumOfASlowlyVacuumedTable();
        $this->gate->beginTransaction();
        $this->gate->fetchOne(self::HOLD);

        // The table lock conflicts with the worker's; after deadlock_timeout the child's backend
        // cancels the worker, takes the lock and goes on to the row.
        $child = $this->start('LOCK TABLE vacuumed IN SHARE UPDATE EXCLUSIVE MODE', self::HOLD);
        [$locktype, $blockers] = $this->firstWait($child);
        self::assertSame(['relation', [$worker]], [$locktype, array_keys($blockers)], 'The child first waits behind the worker alone.');
        self::assertNotSame('client backend', $blockers[$worker], 'The worker is not a client backend.');
        $wait = RetagLockRace::awaitLockWait($this->observer, $child);
        $this->gate->rollBack();

        self::assertSame('transactionid', $wait['waitsOn'], 'The observer answers the wait on the row the gate holds.');
        // finish() closes the child.
        $this->children = [];
        self::assertSame(['done' => true], ArtistImportIdentityRace::finish($child));
    }

    public function testAWaitThatNeverCountsFailsWithTheLockAndTheSessionsThatBlockIt(): void
    {
        $gatePid = (int) $this->gate->fetchOne('SELECT pg_backend_pid()');
        $observerPid = (int) $this->observer->fetchOne('SELECT pg_backend_pid()');
        // pg_stat_activity shows a session's latest statement.
        $this->gate->beginTransaction();
        $this->gate->fetchOne(self::HOLD);

        $child = $this->start("SET lock_timeout = '200ms'", self::HOLD);
        try {
            BlockedLockWait::await($this->observer, $child, $observerPid);
            self::fail('The child waits on the gate, not on the observer.');
        } catch (\RuntimeException $timeout) {
            $message = $timeout->getMessage();
        }

        self::assertStringContainsString('its last wait was transactionid ShareLock, blocked by ', $message);
        self::assertStringContainsString(
            json_encode(['pid' => $gatePid, 'backend_type' => 'client backend', 'application_name' => 'lock_wait_gate', 'query' => self::HOLD], JSON_THROW_ON_ERROR),
            $message,
        );
    }

    /**
     * Creates a table whose dead rows draw autovacuum and whose vacuum the cost settings slow to
     * many seconds, and waits for a worker to vacuum it.
     *
     * @return int the worker's process ID
     */
    private function autovacuumOfASlowlyVacuumedTable(): int
    {
        // A connection that ends flushes its table statistics, which autovacuum reads.
        $filler = ArtistImportIdentityRace::connect($this->schema);
        $filler->executeStatement(
            'CREATE TABLE vacuumed (id integer PRIMARY KEY, padding text NOT NULL) WITH (autovacuum_vacuum_threshold = 0,'
            . ' autovacuum_vacuum_scale_factor = 0, autovacuum_vacuum_cost_delay = 100, autovacuum_vacuum_cost_limit = 1)',
        );
        $filler->executeStatement("INSERT INTO vacuumed (id, padding) SELECT n, repeat('x', 200) FROM generate_series(1, 20000) AS n");
        $filler->executeStatement('DELETE FROM vacuumed WHERE id % 2 = 0');
        $filler->close();

        $deadline = microtime(true) + 150;
        do {
            $this->observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $worker = $this->observer->fetchOne(
                'SELECT held_lock.pid FROM pg_locks held_lock LEFT JOIN pg_stat_activity activity ON activity.pid = held_lock.pid'
                . " WHERE held_lock.relation = CAST('vacuumed' AS regclass) AND held_lock.granted AND held_lock.mode = 'ShareUpdateExclusiveLock'"
                . " AND activity.backend_type IS DISTINCT FROM 'client backend'",
            );
            if ($worker !== false) {
                return (int) $worker;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        self::fail('No autovacuum worker vacuumed the table within 150 s.');
    }

    /**
     * The type of the child's first lock wait and the sessions that block it, each with the backend
     * type the test role sees.
     *
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array{0: string, 1: array<int, ?string>}
     */
    private function firstWait(array $child): array
    {
        $deadline = microtime(true) + 5;
        do {
            $this->observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $blockers = $this->observer->fetchAllAssociative(
                'SELECT waiting.locktype, blocker.pid, blocker.backend_type FROM pg_stat_activity activity'
                . ' JOIN pg_locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted'
                . ' CROSS JOIN LATERAL unnest(pg_blocking_pids(activity.pid)) AS blocking(pid)'
                . ' JOIN pg_stat_activity blocker ON blocker.pid = blocking.pid'
                . ' WHERE activity.application_name = ?',
                [$child['application']],
            );
            if ($blockers !== []) {
                return [
                    (string) $blockers[0]['locktype'],
                    array_column($blockers, 'backend_type', 'pid'),
                ];
            }
            usleep(1000);
        } while (microtime(true) < $deadline);

        self::fail('The child did not wait on a lock.');
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(string ...$statements): array
    {
        $application = 'lock_wait_child_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the child\'s output.');
        }
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Shared/lock-wait-child.php', $this->schema, $application, json_encode($statements, JSON_THROW_ON_ERROR)],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the child.');
        }
        $child = ['process' => $process, 'output' => $output, 'application' => $application];
        $this->children[] = $child;

        return $child;
    }
}
