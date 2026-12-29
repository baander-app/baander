<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the reading positions that a user's deletion cascades to in the order of their issues, as a
 * join of two issues locks the positions of each member. The cascade alone reaches them in the order
 * of its scan: it could hold the position in one issue while the join holds the one in the other.
 *
 * SQL because the mode is that of the cascade's DELETE and the sort runs below the locking.
 */
final readonly class ReadingAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockFor(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock a user\'s reading positions inside the transaction that deletes the user.');
        }

        $this->connection->executeQuery(
            'SELECT issue_id FROM reading_positions WHERE user_id = :user ORDER BY issue_id FOR UPDATE',
            ['user' => $userId->toString()],
        )->free();
    }
}
