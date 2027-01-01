<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\LibraryDeletionParticipantInterface;
use App\Shared\Application\Service\TitleDeletionLocks;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\LibraryRows;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Deletes the albums, movies and series of a library. An album of very many songs and a series go in parts as well:
 * a series of a thousand episodes has as many marks and positions of each member. Its writers hold the series before
 * the rows of an episode, so each part holds it too.
 * A video goes with the last title that has it, in whichever library that is.
 */
final readonly class CatalogLibraryDeletion implements LibraryDeletionParticipantInterface
{
    public function __construct(
        private Connection $connection,
        private TitleDeletionLocks $locks,
        private MusicDeletionLocks $music,
        private VideoRepositoryInterface $videos,
    ) {
    }

    #[\Override]
    public function lockSome(Uuid $libraryId, int $most): ?\Closure
    {
        return $this->lockSomeAlbums($libraryId, $most) ?? $this->lockSomeMovies($libraryId, $most) ?? $this->lockSomeEpisodes($libraryId, $most);
    }

    /** @return (\Closure(): void)|null */
    private function lockSomeAlbums(Uuid $libraryId, int $most): ?\Closure
    {
        $rows = new LibraryRows($this->connection, 'albums', $most);
        $albums = $rows->some($libraryId);
        if ($albums === []) {
            return null;
        }

        $whole = $this->ids(
            'SELECT id FROM (SELECT album.id, sum(1 + count(song.id)) OVER (ORDER BY album.id) AS titles FROM albums album LEFT JOIN songs song ON song.album_id = album.id'
            . ' WHERE album.id IN (:ids) GROUP BY album.id) running WHERE titles <= ' . $most,
            $albums,
        );
        if ($whole !== []) {
            $this->music->lockAlbums($whole);

            return static fn () => $rows->delete($whole);
        }
        $songs = $this->ids('SELECT id FROM songs WHERE album_id IN (:ids) ORDER BY album_id, id LIMIT ' . $most, $albums);
        $this->music->lockSongs($songs);

        return fn () => $this->execute('DELETE FROM songs WHERE id IN (:ids)', $songs);
    }

    /** @return (\Closure(): void)|null */
    private function lockSomeMovies(Uuid $libraryId, int $most): ?\Closure
    {
        $rows = new LibraryRows($this->connection, 'movies', $most);
        $movies = $rows->some($libraryId);
        if ($movies === []) {
            return null;
        }

        $files = new FilesOfTitles($this->connection, movies: $movies);
        $this->locks->lockHolders(new DeletedTitles(movies: $movies, videos: $files->thatGo()));
        $movies = $rows->lock($movies);
        $videos = $files->lock();
        $this->locks->lockRows(new DeletedTitles(movies: $movies, videos: $files->thatGo()));

        return function () use ($rows, $movies, $videos): void {
            $rows->delete($movies);
            $this->videos->deleteUnlinked($videos);
        };
    }

    /**
     * Some episodes of one series with their files' places in it, or some places, such as those of extras, or the
     * series with the last ones.
     *
     * @return (\Closure(): void)|null
     */
    private function lockSomeEpisodes(Uuid $libraryId, int $most): ?\Closure
    {
        $rows = new LibraryRows($this->connection, 'tv_series', 1);
        $series = $rows->some($libraryId);
        if ($series === []) {
            return null;
        }

        $episodes = $this->ids('SELECT id FROM tv_episodes WHERE series_id IN (:ids) ORDER BY id LIMIT ' . $most, $series);
        $last = count($episodes) < $most;
        $places = $last
            ? $this->ids('SELECT id FROM video_placements WHERE series_id IN (:ids) ORDER BY id LIMIT ' . $most, $series)
            : $this->ids('SELECT DISTINCT placement_id FROM video_placement_episode WHERE episode_id IN (:ids)', $episodes);
        $last = $last && count($places) < $most;
        $files = new FilesOfTitles($this->connection, placements: $places);
        $this->locks->lockHolders(new DeletedTitles(videos: $files->thatGo()));
        $series = $rows->lock($series);
        $videos = $files->lock();
        $this->locks->lockRows(new DeletedTitles(episodes: $episodes, videos: $files->thatGo()));

        return function () use ($rows, $series, $episodes, $places, $videos, $last): void {
            if ($last) {
                $rows->delete($series);
            } else {
                $this->execute('DELETE FROM video_placements WHERE id IN (:ids)', $places);
                $this->execute('DELETE FROM tv_episodes WHERE id IN (:ids)', $episodes);
            }
            $this->videos->deleteUnlinked($videos);
        };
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

    /** @param list<Uuid> $ids */
    private function execute(string $statement, array $ids): void
    {
        $this->connection->executeStatement($statement, ['ids' => array_map(strval(...), $ids)], ['ids' => ArrayParameterType::STRING]);
    }
}
