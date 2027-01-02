<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use Doctrine\DBAL\Connection;

/**
 * Waits for a race test's child session to wait on a lock that a session of the test holds. A
 * wait behind any other session, such as an autovacuum worker that vacuums or truncates a table
 * the child touches, is not the race under test, so a wait counts only when pg_blocking_pids()
 * names the session the test expects. The child may work for as long as it runs: on a busy machine
 * the hash of a password alone can take many seconds. A wait behind another session ends with the
 * child's own lock_timeout, and the failure names the child's last wait and who blocked it.
 *
 * pg_locks and pg_blocking_pids() read the lock table separately, so one reading can pair the
 * lock of a wait that has just ended with the blockers of the next one. A wait counts only when
 * two consecutive readings show it on the same lock.
 *
 * @phpstan-type Child array{process: resource|WorkerChildProcess, output: resource, application: string}
 * @phpstan-type Blocker array{pid: int, backend_type: ?string, application_name: ?string, query: ?string}
 * @phpstan-type LockWait array{pid: int, locktype: string, mode: string, relation: ?string, lock: string, rowTable: ?string, rowVersion: ?string, blockers: list<Blocker>}
 */
final class BlockedLockWait
{
    /** Only a child that hangs reaches it. */
    public const int LONGEST_SECONDS = 180;

    /**
     * Returns the child's backend process ID and the type of the lock it waits on once the backend
     * $holderPid blocks it: "transactionid" or "tuple" for a row the holder changed or locked.
     *
     * @param Child $child
     *
     * @return array{pid: int, waitsOn: string}
     */
    public static function await(Connection $observer, array $child, int $holderPid): array
    {
        $counts = static fn (array $wait): bool => in_array($holderPid, array_column($wait['blockers'], 'pid'), true);
        $wait = self::wait($observer, $child, $counts, 'session ' . $holderPid);

        return ['pid' => $wait['pid'], 'waitsOn' => $wait['locktype']];
    }

    /**
     * Returns the child's backend process ID and the type of the lock it waits on once a session
     * of the test blocks it, whichever that is: "advisory" for a key, "transactionid" or "tuple"
     * for a row. A session of the test is a client backend the test role sees: each disposable
     * stack runs one test file at a time against its own database, so its client backends are the
     * test's connections and children. Autovacuum workers and the server's other processes are not
     * client backends, and the test role, which lacks pg_read_all_stats, sees their backend type as
     * null.
     *
     * @param Child $child
     *
     * @return array{pid: int, waitsOn: string}
     */
    public static function awaitTestSession(Connection $observer, array $child): array
    {
        $wait = self::wait($observer, $child, self::heldByTest(...), 'a session of the test');

        return ['pid' => $wait['pid'], 'waitsOn' => $wait['locktype']];
    }

    /**
     * Polls until $counts accepts the child's wait in two consecutive readings and returns that
     * wait, or null once the child has ended. A wait on a row carries the table and the row version
     * the child holds a tuple lock on while it waits, read in the same lock-table snapshot.
     *
     * @param Child                    $child
     * @param callable(LockWait): bool $counts
     * @param string                   $expected names what $counts accepts, for the failure
     * @param ?LockWait                $seen     the child's last wait, also when it does not count
     *
     * @param-out ?LockWait $seen
     *
     * @return ?LockWait
     */
    public static function waitOrExit(Connection $observer, array $child, callable $counts, string $expected, ?array &$seen = null): ?array
    {
        $deadline = microtime(true) + self::LONGEST_SECONDS;
        $seen = null;
        $counted = null;
        do {
            $wait = self::read($observer, $child['application']);
            if ($wait !== null && $counts($wait)) {
                if ($counted === self::identity($wait)) {
                    return $wait;
                }
                $counted = self::identity($wait);
            } else {
                $counted = null;
            }
            // A wait that ends between the two readings of the lock table has no blockers any more.
            if ($wait !== null && ($seen === null || $wait['blockers'] !== [])) {
                $seen = $wait;
            }
            if (!self::running($child['process'])) {
                return null;
            }
            usleep(1000);
        } while (microtime(true) < $deadline);

        throw self::missed(sprintf('did not wait on %s in %d s', $expected, self::LONGEST_SECONDS), $seen, $child);
    }

    /**
     * @param Child                    $child
     * @param callable(LockWait): bool $counts
     *
     * @return LockWait
     */
    private static function wait(Connection $observer, array $child, callable $counts, string $expected): array
    {
        $seen = null;

        return self::waitOrExit($observer, $child, $counts, $expected, $seen)
            ?? throw self::missed('ended without waiting on ' . $expected, $seen, $child);
    }

    /** @param LockWait $wait */
    public static function heldByTest(array $wait): bool
    {
        return array_any($wait['blockers'], static fn (array $blocker): bool => $blocker['backend_type'] === 'client backend');
    }

    /**
     * The lock type, mode and relation of the wait, and the sessions that block it.
     *
     * @param LockWait $wait
     */
    public static function describe(array $wait): string
    {
        $hidden = array_any($wait['blockers'], static fn (array $blocker): bool => $blocker['backend_type'] === null);

        return sprintf(
            '%s %s%s, blocked by %s%s',
            $wait['locktype'],
            $wait['mode'],
            $wait['relation'] === null ? '' : ' on ' . $wait['relation'],
            json_encode($wait['blockers'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $hidden ? ' (a null backend_type is a session the test role cannot see, such as an autovacuum worker)' : '',
        );
    }

    /** @return ?LockWait */
    private static function read(Connection $observer, string $application): ?array
    {
        $observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
        // Each reference to pg_locks reads the lock table anew, so the wait and the tuple lock
        // of the row it waits for come from one materialized read.
        $row = $observer->fetchAssociative(
            <<<'SQL'
                WITH locks AS MATERIALIZED (SELECT * FROM pg_locks)
                SELECT activity.pid, waiting.locktype, waiting.mode, CAST(CAST(waiting.relation AS regclass) AS text) AS relation,
                    concat_ws(' ', waiting.locktype, waiting.database, waiting.relation, waiting.page, waiting.tuple, waiting.virtualxid,
                        waiting.transactionid, waiting.classid, waiting.objid, waiting.objsubid, waiting.mode) AS lock,
                    row_table.relname AS row_table, format('(%s,%s)', tuple.page, tuple.tuple) AS row_version,
                    (
                        SELECT json_agg(json_build_object(
                            'pid', blocking.pid, 'backend_type', blocker.backend_type,
                            'application_name', blocker.application_name, 'query', left(blocker.query, 200)
                        ) ORDER BY blocking.pid)
                        FROM unnest(pg_blocking_pids(activity.pid)) AS blocking(pid)
                        LEFT JOIN pg_stat_activity blocker ON blocker.pid = blocking.pid
                    ) AS blockers
                FROM pg_stat_activity activity
                JOIN locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted
                LEFT JOIN locks tuple ON tuple.pid = activity.pid AND tuple.locktype = 'tuple'
                LEFT JOIN pg_class row_table ON row_table.oid = tuple.relation
                WHERE activity.application_name = ?
                LIMIT 1
                SQL,
            [$application],
        );
        if ($row === false) {
            return null;
        }
        $rowTable = self::nullableString($row['row_table']);

        return [
            'pid' => (int) $row['pid'],
            'locktype' => (string) $row['locktype'],
            'mode' => (string) $row['mode'],
            'relation' => self::nullableString($row['relation']),
            'lock' => (string) $row['lock'],
            'rowTable' => $rowTable,
            'rowVersion' => $rowTable === null ? null : (string) $row['row_version'],
            'blockers' => self::blockers($row['blockers']),
        ];
    }

    /** @return list<Blocker> */
    private static function blockers(mixed $json): array
    {
        $blockers = is_string($json) ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : [];

        return array_map(
            static fn (array $blocker): array => [
                'pid' => (int) $blocker['pid'],
                'backend_type' => self::nullableString($blocker['backend_type']),
                'application_name' => self::nullableString($blocker['application_name']),
                'query' => self::nullableString($blocker['query']),
            ],
            array_values(is_array($blockers) ? $blockers : []),
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /** @param LockWait $wait */
    private static function identity(array $wait): string
    {
        return $wait['pid'] . ' ' . $wait['lock'];
    }

    /** @param resource|WorkerChildProcess $process */
    private static function running(mixed $process): bool
    {
        return $process instanceof WorkerChildProcess
            ? $process->poll(hrtime(true) / 1e9)
            : proc_get_status($process)['running'];
    }

    /**
     * @param ?LockWait $seen
     * @param Child     $child
     */
    private static function missed(string $what, ?array $seen, array $child): \RuntimeException
    {
        return new \RuntimeException(sprintf(
            'The child %s; %s. Its output: %s',
            $what,
            $seen === null ? 'it waited on no lock' : 'its last wait was ' . self::describe($seen),
            self::output($child),
        ));
    }

    /** @param Child $child */
    private static function output(array $child): string
    {
        rewind($child['output']);

        return (string) stream_get_contents($child['output']);
    }
}
