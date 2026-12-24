<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine\Query;

use App\Recommendation\Application\Port\SimilarMusicReadInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class SimilarMusicReadQuery implements SimilarMusicReadInterface
{
    private const string PRIMARY = 'primary';

    public function __construct(private Connection $connection)
    {
    }

    public function songsLike(array $songs, Uuid $member, LibraryReadScope $scope, int $limit): array
    {
        if ($songs === []) {
            return [];
        }
        $libraries = self::readable($scope);

        return $this->ids(
            <<<SQL
                SELECT song.id
                FROM recommendations recommendation
                JOIN songs song ON song.id = CAST(recommendation.target_id AS uuid)
                JOIN albums album ON album.id = song.album_id
                WHERE recommendation.source_type = 'song'
                  AND recommendation.source_id IN (:songs)
                  AND recommendation.target_type = 'song'
                  AND recommendation.target_id NOT IN (:songs)
                  AND (recommendation.user_id IS NULL OR recommendation.user_id = :member)
                  AND $libraries
                GROUP BY song.id
                ORDER BY SUM(recommendation.score) DESC, song.id
                LIMIT :limit
                SQL,
            ['songs' => array_map(static fn (Uuid $song): string => $song->toString(), $songs)],
            $member,
            $scope,
            $limit,
        );
    }

    public function artistsLike(Uuid $artist, Uuid $member, LibraryReadScope $scope, int $limit): array
    {
        $libraries = self::readable($scope);

        return $this->ids(
            <<<SQL
                SELECT credit.artist_id
                FROM artist_song own
                JOIN recommendations recommendation
                  ON recommendation.source_type = 'song'
                 AND recommendation.source_id = CAST(own.song_id AS text)
                 AND recommendation.target_type = 'song'
                 AND (recommendation.user_id IS NULL OR recommendation.user_id = :member)
                JOIN songs song ON song.id = CAST(recommendation.target_id AS uuid)
                JOIN albums album ON album.id = song.album_id
                JOIN artist_song credit ON credit.song_id = song.id AND credit.role = :primary
                WHERE own.artist_id = :artist
                  AND own.role = :primary
                  AND credit.artist_id <> :artist
                  AND $libraries
                GROUP BY credit.artist_id
                ORDER BY SUM(recommendation.score) DESC, credit.artist_id
                LIMIT :limit
                SQL,
            ['artist' => $artist->toString(), 'primary' => self::PRIMARY],
            $member,
            $scope,
            $limit,
        );
    }

    /**
     * @param array<string, string|list<string>> $parameters
     *
     * @return list<Uuid>
     */
    private function ids(string $sql, array $parameters, Uuid $member, LibraryReadScope $scope, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            $sql,
            [
                ...$parameters,
                'member' => $member->toString(),
                'limit' => $limit,
                ...($scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()]),
            ],
            ['songs' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING, 'limit' => ParameterType::INTEGER],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    private static function readable(LibraryReadScope $scope): string
    {
        return $scope->isUnrestricted() ? 'TRUE' : 'album.library_id IN (:libraries)';
    }
}
