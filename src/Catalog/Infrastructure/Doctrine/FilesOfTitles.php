<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

/**
 * The videos behind titles that a transaction deletes: the features and extras of movies, and the files in places that
 * go. SQL, so that no video is loaded, and because DQL has no FOR UPDATE OF.
 */
final readonly class FilesOfTitles
{
    private const string FILES = <<<'SQL'
        SELECT video.id FROM videos video
        WHERE video.id IN (
            SELECT video_id FROM movie_video WHERE movie_id = ANY(CAST(:movies AS uuid[]))
            UNION SELECT video_id FROM video_placements WHERE movie_id = ANY(CAST(:movies AS uuid[])) OR id = ANY(CAST(:placements AS uuid[]))
        )
        SQL;
    private const string NOWHERE_ELSE = <<<'SQL'
          AND NOT EXISTS (SELECT 1 FROM movie_video other WHERE other.video_id = video.id AND other.movie_id <> ALL(CAST(:movies AS uuid[])))
          AND NOT EXISTS (
            SELECT 1 FROM video_placements other
            WHERE other.video_id = video.id AND (other.movie_id = ANY(CAST(:movies AS uuid[])) OR other.id = ANY(CAST(:placements AS uuid[]))) IS NOT TRUE
          )
        SQL;

    /** @var array{movies: string, placements: string} */
    private array $titles;

    /**
     * @param list<Uuid> $movies
     * @param list<Uuid> $placements
     */
    public function __construct(private Connection $connection, array $movies = [], array $placements = [])
    {
        $this->titles = ['movies' => '{' . implode(',', $movies) . '}', 'placements' => '{' . implode(',', $placements) . '}'];
    }

    /** @return list<Uuid> those that nothing else links, so that they go with the titles */
    public function thatGo(): array
    {
        return $this->ids(self::FILES . "\n" . self::NOWHERE_ELSE);
    }

    /**
     * Locks them in ID order: FOR NO KEY UPDATE, so that two deletions of titles with the same file go one after the
     * other and the second one takes the file with it, and FOR UPDATE where nothing else links the file. What members
     * write about another title of a file takes it FOR KEY SHARE and does not wait.
     *
     * @return list<Uuid> all of them
     */
    public function lock(): array
    {
        $files = $this->ids(self::FILES . ' ORDER BY video.id FOR NO KEY UPDATE OF video');
        $this->ids(self::FILES . "\n" . self::NOWHERE_ELSE . ' ORDER BY video.id FOR UPDATE OF video');

        return $files;
    }

    /** @return list<Uuid> */
    private function ids(string $query): array
    {
        return $this->connection->fetchFirstColumn($query, $this->titles)
            |> (static fn (array $ids): array => array_map(static fn (mixed $id): Uuid => Uuid::fromString((string) $id), $ids));
    }
}
