<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Locks the Transcode rows that the DELETE of a user's or a video's row cascades to: the runtime rows and disc
 * menu sessions, then the sessions, then the jobs. The cascade deletes the sessions and jobs before their
 * runtime rows, while a media worker holds a runtime row FOR UPDATE and then updates its job or session. Starts,
 * controls and the worker lock a runtime row before its job or session, and a session before its job.
 *
 * The runtime rows and the menus are locked one at a time in one session ID order, a runtime row
 * at the ID of its session: the order in which a start or a menu open locks the user's sessions
 * that give way, and a playback control the runtime rows of a client's tiers. PostgreSQL refuses
 * FOR UPDATE on a UNION, so one read orders both and each row is locked by its own statement. The
 * sessions and the jobs follow, each in one statement in ID order; the sort runs below the row
 * locking, so the rows are locked in that order.
 *
 * SQL because DQL has neither FOR UPDATE OF nor UNION, and the runtime rows are not mapped. FOR
 * UPDATE is the mode the cascade's DELETE takes.
 */
final readonly class TranscodeDeletionLock
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param string                             $jobs       condition on the row `job`; every column it compares leads an index
     * @param string                             $sessions   the same on the row `session`
     * @param string                             $menus      the same on the row `menu`
     * @param array<string, string|list<string>> $parameters
     * @param array<string, ArrayParameterType>  $types
     */
    public function lock(string $jobs, string $sessions, string $menus, array $parameters, array $types = []): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Lock transcodes inside the transaction that deletes their user or video.');
        }

        $jobIds = "SELECT job.id FROM transcode_jobs job WHERE {$jobs}";
        $held = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT runtime.session_id AS position, runtime.job_id FROM transcode_runtime_state runtime
                WHERE runtime.job_id IN ({$jobIds}) OR runtime.session_id IN (SELECT session.id FROM transcode_sessions session WHERE {$sessions})
                UNION ALL SELECT menu.id, NULL FROM disc_menu_sessions menu WHERE {$menus}
                ORDER BY position
                SQL,
            $parameters,
            $types,
        );
        foreach ($held as $row) {
            $this->lockHeld($row);
        }
        // A session goes with its job, whoever started it.
        $this->connection->executeQuery(
            "SELECT session.id FROM transcode_sessions session WHERE {$sessions} OR session.job_id IN ({$jobIds}) ORDER BY session.id FOR UPDATE OF session",
            $parameters,
            $types,
        )->free();
        $this->connection->executeQuery("{$jobIds} ORDER BY job.id FOR UPDATE OF job", $parameters, $types)->free();
    }

    /** @param array<string, mixed> $row a runtime row by its job, or a disc menu by its ID */
    private function lockHeld(array $row): void
    {
        [$statement, $key] = $row['job_id'] === null
            ? ['SELECT 1 FROM disc_menu_sessions WHERE id = ? FOR UPDATE', $row['position']]
            : ['SELECT 1 FROM transcode_runtime_state WHERE job_id = ? FOR UPDATE', $row['job_id']];
        $this->connection->executeQuery($statement, [$key])->free();
    }
}
