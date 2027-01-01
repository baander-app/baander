<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the rows of a member that a user's deletion cascades to in the order in which others lock those
 * of several members or titles: the listening positions by book and episode, as an import or a join of
 * books does, then the choices by show, as an import does that removes emptied shows, and last the feeds
 * that the member added, by show, which stay and forget who added them. The cascade
 * alone reaches them in the order of its scan: it could hold the position in one book while the join
 * holds the one in the other.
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
            throw new LogicException('Lock what a user listens to inside the transaction that deletes the user.');
        }

        foreach ([
            'SELECT 1 FROM listening_positions WHERE user_id = :user ORDER BY audiobook_id, podcast_episode_id FOR UPDATE',
            'SELECT 1 FROM podcast_show_choices WHERE user_id = :user ORDER BY show_id FOR UPDATE',
            'SELECT 1 FROM podcast_feeds WHERE added_by = :user ORDER BY show_id FOR NO KEY UPDATE',
        ] as $locking) {
            $this->connection->executeQuery($locking, ['user' => $userId->toString()])->free();
        }
    }
}
