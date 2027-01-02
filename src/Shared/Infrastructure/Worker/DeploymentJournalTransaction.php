<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Doctrine\Platform\ConnectionRefusal;
use App\Shared\Infrastructure\Doctrine\Platform\LockWaitExceeded;
use App\Shared\Infrastructure\Doctrine\Platform\QueryTimeExceeded;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Runs one operation of the deployment journal in a READ COMMITTED transaction of its own, on a
 * dedicated idle autocommit connection. The limits bound the statements; connection setup, network
 * I/O and COMMIT have no SQL limit.
 */
#[Exclude]
final readonly class DeploymentJournalTransaction
{
    public function __construct(private Connection $connection, private DeploymentJournalLimits $limits)
    {
    }

    /**
     * Two kinds of failure changed nothing for certain and are tried again, as often as the limits
     * allow: one before the operation began, such as a connection that the pooler's queue gave up,
     * and a statement that PostgreSQL cancelled at a limit, whose ROLLBACK is confirmed. A server
     * that refuses the connection would refuse it again. Any other failure, a lost reply to COMMIT
     * among them, leaves the outcome to reconciliation.
     *
     * @template T
     * @param Closure(): T $operation reads and writes the journal only, since it can run more than once
     * @return T
     */
    public function run(Closure $operation): mixed
    {
        if (!$this->connection->isAutoCommit() || $this->connection->getTransactionNestingLevel() !== 0) {
            throw new \LogicException('The deployment journal requires a dedicated idle autocommit connection.');
        }
        for ($attempt = 1; ; ++$attempt) {
            $began = false;
            try {
                $settings = $this->limits->settings();
                $this->connection->beginTransaction();
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $this->connection->executeQuery(<<<'SQL'
                    SELECT set_config('statement_timeout', :statement, true), set_config('lock_timeout', :lock, true),
                        set_config('transaction_timeout', :transaction, true)
                    SQL, $settings)->free();
                $began = true;
                $result = $operation();
                $this->connection->commit();

                return $result;
            } catch (\Throwable $error) {
                $cancelled = $this->rolledBack() && self::cancelled($error);
                $unanswered = !$began && $error instanceof Exception && ConnectionRefusal::of($error) === null;
                $again = ($cancelled || $unanswered) && $this->limits->pauseAfter($attempt);
                if (!$cancelled || !$again) {
                    $this->discard();
                }
                if (!$again) {
                    throw $error;
                }
            }
        }
    }

    /** After a failed BEGIN or COMMIT, DBAL's nesting level says nothing about the session. */
    private function discard(): void
    {
        try {
            $this->connection->close();
        } catch (\Throwable) {
            // The operation's error is the one to report.
        }
    }

    /** False when COMMIT was sent, which ends DBAL's transaction, or when the server did not confirm. */
    private function rolledBack(): bool
    {
        try {
            if (!$this->connection->isTransactionActive()) {
                return false;
            }
            $this->connection->rollBack();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function cancelled(\Throwable $error): bool
    {
        return $error instanceof DriverException && in_array($error->getSQLState(), [QueryTimeExceeded::SQLSTATE, LockWaitExceeded::SQLSTATE], true);
    }
}
