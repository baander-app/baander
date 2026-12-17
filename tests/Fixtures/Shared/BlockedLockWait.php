<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use Doctrine\DBAL\Connection;

/**
 * Waits for a race test's child session to wait on a lock that one named session holds. A wait
 * behind any other session, such as an autovacuum worker truncating a table the child touches,
 * is not the race under test, so only a child whose pg_blocking_pids() names the holder counts.
 */
final class BlockedLockWait
{
    /**
     * Returns the child's backend process ID and the type of the lock it waits on once the backend
     * $holderPid blocks it: "transactionid" or "tuple" for a row the holder changed or locked. When
     * the wait does not appear, the failure names the sessions that block the child instead, by
     * backend type and query, or quotes the child's output when it ended. The deadline sits below
     * the children's 10-second lock_timeout, so a child waiting behind another session still waits
     * when the failure names its blockers.
     *
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array{pid: int, waitsOn: string}
     */
    public static function await(Connection $observer, array $child, int $holderPid): array
    {
        $deadline = microtime(true) + 5;
        do {
            $observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $waiting = $observer->fetchAssociative(
                'SELECT activity.pid, waiting.locktype FROM pg_stat_activity activity'
                . ' JOIN pg_locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted'
                . ' WHERE activity.application_name = ? AND ? = ANY(pg_blocking_pids(activity.pid))',
                [$child['application'], $holderPid],
            );
            if ($waiting !== false) {
                return ['pid' => (int) $waiting['pid'], 'waitsOn' => (string) $waiting['locktype']];
            }
            if (!proc_get_status($child['process'])['running']) {
                rewind($child['output']);

                throw new \RuntimeException(sprintf('The child ended without waiting on session %d: %s', $holderPid, stream_get_contents($child['output'])));
            }
            usleep(1000);
        } while (microtime(true) < $deadline);

        throw new \RuntimeException(sprintf('The child did not wait on session %d; it is blocked by %s.', $holderPid, self::blockers($observer, $child['application'])));
    }

    private static function blockers(Connection $observer, string $application): string
    {
        $observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
        $blockers = $observer->fetchAllAssociative(
            'SELECT blocker.pid, blocker.backend_type, blocker.query FROM pg_stat_activity child'
            . ' CROSS JOIN LATERAL unnest(pg_blocking_pids(child.pid)) AS blocking(pid)'
            . ' JOIN pg_stat_activity blocker ON blocker.pid = blocking.pid'
            . ' WHERE child.application_name = ?',
            [$application],
        );

        return $blockers === [] ? 'no session' : json_encode($blockers, JSON_THROW_ON_ERROR);
    }
}
