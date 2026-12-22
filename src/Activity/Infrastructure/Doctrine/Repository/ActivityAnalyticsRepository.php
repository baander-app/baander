<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Repository;

use App\Activity\Application\Port\ActivityAnalyticsPortInterface;
use Doctrine\DBAL\Connection;

final class ActivityAnalyticsRepository implements ActivityAnalyticsPortInterface
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function getSummary(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $sql = <<<SQL
            SELECT
                COALESCE(SUM(m.play_count), 0) AS total_plays,
                COUNT(DISTINCT m.song_id) AS unique_tracks,
                (
                    SELECT COUNT(DISTINCT credit.artist_id)
                    FROM media_activities played
                    INNER JOIN artist_song credit ON credit.song_id = played.song_id AND credit.role = 'primary'
                    WHERE played.last_played_at >= :from
                      AND played.last_played_at < :to
                      AND played.play_count > 0
                ) AS unique_artists,
                COALESCE(SUM(m.play_count * COALESCE(s.length, 0)), 0) AS total_listening_time
            FROM media_activities m
            LEFT JOIN songs s ON s.id = m.song_id
            WHERE m.last_played_at >= :from
              AND m.last_played_at < :to
              AND m.play_count > 0
        SQL;

        $row = $this->connection->executeQuery($sql, [
            'from' => self::instant($from),
            'to' => self::instant($to),
        ])->fetchAssociative();

        return [
            'total_plays' => (int) ($row['total_plays'] ?? 0),
            'unique_tracks' => (int) ($row['unique_tracks'] ?? 0),
            'unique_artists' => (int) ($row['unique_artists'] ?? 0),
            'total_listening_time' => (int) ($row['total_listening_time'] ?? 0),
        ];
    }

    public function getTopTracks(\DateTimeInterface $from, \DateTimeInterface $to, int $limit = 10): array
    {
        $sql = <<<SQL
            SELECT
                s.title AS track_name,
                credits.names AS artist_name,
                al.title AS album_name,
                SUM(m.play_count) AS play_count
            FROM media_activities m
            INNER JOIN songs s ON s.id = m.song_id
            LEFT JOIN albums al ON al.id = s.album_id
            LEFT JOIN LATERAL (
                SELECT string_agg(credit.credited_name, ', ' ORDER BY credit.credited_name, credit.artist_id) AS names
                FROM artist_song credit
                WHERE credit.song_id = s.id AND credit.role = 'primary'
            ) credits ON TRUE
            WHERE m.last_played_at >= :from
              AND m.last_played_at < :to
              AND m.play_count > 0
            GROUP BY s.id, credits.names, al.title
            ORDER BY play_count DESC, s.title, s.id
            LIMIT :limit
        SQL;

        $rows = $this->connection->executeQuery($sql, [
            'from' => self::instant($from),
            'to' => self::instant($to),
            'limit' => $limit,
        ])->fetchAllAssociative();

        return array_map(fn (array $row): array => [
            'track_name' => $row['track_name'],
            'artist_name' => $row['artist_name'],
            'album_name' => $row['album_name'],
            'play_count' => (int) $row['play_count'],
        ], $rows);
    }

    public function getTopArtists(\DateTimeInterface $from, \DateTimeInterface $to, int $limit = 10): array
    {
        $sql = <<<SQL
            SELECT
                ar.name AS artist_name,
                SUM(m.play_count) AS play_count
            FROM media_activities m
            INNER JOIN artist_song credit ON credit.song_id = m.song_id AND credit.role = 'primary'
            INNER JOIN artists ar ON ar.id = credit.artist_id
            WHERE m.last_played_at >= :from
              AND m.last_played_at < :to
              AND m.play_count > 0
            GROUP BY ar.id
            ORDER BY play_count DESC, ar.name, ar.id
            LIMIT :limit
        SQL;

        $rows = $this->connection->executeQuery($sql, [
            'from' => self::instant($from),
            'to' => self::instant($to),
            'limit' => $limit,
        ])->fetchAllAssociative();

        return array_map(fn (array $row): array => [
            'artist_name' => $row['artist_name'],
            'play_count' => (int) $row['play_count'],
        ], $rows);
    }

    public function getEngagement(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $sql = <<<SQL
            SELECT
                COUNT(DISTINCT m.user_id) AS active_users,
                COALESCE(SUM(m.play_count), 0) AS total_plays,
                COALESCE(SUM(m.play_count * COALESCE(s.length, 0)), 0) AS total_listening_time
            FROM media_activities m
            LEFT JOIN songs s ON s.id = m.song_id
            WHERE m.last_played_at >= :from
              AND m.last_played_at < :to
              AND m.play_count > 0
        SQL;

        $row = $this->connection->executeQuery($sql, [
            'from' => self::instant($from),
            'to' => self::instant($to),
        ])->fetchAssociative();

        $activeUsers = (int) ($row['active_users'] ?? 0);
        $totalPlays = (int) ($row['total_plays'] ?? 0);
        $totalListeningTime = (int) ($row['total_listening_time'] ?? 0);

        $avgPlaysPerUser = $activeUsers > 0 ? round($totalPlays / $activeUsers, 2) : 0.0;
        $avgSessionLength = $activeUsers > 0 ? round($totalListeningTime / $activeUsers, 2) : 0.0;

        return [
            'active_users' => $activeUsers,
            'avg_plays_per_user' => $avgPlaysPerUser,
            'avg_session_length' => $avgSessionLength,
        ];
    }

    /**
     * An instant as a timestamptz literal. The offset makes it independent of the PHP and session
     * time zones, and the microseconds keep a fractional boundary exact.
     */
    private static function instant(\DateTimeInterface $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
