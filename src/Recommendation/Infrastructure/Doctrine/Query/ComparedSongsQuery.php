<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine\Query;

use App\Recommendation\Application\Port\ComparedSongsInterface;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

final readonly class ComparedSongsQuery implements ComparedSongsInterface
{
    private const int SONGS_PER_QUERY = 5_000;

    public function __construct(private Connection $connection)
    {
    }

    public function all(): array
    {
        return $this->connection->fetchFirstColumn('SELECT id FROM songs ORDER BY id');
    }

    public function changedSince(DateTimeImmutable $since): array
    {
        return $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT id FROM songs WHERE updated_at > :since
                UNION
                SELECT song_id FROM song_sounds WHERE measured_at > :since
                ORDER BY id
                SQL,
            ['since' => $since],
            ['since' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function unrelated(int $version): array
    {
        return $this->connection->fetchFirstColumn(
            <<<'SQL'
                WITH related AS MATERIALIZED (
                    SELECT DISTINCT source_id, name FROM recommendations
                    WHERE source_type = 'song' AND origin = 'generator' AND user_id IS NULL AND name IN ('genre', 'content')
                )
                SELECT link.song_id FROM genre_song link
                LEFT JOIN related ON related.source_id = CAST(link.song_id AS text) AND related.name = 'genre'
                WHERE related.source_id IS NULL
                UNION
                SELECT sound.song_id FROM song_sounds sound
                LEFT JOIN related ON related.source_id = CAST(sound.song_id AS text) AND related.name = 'content'
                WHERE related.source_id IS NULL AND sound.version = :version AND sound.sound IS NOT NULL
                ORDER BY song_id
                SQL,
            ['version' => $version],
            ['version' => ParameterType::INTEGER],
        );
    }

    public function playedSince(DateTimeImmutable $since): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT song_id FROM media_activities WHERE song_id IS NOT NULL AND last_played_at IS NOT NULL AND updated_at > :since ORDER BY song_id',
            ['since' => $since],
            ['since' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function suggesting(array $songs): array
    {
        $found = [];
        foreach (array_chunk($songs, self::SONGS_PER_QUERY) as $chunk) {
            $found[] = $this->connection->fetchFirstColumn(
                <<<'SQL'
                    SELECT DISTINCT source_id FROM recommendations
                    WHERE target_type = 'song' AND target_id IN (:songs) AND source_type = 'song' AND origin = 'generator'
                    SQL,
                ['songs' => $chunk],
                ['songs' => ArrayParameterType::STRING],
            );
        }

        return array_merge(...$found) |> array_unique(...) |> array_values(...);
    }

    public function missing(): array
    {
        return $this->connection->fetchFirstColumn(<<<'SQL'
            WITH named AS (
                SELECT source_id AS id FROM recommendations WHERE source_type = 'song' AND origin = 'generator'
                UNION
                SELECT target_id FROM recommendations WHERE target_type = 'song' AND origin = 'generator'
            )
            SELECT named.id FROM named
            LEFT JOIN songs song ON CAST(song.id AS text) = named.id
            WHERE song.id IS NULL
            ORDER BY named.id
            SQL);
    }

    public function genres(): iterable
    {
        $rows = $this->connection->iterateNumeric(<<<'SQL'
            SELECT link.song_id, json_agg(genre.name ORDER BY genre.name)
            FROM genre_song link
            JOIN genres genre ON genre.id = link.genre_id
            GROUP BY link.song_id
            ORDER BY link.song_id
            SQL);
        foreach ($rows as [$song, $names]) {
            yield $song => json_decode($names, true, flags: JSON_THROW_ON_ERROR);
        }
    }

    public function sounds(int $version): iterable
    {
        $rows = $this->connection->iterateNumeric(
            <<<'SQL'
                SELECT song.id, song.album_id, sound.sound
                FROM song_sounds sound
                JOIN songs song ON song.id = sound.song_id
                WHERE sound.version = :version AND sound.sound IS NOT NULL
                ORDER BY song.id
                SQL,
            ['version' => $version],
            ['version' => ParameterType::INTEGER],
        );
        foreach ($rows as [$song, $album, $sound]) {
            yield $song => ['album' => $album, 'sound' => array_map(floatval(...), json_decode($sound, true, flags: JSON_THROW_ON_ERROR))];
        }
    }
}
