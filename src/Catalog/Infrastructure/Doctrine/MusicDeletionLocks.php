<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Activity\Application\Port\MusicDeletionLockPortInterface;
use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Service\TitleDeletionLocks;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The locks that the deletion of albums and songs takes before it, in the transaction of the caller: the albums,
 * then the parties and playlists that hold their songs, then the songs, and then members' plays, loves and ratings.
 * An album merge holds its albums when it comes to the playlists of a duplicate, and a save of a playlist holds
 * the playlist when it comes to a song that it adds.
 *
 * SQL, so that no song is loaded. Each statement locks its rows in ID order.
 */
final readonly class MusicDeletionLocks
{
    public function __construct(
        private Connection $connection,
        private TitleDeletionLocks $titles,
        private MusicDeletionLockPortInterface $activities,
    ) {
    }

    /**
     * FOR UPDATE, so no album gains another song.
     *
     * @param list<Uuid> $albums
     */
    public function lockAlbums(array $albums): void
    {
        $this->ids('SELECT id FROM albums WHERE id IN (:ids) ORDER BY id FOR UPDATE', $albums);
        $songs = $this->ids('SELECT id FROM songs WHERE album_id IN (:ids)', $albums);
        $this->titles->lockHolders(new DeletedTitles(songs: $songs));
        $this->lockRows($albums, $songs);
    }

    /**
     * Their albums FOR SHARE, which waits for a merge of an album and passes what members write about it.
     *
     * @param list<Uuid> $songs
     */
    public function lockSongs(array $songs): void
    {
        $this->ids('SELECT id FROM albums WHERE id IN (SELECT album_id FROM songs WHERE id IN (:ids)) ORDER BY id FOR SHARE', $songs);
        $this->titles->lockHolders(new DeletedTitles(songs: $songs));
        $this->lockRows([], $songs);
    }

    /**
     * The songs and what members have of them and of the albums. A merge, which has the locks before these in its
     * own order, takes only them for a duplicate that it removes.
     *
     * @param list<Uuid> $albums
     * @param list<Uuid> $songs
     */
    public function lockRows(array $albums, array $songs): void
    {
        $this->ids('SELECT id FROM songs WHERE id IN (:ids) ORDER BY id FOR UPDATE', $songs);
        $this->activities->lock($albums, $songs);
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<Uuid>
     */
    private function ids(string $query, array $ids): array
    {
        return $this->connection->fetchFirstColumn($query, ['ids' => array_map(strval(...), $ids)], ['ids' => ArrayParameterType::STRING])
            |> (static fn (array $found): array => array_map(static fn (mixed $id): Uuid => Uuid::fromString((string) $id), $found));
    }
}
