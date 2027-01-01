<?php

declare(strict_types=1);

namespace App\Playlist\Infrastructure\Doctrine;

use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\TitleHoldersLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the playlists that list one of the songs, in ID order, as an album merge does: a save holds its
 * playlist and all its entries, and then adds songs, whose rows its foreign keys take.
 *
 * SQL because DQL has no FOR NO KEY UPDATE, the mode of the save's own first statement.
 */
final readonly class PlaylistTitleHoldersLock implements TitleHoldersLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockHolders(DeletedTitles $titles): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock the playlists of a song inside the transaction that deletes it.');
        }
        if ($titles->songs === []) {
            return;
        }

        $this->connection->executeQuery(
            <<<'SQL'
                SELECT playlist.id FROM playlists playlist
                WHERE playlist.id IN (SELECT entry.playlist_id FROM playlist_song entry WHERE entry.song_id IN (:songs))
                ORDER BY playlist.id
                FOR NO KEY UPDATE OF playlist
                SQL,
            ['songs' => array_map(static fn (Uuid $song): string => $song->toString(), $titles->songs)],
            ['songs' => ArrayParameterType::STRING],
        )->free();
    }
}
