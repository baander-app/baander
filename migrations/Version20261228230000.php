<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228230000 extends AbstractMigration
{
    private const string JOB_ID = '01a2be9d-812d-7f2d-91f7-66e5385e0ce8';

    public function getDescription(): string
    {
        return 'Keep how each song sounds, measured from its file';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE song_sounds (
                song_id uuid NOT NULL,
                version smallint NOT NULL,
                file_hash text DEFAULT NULL,
                sound jsonb DEFAULT NULL,
                measured_at timestamptz NOT NULL,
                retry_at timestamptz DEFAULT NULL,
                CONSTRAINT song_sounds_pkey PRIMARY KEY (song_id),
                CONSTRAINT chk_song_sounds_sound_array CHECK (jsonb_typeof(sound) = 'array'),
                CONSTRAINT chk_song_sounds_retry_has_no_sound CHECK (retry_at IS NULL OR sound IS NULL),
                CONSTRAINT fk_song_sounds_song_id FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_song_sounds_measured_at ON song_sounds (measured_at)');
        // They compared default values, so each named the same songs with the full score.
        $this->addSql("DELETE FROM recommendations WHERE origin = 'generator' AND name = 'content'");
        $this->addSql(
            <<<'SQL'
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT :id, translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, '15 * * * *', 'messenger', :command, 'active',
                    :description, '[]', sampled.now, sampled.now,
                    date_bin(INTERVAL '1 hour', sampled.now - INTERVAL '15 minutes', TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '75 minutes',
                    sampled.now, 0
                FROM (SELECT clock_timestamp() AS now) AS sampled
                SQL,
            [
                'id' => self::JOB_ID,
                'name' => 'Measure how songs sound',
                'command' => 'App\\Recommendation\\Application\\Command\\MeasureSongSoundsCommand',
                'description' => 'Listens to new and changed songs while the recommendations.auto_generate setting is on.',
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::JOB_ID]);
        $this->addSql('DROP TABLE song_sounds');
    }
}
