<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

/**
 * Locks the Transcode rows a user's deletion cascades to: the runtime rows and disc menu sessions,
 * then the sessions, then the jobs. The cascade runs after the DELETE has locked the user's row,
 * and deletes the sessions and jobs before their runtime rows. Two writers hold such a row and then
 * wait on one the deletion has already locked: a media worker holds a runtime row FOR UPDATE and then
 * updates its job or session, and the user's own start or disc menu open holds the sessions and
 * menus that give way and then inserts a row whose foreign key takes FOR KEY SHARE on the user's
 * row. With these rows locked first, the deletion waits for either writer while it holds nothing
 * the writer needs. Starts, controls and the worker lock a runtime row before its job or session,
 * and a session before its job.
 *
 * The runtime rows and the menus are locked one at a time in one session ID order, a runtime row
 * at the ID of its session: the order in which a start or a menu open locks the user's sessions
 * that give way, and a playback control the runtime rows of a client's tiers. PostgreSQL refuses
 * FOR UPDATE on a UNION, so one read orders both and each row is locked by its own statement. The
 * sessions and the jobs follow, each in one statement in ID order; the sort runs below the row
 * locking, so the rows are locked in that order.
 *
 * SQL because DQL has neither FOR UPDATE OF nor UNION, and the runtime rows are not mapped. FOR
 * UPDATE is the mode the cascade's DELETE takes. Every column compared to the user or the job
 * leads an index.
 */
final readonly class TranscodeAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    private const string USER_JOBS = 'SELECT job.id FROM transcode_jobs job WHERE job.owner_user_id = :user';

    /** The user's runtime rows and disc menus, each at the ID of its session, in that order. */
    private const string HELD_IN_SESSION_ORDER = 'SELECT runtime.session_id AS position, runtime.job_id FROM transcode_runtime_state runtime'
        . ' WHERE runtime.job_id IN (' . self::USER_JOBS . ')'
        . ' OR runtime.session_id IN (SELECT session.id FROM transcode_sessions session WHERE session.user_id = :user)'
        . ' UNION ALL SELECT menu.id, NULL FROM disc_menu_sessions menu WHERE menu.owner_user_id = :user'
        . ' ORDER BY position';

    public function __construct(private Connection $connection)
    {
    }

    public function lockFor(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Lock a user\'s transcodes inside the transaction that deletes the user.');
        }

        $user = ['user' => $userId->toString()];
        foreach ($this->connection->fetchAllAssociative(self::HELD_IN_SESSION_ORDER, $user) as $row) {
            $this->lockHeld($row);
        }
        // The sessions of the user's jobs go with the jobs, whoever started them.
        $this->connection->executeQuery(
            'SELECT session.id FROM transcode_sessions session'
            . ' WHERE session.user_id = :user OR session.job_id IN (' . self::USER_JOBS . ')'
            . ' ORDER BY session.id FOR UPDATE OF session',
            $user,
        )->free();
        $this->connection->executeQuery(self::USER_JOBS . ' ORDER BY job.id FOR UPDATE OF job', $user)->free();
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
