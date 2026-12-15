<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

/**
 * Locks the transcode rows a user's deletion cascades to: the runtime rows, then the sessions,
 * then the jobs. The cascade deletes the user's sessions and jobs before their runtime rows, while
 * a media worker holds a runtime row FOR UPDATE and then updates its job or session; with the
 * runtime rows locked first, the deletion waits for that worker at the runtime row and holds no
 * row it writes. Starts, controls and the worker lock a runtime row before its job or session, and
 * a session before its job.
 *
 * SQL because DQL has no FOR UPDATE OF and the runtime rows are not mapped. Each statement locks
 * in one order: the runtime rows by session ID, the order in which a playback control or a start
 * that ends the user's held sessions locks the runtime rows through their sessions, and the
 * sessions and jobs by ID. The sort runs below the row locking, so the rows are locked in that
 * order. FOR UPDATE is the mode the cascade's DELETE takes. Every column compared to the user or
 * the job leads an index.
 */
final readonly class TranscodeAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    private const string USER_JOBS = 'SELECT job.id FROM transcode_jobs job WHERE job.owner_user_id = :user';

    public function __construct(private Connection $connection)
    {
    }

    public function lockFor(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Lock a user\'s transcodes inside the transaction that deletes the user.');
        }

        $user = ['user' => $userId->toString()];
        $this->connection->executeQuery(
            'SELECT runtime.job_id FROM transcode_runtime_state runtime'
            . ' WHERE runtime.job_id IN (' . self::USER_JOBS . ')'
            . ' OR runtime.session_id IN (SELECT session.id FROM transcode_sessions session WHERE session.user_id = :user)'
            . ' ORDER BY runtime.session_id FOR UPDATE OF runtime',
            $user,
        )->free();
        // The sessions of the user's jobs go with the jobs, whoever started them.
        $this->connection->executeQuery(
            'SELECT session.id FROM transcode_sessions session'
            . ' WHERE session.user_id = :user OR session.job_id IN (' . self::USER_JOBS . ')'
            . ' ORDER BY session.id FOR UPDATE OF session',
            $user,
        )->free();
        $this->connection->executeQuery(self::USER_JOBS . ' ORDER BY job.id FOR UPDATE OF job', $user)->free();
    }
}
