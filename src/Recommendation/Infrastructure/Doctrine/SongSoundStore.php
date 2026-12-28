<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine;

use App\Recommendation\Application\DTO\SongToMeasure;
use App\Recommendation\Application\Port\SongSoundStoreInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class SongSoundStore implements SongSoundStoreInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function waiting(int $version, ?string $after, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT song.id, album.library_id, song.path, song.stream_index, song.length, song.hash
                FROM songs song
                JOIN albums album ON album.id = song.album_id
                LEFT JOIN song_sounds sound ON sound.song_id = song.id
                WHERE song.id > COALESCE(CAST(:after AS uuid), '00000000-0000-0000-0000-000000000000')
                  AND (sound.song_id IS NULL OR sound.version <> :version OR sound.file_hash IS DISTINCT FROM song.hash OR sound.retry_at <= clock_timestamp())
                ORDER BY song.id
                LIMIT :limit
                SQL,
            ['after' => $after, 'version' => $version, 'limit' => $limit],
            ['version' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): SongToMeasure => new SongToMeasure(
            $row['id'],
            $row['library_id'],
            $row['path'],
            $row['stream_index'],
            $row['length'],
            $row['hash'],
        ), $rows);
    }

    public function keep(SongToMeasure $song, int $version, ?array $sound): void
    {
        $this->write($song, $version, $sound, null);
    }

    public function putOff(SongToMeasure $song, int $version): void
    {
        $this->write($song, $version, null, '1 day');
    }

    /**
     * @param list<float>|null $sound
     * @param string|null      $retryAfter an interval
     */
    private function write(SongToMeasure $song, int $version, ?array $sound, ?string $retryAfter): void
    {
        // The song's row is locked before its sound's, in the order in which a deletion of the song takes them.
        $this->connection->executeStatement(
            <<<'SQL'
                WITH song AS MATERIALIZED (SELECT id FROM songs WHERE id = :song FOR KEY SHARE)
                INSERT INTO song_sounds (song_id, version, file_hash, sound, measured_at, retry_at)
                SELECT song.id, :version, :hash, CAST(:sound AS jsonb), clock_timestamp(), clock_timestamp() + CAST(:retryAfter AS interval) FROM song
                ON CONFLICT (song_id) DO UPDATE
                SET version = EXCLUDED.version, file_hash = EXCLUDED.file_hash, sound = EXCLUDED.sound, measured_at = EXCLUDED.measured_at, retry_at = EXCLUDED.retry_at
                SQL,
            [
                'song' => $song->id,
                'version' => $version,
                'hash' => $song->fileHash,
                'retryAfter' => $retryAfter,
                'sound' => $sound === null ? null : json_encode(array_map(static fn (float $number): float => round($number, 4), $sound), JSON_THROW_ON_ERROR),
            ],
            ['version' => ParameterType::INTEGER],
        );
    }
}
