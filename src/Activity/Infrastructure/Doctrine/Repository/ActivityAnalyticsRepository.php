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
        // Most songs have several rows, one for each member, and so a song is looked up once.
        $sql = <<<SQL
            WITH played AS MATERIALIZED (
                SELECT m.song_id, SUM(m.play_count) AS plays
                FROM media_activities m
                WHERE m.last_played_at >= :from
                  AND m.last_played_at < :to
                  AND m.play_count > 0
                GROUP BY m.song_id
            )
            SELECT
                COALESCE(SUM(played.plays), 0) AS total_plays,
                COUNT(played.song_id) AS unique_tracks,
                (
                    SELECT COUNT(*)
                    FROM (
                        SELECT credit.artist_id
                        FROM artist_song credit
                        WHERE credit.role = 'primary' AND credit.song_id IN (SELECT song_id FROM played)
                        GROUP BY credit.artist_id
                    ) heard
                ) AS unique_artists,
                COALESCE(SUM(played.plays * COALESCE(s.length, 0)), 0) AS total_listening_time
            FROM played
            LEFT JOIN songs s ON s.id = played.song_id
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
        // The songs as often played as the last place join for the order of their titles, and the names only for the result.
        $sql = <<<SQL
            WITH played AS (
                SELECT m.song_id, SUM(m.play_count) AS play_count
                FROM media_activities m
                WHERE m.last_played_at >= :from
                  AND m.last_played_at < :to
                  AND m.play_count > 0
                  AND m.song_id IS NOT NULL
                GROUP BY m.song_id
                ORDER BY play_count DESC
                FETCH FIRST :limit ROWS WITH TIES
            ), top AS (
                SELECT s.id, s.title, s.album_id, played.play_count
                FROM played
                INNER JOIN songs s ON s.id = played.song_id
                ORDER BY played.play_count DESC, s.title, s.id
                LIMIT :limit
            )
            SELECT
                top.title AS track_name,
                (
                    SELECT string_agg(credit.credited_name, ', ' ORDER BY credit.credited_name, credit.artist_id)
                    FROM artist_song credit
                    WHERE credit.song_id = top.id AND credit.role = 'primary'
                ) AS artist_name,
                al.title AS album_name,
                top.play_count
            FROM top
            LEFT JOIN albums al ON al.id = top.album_id
            ORDER BY top.play_count DESC, top.title, top.id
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
            WITH played AS (
                SELECT m.song_id, SUM(m.play_count) AS plays
                FROM media_activities m
                WHERE m.last_played_at >= :from
                  AND m.last_played_at < :to
                  AND m.play_count > 0
                GROUP BY m.song_id
            ), heard AS (
                SELECT credit.artist_id, SUM(played.plays) AS play_count
                FROM played
                INNER JOIN artist_song credit ON credit.song_id = played.song_id AND credit.role = 'primary'
                GROUP BY credit.artist_id
            )
            SELECT ar.name AS artist_name, heard.play_count
            FROM heard
            INNER JOIN artists ar ON ar.id = heard.artist_id
            ORDER BY heard.play_count DESC, ar.name, ar.id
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
        // One row for each member needs no sort, as counting the distinct ones among all rows does.
        $sql = <<<SQL
            SELECT
                COUNT(*) AS active_users,
                COALESCE(SUM(member.plays), 0) AS total_plays,
                COALESCE(SUM(member.seconds), 0) AS total_listening_time
            FROM (
                SELECT SUM(m.play_count) AS plays, SUM(m.play_count * COALESCE(s.length, 0)) AS seconds
                FROM media_activities m
                LEFT JOIN songs s ON s.id = m.song_id
                WHERE m.last_played_at >= :from
                  AND m.last_played_at < :to
                  AND m.play_count > 0
                GROUP BY m.user_id
            ) member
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
