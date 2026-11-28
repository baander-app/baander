<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain the viewed title and accepted series playback progression without changing file resume history.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql(<<<'SQL'
            ALTER TABLE resume_positions
                ADD origin_placement_id UUID DEFAULT NULL,
                ADD origin_episode_id UUID DEFAULT NULL,
                ADD origin_movie_id UUID DEFAULT NULL,
                ADD CONSTRAINT chk_resume_positions_origin_target CHECK (origin_episode_id IS NULL OR origin_movie_id IS NULL)
            SQL);
        $this->addSql('ALTER TABLE resume_positions ADD CONSTRAINT fk_resume_positions_origin_placement_id FOREIGN KEY (origin_placement_id) REFERENCES video_placements (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE resume_positions ADD CONSTRAINT fk_resume_positions_origin_episode_id FOREIGN KEY (origin_episode_id) REFERENCES tv_episodes (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE resume_positions ADD CONSTRAINT fk_resume_positions_origin_movie_id FOREIGN KEY (origin_movie_id) REFERENCES movies (id) ON DELETE SET NULL');
        foreach (['origin_placement_id', 'origin_episode_id', 'origin_movie_id'] as $column) {
            $this->addSql('CREATE INDEX idx_resume_positions_' . $column . ' ON resume_positions (' . $column . ')');
        }
        $this->addSql('CREATE INDEX idx_resume_positions_user_id_last_played_at_video_id ON resume_positions (user_id, last_played_at, video_id) WHERE ((position_seconds > (0)::double precision) AND (origin_placement_id IS NOT NULL) AND (last_played_at IS NOT NULL))');
        $this->addSql(<<<'SQL'
            WITH candidates AS (
                SELECT p.video_id, p.id AS placement_id, e.id AS episode_id, NULL::UUID AS movie_id
                FROM video_placements p
                JOIN libraries library ON library.id = p.library_id
                JOIN videos video ON video.id = p.video_id
                JOIN library_file_index file ON file.library_id = p.library_id
                    AND file.path = rtrim(library.path, '/') || '/' || p.relative_path
                    AND file.available = TRUE AND file.hash = video.hash
                JOIN video_placement_episode link ON link.placement_id = p.id
                JOIN tv_episodes e ON e.id = link.episode_id AND e.series_id = p.series_id AND e.retired = FALSE
                JOIN tv_series s ON s.id = e.series_id AND s.library_id = p.library_id
                WHERE p.extra_kind IS NULL
                UNION ALL
                SELECT p.video_id, p.id, NULL::UUID, m.id
                FROM video_placements p
                JOIN libraries library ON library.id = p.library_id
                JOIN videos video ON video.id = p.video_id
                JOIN library_file_index file ON file.library_id = p.library_id
                    AND file.path = rtrim(library.path, '/') || '/' || p.relative_path
                    AND file.available = TRUE AND file.hash = video.hash
                JOIN movies m ON m.id = p.movie_id AND m.library_id = p.library_id
                WHERE p.extra_kind IS NULL
            ), unique_candidates AS (
                SELECT video_id FROM candidates GROUP BY video_id HAVING count(*) = 1
            )
            UPDATE resume_positions r
            SET origin_placement_id = c.placement_id, origin_episode_id = c.episode_id, origin_movie_id = c.movie_id
            FROM candidates c JOIN unique_candidates u ON u.video_id = c.video_id
            WHERE r.video_id = c.video_id AND r.position_seconds > 0
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE series_viewing_progress (
                id UUID NOT NULL,
                user_id UUID NOT NULL,
                series_id UUID NOT NULL,
                last_played_at TIMESTAMPTZ NOT NULL,
                completed_episode_id UUID DEFAULT NULL,
                completed_at TIMESTAMPTZ DEFAULT NULL,
                CONSTRAINT series_viewing_progress_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_series_viewing_progress_user_id_series_id UNIQUE (user_id, series_id),
                CONSTRAINT chk_series_viewing_progress_completion_time CHECK (completed_at IS NULL OR completed_at <= last_played_at),
                CONSTRAINT fk_series_viewing_progress_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_series_viewing_progress_series_id FOREIGN KEY (series_id) REFERENCES tv_series (id) ON DELETE CASCADE,
                CONSTRAINT fk_series_viewing_progress_completed_episode_id FOREIGN KEY (completed_episode_id) REFERENCES tv_episodes (id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_series_viewing_progress_series_id ON series_viewing_progress (series_id)');
        $this->addSql('CREATE INDEX idx_series_viewing_progress_completed_episode_id ON series_viewing_progress (completed_episode_id)');
        $this->addSql('CREATE INDEX idx_series_viewing_progress_user_id_last_played_at ON series_viewing_progress (user_id, last_played_at)');
        foreach (['insert', 'update', 'delete'] as $event) {
            $this->addSql('DROP TRIGGER query_capture_' . $event . ' ON resume_positions');
            $referencing = match ($event) {
                'insert' => 'NEW TABLE AS query_new_rows',
                'delete' => 'OLD TABLE AS query_old_rows',
                'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            };
            $this->addSql('CREATE TRIGGER query_capture_' . $event . ' AFTER ' . strtoupper($event) . ' ON resume_positions REFERENCING ' . $referencing
                . " FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{id,user_id,video_id,position_seconds,reported_at,last_played_at,origin_placement_id,origin_episode_id,origin_movie_id}', '{activity,catalog}', '{user}')");
            $this->addSql('CREATE TRIGGER query_capture_' . $event . ' AFTER ' . strtoupper($event) . ' ON series_viewing_progress REFERENCING ' . $referencing
                . " FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{id,user_id,series_id,last_played_at,completed_episode_id,completed_at}', '{activity,catalog}', '{user}')");
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing viewing origin and series progression would discard personal playback history.');
    }
}
