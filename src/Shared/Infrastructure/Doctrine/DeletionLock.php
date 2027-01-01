<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Application\DTO\DeletionLimits;
use App\Shared\Application\Port\DeletionLockInterface;
use Doctrine\DBAL\Connection;
use LogicException;

final readonly class DeletionLock implements DeletionLockInterface
{
    /** Keeps this lock apart from the application's other advisory locks. */
    private const int SEED = 20270101180000;

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function shareForTitles(DeletionLimits $limits): void
    {
        $this->limit($limits->turn, $limits->statement);
        $this->connection->executeQuery("SELECT pg_advisory_xact_lock_shared(hashtextextended('deletions', " . self::SEED . '))')->free();
        $this->limit($limits->lock, $limits->statement);
    }

    #[\Override]
    public function holdForAccount(DeletionLimits $limits): void
    {
        $this->limit($limits->turn, $limits->statement);
        $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('deletions', " . self::SEED . '))')->free();
        $this->limit($limits->lock, $limits->statement);
    }

    #[\Override]
    public function limitStatements(int $milliseconds): void
    {
        $this->connection->executeStatement(sprintf("SET LOCAL statement_timeout = '%dms'", $milliseconds));
    }

    #[\Override]
    public function commitBeforeTheDisk(): void
    {
        $this->connection->executeStatement('SET LOCAL synchronous_commit = off');
    }

    private function limit(int $lockMilliseconds, int $statementMilliseconds): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Take the lock of the deletions inside the transaction that deletes.');
        }

        $this->connection->executeQuery(
            "SELECT set_config('lock_timeout', :lock, true), set_config('statement_timeout', :statement, true)",
            ['lock' => $lockMilliseconds . 'ms', 'statement' => $statementMilliseconds . 'ms'],
        )->free();
    }
}
