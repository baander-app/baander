<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks what a user's deletion cascades to in the order in which a join or a removal of books locks it for each
 * member: the places by book, then the marks by book and mark. The cascade alone reaches them in the order of its
 * scan: it could hold the place in one book while the join holds the one in the other.
 *
 * SQL because the mode is that of the cascade's DELETE and the sort runs below the locking.
 */
final readonly class BooksAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockFor(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock a user\'s places and marks in books inside the transaction that deletes the user.');
        }

        foreach ([
            'SELECT 1 FROM book_positions WHERE user_id = :user ORDER BY book_id FOR UPDATE',
            'SELECT 1 FROM book_marks WHERE user_id = :user ORDER BY book_id, id FOR UPDATE',
        ] as $locking) {
            $this->connection->executeQuery($locking, ['user' => $userId->toString()])->free();
        }
    }
}
