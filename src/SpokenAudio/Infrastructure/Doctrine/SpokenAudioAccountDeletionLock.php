<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the listening positions that a user's deletion cascades to in the order of their books, as an
 * import or a join of books locks the positions of each member. The cascade alone reaches them in the
 * order of its scan: it could hold the position in one book while the join holds the one in the other.
 *
 * SQL because the mode is that of the cascade's DELETE and the sort runs below the locking.
 */
final readonly class SpokenAudioAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    public function __construct(private Connection $connection) {}

    #[\Override]
    public function lockFor(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock a user\'s listening positions inside the transaction that deletes the user.');
        }

        $this->connection->executeQuery(
            'SELECT audiobook_id FROM listening_positions WHERE user_id = :user ORDER BY audiobook_id FOR UPDATE',
            ['user' => $userId->toString()],
        )->free();
    }
}
