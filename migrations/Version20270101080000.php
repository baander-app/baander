<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101080000 extends AbstractMigration
{
    private const string JOB_ID = '01a2cfc7-af60-726e-9424-d0ce2a4d848a';

    public function getDescription(): string
    {
        return 'Keep the feeds of podcasts, and episodes whose file the server does not have';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE podcast_feeds (
                show_id uuid NOT NULL,
                library_id uuid NOT NULL,
                -- It can hold the key of a subscriber, so only administrators and the one who added it get to see it.
                address text NOT NULL,
                address_digest text NOT NULL,
                added_by uuid DEFAULT NULL,
                picture text DEFAULT NULL,
                etag text DEFAULT NULL,
                modified text DEFAULT NULL,
                read_at timestamptz DEFAULT NULL,
                -- Null for a feed that is asked no more.
                next_read_at timestamptz DEFAULT NULL,
                failures integer DEFAULT 0 NOT NULL,
                failing_since timestamptz DEFAULT NULL,
                failure text DEFAULT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT podcast_feeds_pkey PRIMARY KEY (show_id),
                CONSTRAINT uniq_podcast_feeds_library_id_address_digest UNIQUE (library_id, address_digest),
                CONSTRAINT chk_podcast_feeds_failure CHECK (failures >= 0 AND (failures > 0) = (failing_since IS NOT NULL) AND (failures > 0) = (failure IS NOT NULL)),
                CONSTRAINT fk_podcast_feeds_show_id FOREIGN KEY (show_id) REFERENCES podcast_shows(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_feeds_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_feeds_added_by FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_podcast_feeds_next_read_at ON podcast_feeds (next_read_at)');
        $this->addSql('CREATE INDEX idx_podcast_feeds_added_by ON podcast_feeds (added_by)');

        $this->addSql(<<<'SQL'
            CREATE TABLE podcast_enclosures (
                episode_id uuid NOT NULL,
                show_id uuid NOT NULL,
                -- The digest of the ID that the feed gives the episode, or else of the address of its file.
                key text NOT NULL,
                address text NOT NULL,
                type text DEFAULT NULL,
                size bigint DEFAULT NULL,
                state text DEFAULT 'none' NOT NULL,
                asked_at timestamptz DEFAULT NULL,
                -- Whether a member asked for it, and not the server that fetches the newest ones ahead.
                is_wanted boolean DEFAULT FALSE NOT NULL,
                turned_at timestamptz DEFAULT NULL,
                attempts integer DEFAULT 0 NOT NULL,
                failure text DEFAULT NULL,
                -- The file of which the server holds a part: the address that answered, and what tells its version.
                part jsonb DEFAULT NULL,
                part_bytes bigint DEFAULT 0 NOT NULL,
                -- The publisher's server sends no parts, so the file has to come in one go.
                is_undivided boolean DEFAULT FALSE NOT NULL,
                kept_at timestamptz DEFAULT NULL,
                CONSTRAINT podcast_enclosures_pkey PRIMARY KEY (episode_id),
                CONSTRAINT uniq_podcast_enclosures_show_id_key UNIQUE (show_id, key),
                CONSTRAINT chk_podcast_enclosures_state CHECK (state IN ('none', 'asked', 'fetching', 'kept', 'failed')),
                CONSTRAINT chk_podcast_enclosures_asked CHECK ((state IN ('asked', 'fetching')) <= (asked_at IS NOT NULL)),
                CONSTRAINT chk_podcast_enclosures_failure CHECK ((state = 'failed') = (failure IS NOT NULL)),
                CONSTRAINT chk_podcast_enclosures_counts CHECK (attempts >= 0 AND part_bytes >= 0),
                CONSTRAINT fk_podcast_enclosures_episode_id FOREIGN KEY (episode_id) REFERENCES podcast_episodes(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_enclosures_show_id FOREIGN KEY (show_id) REFERENCES podcast_shows(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql("CREATE INDEX idx_podcast_enclosures_turned_at ON podcast_enclosures (is_wanted, turned_at) WHERE state IN ('asked', 'fetching')");
        $this->addSql("CREATE INDEX idx_podcast_enclosures_kept_at ON podcast_enclosures (kept_at) WHERE state = 'kept'");

        // An episode whose file is not here has neither path nor digest, and the length that its feed states, 0 when it states none.
        $this->addSql(<<<'SQL'
            ALTER TABLE podcast_episodes
                DROP CONSTRAINT chk_podcast_episodes_condition,
                DROP CONSTRAINT chk_podcast_episodes_readable_has_length,
                DROP CONSTRAINT chk_podcast_episodes_date_source,
                ADD CONSTRAINT chk_podcast_episodes_condition CHECK (condition IN ('readable', 'damaged', 'unsupported', 'awaited')),
                ADD CONSTRAINT chk_podcast_episodes_length CHECK (CASE condition WHEN 'readable' THEN length_ms > 0 WHEN 'awaited' THEN length_ms >= 0 ELSE length_ms = 0 END),
                ADD CONSTRAINT chk_podcast_episodes_awaited_has_no_file CHECK ((condition = 'awaited') = (hash = '') AND (condition <> 'awaited' OR (path IS NULL AND size = 0))),
                ADD CONSTRAINT chk_podcast_episodes_date_source CHECK (date_source IN ('corrected', 'feed', 'tag', 'sidecar', 'name', 'year', 'seen', 'file'))
            SQL);
        $this->addSql(
            <<<'SQL'
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT :id, translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, '*/15 * * * *', 'messenger', :command, 'active',
                    :description, '[]', sampled.now, sampled.now,
                    date_bin(INTERVAL '15 minutes', sampled.now, TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '15 minutes',
                    sampled.now, 0
                FROM (SELECT clock_timestamp() AS now) AS sampled
                SQL,
            [
                'id' => self::JOB_ID,
                'name' => 'Look for new podcast episodes',
                'command' => 'App\\SpokenAudio\\Application\\Command\\ReadDueFeedsCommand',
                'description' => 'Reads the feeds of podcasts, every hour for those that had an episode lately and more rarely for others.',
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::JOB_ID]);
        $this->addSql('DELETE FROM podcast_shows WHERE id IN (SELECT show_id FROM podcast_feeds)');
        $this->addSql('DROP TABLE podcast_enclosures');
        $this->addSql('DROP TABLE podcast_feeds');
        $this->addSql(<<<'SQL'
            ALTER TABLE podcast_episodes
                DROP CONSTRAINT chk_podcast_episodes_condition,
                DROP CONSTRAINT chk_podcast_episodes_length,
                DROP CONSTRAINT chk_podcast_episodes_awaited_has_no_file,
                DROP CONSTRAINT chk_podcast_episodes_date_source,
                ADD CONSTRAINT chk_podcast_episodes_condition CHECK (condition IN ('readable', 'damaged', 'unsupported')),
                ADD CONSTRAINT chk_podcast_episodes_readable_has_length CHECK (length_ms >= 0 AND (condition = 'readable') = (length_ms > 0)),
                ADD CONSTRAINT chk_podcast_episodes_date_source CHECK (date_source IN ('corrected', 'tag', 'sidecar', 'name', 'year', 'file'))
            SQL);
    }
}
