<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

/**
 * Locks the plays, loves and ratings a user's deletion cascades to, in the order a catalog merge
 * locks them before it moves them: the plays in ID order, then the song, album and artist loves,
 * then the song, album and artist ratings, each table in item order. The cascades reach these tables in the order of their triggers' names, which carry
 * OIDs and so differ between installations, and an album merge changes a member's rows in several
 * statements, its folds and then its album move. Each side alone could hold a row the other waits
 * for while it waits for one the other holds. With both locking in one order before they write,
 * the deletion waits for a merge at the first row they share and holds none the merge still needs;
 * it holds the user's row only FOR NO KEY UPDATE then, which the foreign-key check of a play row
 * the merge changes twice passes.
 *
 * SQL with FOR UPDATE, the mode the cascade's DELETE takes; the sort runs below the row locking,
 * so the rows are locked in that order. The user column leads an index of each table.
 */
final readonly class ActivityAccountDeletionLock implements AccountDeletionCascadeLockInterface
{
    /** One statement per table, in the order every writer that holds several of them locks them. */
    private const array IN_LOCK_ORDER = [
        'SELECT activity.id FROM media_activities activity WHERE activity.user_id = :user ORDER BY activity.id FOR UPDATE',
        'SELECT love.song_id FROM song_loves love WHERE love.user_id = :user ORDER BY love.song_id FOR UPDATE',
        'SELECT love.album_id FROM album_loves love WHERE love.user_id = :user ORDER BY love.album_id FOR UPDATE',
        'SELECT love.artist_id FROM artist_loves love WHERE love.user_id = :user ORDER BY love.artist_id FOR UPDATE',
        'SELECT rated.song_id FROM song_ratings rated WHERE rated.user_id = :user ORDER BY rated.song_id FOR UPDATE',
        'SELECT rated.album_id FROM album_ratings rated WHERE rated.user_id = :user ORDER BY rated.album_id FOR UPDATE',
        'SELECT rated.artist_id FROM artist_ratings rated WHERE rated.user_id = :user ORDER BY rated.artist_id FOR UPDATE',
    ];

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockFor(Uuid $userId): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('Lock a user\'s plays, loves and ratings inside the transaction that deletes the user.');
        }

        foreach (self::IN_LOCK_ORDER as $statement) {
            $this->connection->executeQuery($statement, ['user' => $userId->toString()])->free();
        }
    }
}
