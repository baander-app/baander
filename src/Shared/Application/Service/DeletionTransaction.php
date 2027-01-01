<?php

declare(strict_types=1);

namespace App\Shared\Application\Service;

use App\Shared\Application\DTO\DeletionLimits;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\QueryTimeFault;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\DeletionLockInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Psr\Clock\ClockInterface;

/**
 * Runs the transaction of a deletion, which gives way to everybody else. When a lock is not free within moments, the
 * transaction rolls back, so that nobody waits for what it holds, and runs again after a pause, in which a web worker
 * answers other requests.
 *
 * PostgreSQL looks for a deadlock after a wait of one second (deadlock_timeout), so in a deadlock with a member's
 * transaction this one always ends first. The limit of a wait holds for one other transaction at a time, and a row
 * that many share goes from one to the next, so each statement has a limit of its own as well.
 *
 * A deletion of titles first takes its locks and answers with what then deletes. That part waits for hardly anybody,
 * but a slow database may need more time for it than its limit, and it gets twice as much in the next attempt.
 *
 * The deletion only reads and writes rows, which the rollback takes back, and loads the entities it changes itself,
 * because the rollback clears the entity manager.
 */
final readonly class DeletionTransaction
{
    private const int TURN_MILLISECONDS = 250;
    private const int LOCK_MILLISECONDS = 25;
    private const int LOCKING_MILLISECONDS = 500;
    private const int DELETING_MILLISECONDS = 1_000;

    /** An account locks and deletes all that it has with a few statements. */
    private const int ACCOUNT_LOCK_MILLISECONDS = 250;
    private const int ACCOUNT_STATEMENT_MILLISECONDS = 5_000;

    private const float PAUSE_SECONDS = 0.1;

    private const int PATIENCE_SECONDS = 60;

    public function __construct(
        private TransactionPortInterface $transaction,
        private DeletionLockInterface $lock,
        private SleeperInterface $sleeper,
        private ClockInterface $clock,
    ) {
    }

    /**
     * For what goes before a deletion of titles and holds nothing while it waits, so that it can wait longer.
     *
     * @template T
     * @param callable(): T $preparation
     * @param-immediately-invoked-callable $preparation
     * @return T
     *
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another transaction was in the way all the time
     */
    public function beforeTitles(callable $preparation): mixed
    {
        return $this->repeat(function () use ($preparation): mixed {
            $this->lock->shareForTitles(new DeletionLimits(self::TURN_MILLISECONDS, self::TURN_MILLISECONDS, self::LOCKING_MILLISECONDS));

            return $preparation();
        });
    }

    /**
     * @template T
     * @param callable(): ((\Closure(): T)|null) $lock takes every lock and answers with what deletes, or null when nothing is left
     * @param-immediately-invoked-callable $lock
     * @return T|null
     *
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another transaction was in the way all the time
     */
    public function ofTitles(callable $lock): mixed
    {
        $limit = self::DELETING_MILLISECONDS;

        return $this->repeat(function () use ($lock, &$limit): mixed {
            $this->lock->shareForTitles(new DeletionLimits(self::TURN_MILLISECONDS, self::LOCK_MILLISECONDS, self::LOCKING_MILLISECONDS));
            $delete = $lock();
            if ($delete === null) {
                return null;
            }
            $this->lock->limitStatements($limit);

            return self::orWithMoreTime($delete, $limit);
        });
    }

    /**
     * As ofTitles(), for a part of a deletion that finds its titles again when a crash of the database brings them back.
     *
     * @template T
     * @param callable(): ((\Closure(): T)|null) $lock
     * @param-immediately-invoked-callable $lock
     * @return T|null
     *
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another transaction was in the way all the time
     */
    public function ofSomeTitles(callable $lock): mixed
    {
        return $this->ofTitles(function () use ($lock): ?\Closure {
            $this->lock->commitBeforeTheDisk();

            return $lock();
        });
    }

    /**
     * @template T
     * @param callable(): T $deletion
     * @param-immediately-invoked-callable $deletion
     * @return T
     *
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another transaction was in the way all the time
     */
    public function ofAccount(callable $deletion): mixed
    {
        $limit = self::ACCOUNT_STATEMENT_MILLISECONDS;

        return $this->repeat(function () use ($deletion, &$limit): mixed {
            $this->lock->holdForAccount(new DeletionLimits(self::TURN_MILLISECONDS, self::ACCOUNT_LOCK_MILLISECONDS, $limit));

            return self::orWithMoreTime($deletion, $limit);
        });
    }

    /**
     * Gives the next attempt twice the time when a statement of this one exceeded the limit.
     *
     * @template T
     * @param callable(): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     */
    private static function orWithMoreTime(callable $work, int &$limit): mixed
    {
        try {
            return $work();
        } catch (QueryTimeFault $tooLong) {
            $limit *= 2;

            throw $tooLong;
        }
    }

    /**
     * @template T
     * @param \Closure(): T $attempt
     * @return T
     */
    private function repeat(\Closure $attempt): mixed
    {
        $end = $this->clock->now()->modify('+' . self::PATIENCE_SECONDS . ' seconds');
        while (true) {
            try {
                return $this->transaction->run($attempt);
            } catch (LockWaitFault|QueryTimeFault|TransactionDeadlockException $inTheWay) {
                if ($this->clock->now() >= $end) {
                    throw $inTheWay;
                }
            }
            $this->sleeper->sleep(self::PAUSE_SECONDS);
        }
    }
}
