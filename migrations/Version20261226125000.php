<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226125000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hold one play row per member and song';
    }

    public function up(Schema $schema): void
    {
        // A play recorded between the two statements below could store a second row again.
        $this->addSql('LOCK TABLE media_activities IN SHARE ROW EXCLUSIVE MODE');
        // The member's oldest row of the song stays, with the counts added up and the latest play.
        $this->addSql(<<<'SQL'
            WITH plays AS (
                SELECT id, user_id, song_id, play_count, last_played_at, last_platform, last_player, updated_at,
                    row_number() OVER (PARTITION BY user_id, song_id ORDER BY created_at, id) AS place
                FROM media_activities
                WHERE song_id IS NOT NULL
            ),
            totals AS (
                SELECT user_id, song_id, sum(play_count) AS play_count, max(updated_at) AS updated_at
                FROM plays
                GROUP BY user_id, song_id
                HAVING count(*) > 1
            ),
            latest AS (
                SELECT DISTINCT ON (user_id, song_id) user_id, song_id, last_played_at, last_platform, last_player
                FROM plays
                ORDER BY user_id, song_id, last_played_at DESC NULLS LAST, id
            ),
            dropped AS (
                DELETE FROM media_activities WHERE id IN (SELECT id FROM plays WHERE place > 1)
            )
            UPDATE media_activities activity
            SET play_count = totals.play_count, last_played_at = latest.last_played_at, last_platform = latest.last_platform,
                last_player = latest.last_player, updated_at = totals.updated_at
            FROM plays survivor
            JOIN totals ON totals.user_id = survivor.user_id AND totals.song_id = survivor.song_id
            JOIN latest ON latest.user_id = survivor.user_id AND latest.song_id = survivor.song_id
            WHERE activity.id = survivor.id AND survivor.place = 1
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_media_activities_user_id_song_id ON media_activities (user_id, song_id)');
        // The unique index leads with the member too.
        $this->addSql('DROP INDEX idx_media_activities_user_id');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_media_activities_user_id ON media_activities (user_id)');
        $this->addSql('DROP INDEX uniq_media_activities_user_id_song_id');
    }
}
