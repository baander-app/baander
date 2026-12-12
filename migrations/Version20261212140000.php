<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace the party tables: a party has a kind, a queue, participations, bars and join requests, and deleting an account or media no longer deletes a party.';
    }

    public function up(Schema $schema): void
    {
        // Each foreign key locks the table it references against writes while it is added.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // A party used to play one video for its member rows; nothing of it maps onto a queue and
        // participations, so the parties go, and their invitations and events with them.
        $this->addSql('DELETE FROM party_sessions');
        $this->addSql('DROP TABLE party_members');

        $this->addSql('ALTER TABLE party_sessions DROP CONSTRAINT fk_party_sessions_host_user_id');
        $this->addSql(<<<'SQL'
            ALTER TABLE party_sessions
                DROP COLUMN video_id,
                DROP COLUMN transcode_job_id,
                DROP COLUMN playback_state,
                DROP COLUMN wall_clock_position,
                DROP COLUMN playback_started_at,
                DROP COLUMN paused_at_position,
                DROP COLUMN is_active,
                ALTER COLUMN host_user_id DROP NOT NULL,
                ALTER COLUMN max_members DROP DEFAULT,
                ADD COLUMN kind text NOT NULL,
                ADD COLUMN control_shared boolean NOT NULL,
                ADD COLUMN wait_for_everyone boolean NOT NULL,
                ADD COLUMN current_item_id uuid,
                ADD COLUMN play_state text NOT NULL,
                ADD COLUMN anchor_position double precision NOT NULL,
                ADD COLUMN anchor_at timestamptz,
                ADD COLUMN revision bigint NOT NULL,
                ADD COLUMN state_deadline_kind text,
                ADD COLUMN state_deadline_at timestamptz,
                ADD COLUMN deadline_at timestamptz,
                ADD COLUMN ended_at timestamptz,
                ADD CONSTRAINT chk_party_sessions_kind CHECK (kind IN ('watch_party', 'jam')),
                ADD CONSTRAINT chk_party_sessions_play_state CHECK (play_state IN ('playing', 'paused', 'stopped')),
                ADD CONSTRAINT chk_party_sessions_state_deadline CHECK ((state_deadline_kind IS NULL) = (state_deadline_at IS NULL) AND state_deadline_kind IN ('item_start', 'countdown', 'hold', 'tail_end')),
                ADD CONSTRAINT chk_party_sessions_revision CHECK (revision >= 0)
            SQL);
        // A party outlives its host's account; the host role passes on before the account goes.
        $this->addSql('ALTER TABLE party_sessions ADD CONSTRAINT fk_party_sessions_host_user_id FOREIGN KEY (host_user_id) REFERENCES users (id) ON DELETE SET NULL');

        // The queue. An item whose media is deleted stays, without its reference, as unavailable;
        // the check lets only the reference of the item's own media kind be set.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_items (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                position integer NOT NULL,
                media_kind text NOT NULL,
                video_id uuid,
                song_id uuid,
                state text NOT NULL,
                added_by uuid,
                added_at timestamptz NOT NULL,
                CONSTRAINT party_items_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_items_media CHECK ((media_kind = 'video' AND song_id IS NULL) OR (media_kind = 'song' AND video_id IS NULL)),
                CONSTRAINT chk_party_items_state CHECK (state IN ('queued', 'played', 'skipped'))
            )
            SQL);
        $this->addSql('ALTER TABLE party_items ADD CONSTRAINT fk_party_items_session_id FOREIGN KEY (session_id) REFERENCES party_sessions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE party_items ADD CONSTRAINT fk_party_items_video_id FOREIGN KEY (video_id) REFERENCES videos (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE party_items ADD CONSTRAINT fk_party_items_song_id FOREIGN KEY (song_id) REFERENCES songs (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE party_items ADD CONSTRAINT fk_party_items_added_by FOREIGN KEY (added_by) REFERENCES users (id) ON DELETE SET NULL');
        // Leads with the party, so it serves the party's foreign key and reads the queue in order.
        $this->addSql('CREATE INDEX idx_party_items_session_id_position ON party_items USING btree (session_id, position)');
        $this->addSql('CREATE INDEX idx_party_items_video_id ON party_items USING btree (video_id)');
        $this->addSql('CREATE INDEX idx_party_items_song_id ON party_items USING btree (song_id)');
        $this->addSql('CREATE INDEX idx_party_items_added_by ON party_items USING btree (added_by)');
        $this->addSql('ALTER TABLE party_sessions ADD CONSTRAINT fk_party_sessions_current_item_id FOREIGN KEY (current_item_id) REFERENCES party_items (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_party_sessions_current_item_id ON party_sessions USING btree (current_item_id)');

        // One row per user and party: leaving keeps it as the record of having taken part, and
        // joining again resumes it.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_participants (
                id uuid NOT NULL,
                public_id text NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                joined_at timestamptz NOT NULL,
                left_at timestamptz,
                left_reason text,
                member_state text NOT NULL,
                follow_device text,
                lease_expires_at timestamptz,
                audio_profile_id text,
                subtitle_track_id text,
                updated_at timestamptz NOT NULL,
                CONSTRAINT party_participants_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_participants_left CHECK ((left_at IS NULL) = (left_reason IS NULL) AND left_reason IN ('left', 'removed', 'removed_by_administrator', 'access_ended', 'account_deleted', 'party_ended')),
                CONSTRAINT chk_party_participants_member_state CHECK (member_state IN ('following', 'stepped_out', 'away'))
            )
            SQL);
        $this->addSql('ALTER TABLE party_participants ADD CONSTRAINT fk_party_participants_session_id FOREIGN KEY (session_id) REFERENCES party_sessions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE party_participants ADD CONSTRAINT fk_party_participants_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_participants_public_id ON party_participants USING btree (public_id)');
        // Leads with the user, so it also serves the user's foreign key; the party has its own index.
        $this->addSql('CREATE UNIQUE INDEX uniq_party_participants_user_id_session_id ON party_participants USING btree (user_id, session_id)');
        $this->addSql('CREATE INDEX idx_party_participants_session_id ON party_participants USING btree (session_id)');
        // A user takes part live in at most one party at a time, across all parties.
        $this->addSql('CREATE UNIQUE INDEX uniq_party_participants_live ON party_participants USING btree (user_id) WHERE (left_at IS NULL)');

        // Bars and join requests are inserted and deleted, never updated. A join request exists
        // only while it is pending, so one per user and party is one pending request.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_bars (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                source text NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT party_bars_pkey PRIMARY KEY (id),
                CONSTRAINT chk_party_bars_source CHECK (source IN ('declined_by_host', 'removed_by_host', 'removed_by_administrator'))
            )
            SQL);
        $this->addSql('ALTER TABLE party_bars ADD CONSTRAINT fk_party_bars_session_id FOREIGN KEY (session_id) REFERENCES party_sessions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE party_bars ADD CONSTRAINT fk_party_bars_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_bars_user_id_session_id ON party_bars USING btree (user_id, session_id)');
        $this->addSql('CREATE INDEX idx_party_bars_session_id ON party_bars USING btree (session_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE party_join_requests (
                id uuid NOT NULL,
                session_id uuid NOT NULL,
                user_id uuid NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT party_join_requests_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('ALTER TABLE party_join_requests ADD CONSTRAINT fk_party_join_requests_session_id FOREIGN KEY (session_id) REFERENCES party_sessions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE party_join_requests ADD CONSTRAINT fk_party_join_requests_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_join_requests_user_id_session_id ON party_join_requests USING btree (user_id, session_id)');
        $this->addSql('CREATE INDEX idx_party_join_requests_session_id ON party_join_requests USING btree (session_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // The previous schema gave a party one video; a party with a queue has none to return to,
        // so the parties go again, and the previous tables come back empty.
        $this->addSql('DROP TABLE party_join_requests');
        $this->addSql('DROP TABLE party_bars');
        $this->addSql('DROP TABLE party_participants');
        $this->addSql('ALTER TABLE party_sessions DROP CONSTRAINT fk_party_sessions_current_item_id');
        $this->addSql('DROP TABLE party_items');
        $this->addSql('DELETE FROM party_sessions');
        $this->addSql('ALTER TABLE party_sessions DROP CONSTRAINT fk_party_sessions_host_user_id');
        $this->addSql(<<<'SQL'
            ALTER TABLE party_sessions
                DROP COLUMN kind,
                DROP COLUMN control_shared,
                DROP COLUMN wait_for_everyone,
                DROP COLUMN current_item_id,
                DROP COLUMN play_state,
                DROP COLUMN anchor_position,
                DROP COLUMN anchor_at,
                DROP COLUMN revision,
                DROP COLUMN state_deadline_kind,
                DROP COLUMN state_deadline_at,
                DROP COLUMN deadline_at,
                DROP COLUMN ended_at,
                ALTER COLUMN host_user_id SET NOT NULL,
                ALTER COLUMN max_members SET DEFAULT 10,
                ADD COLUMN video_id uuid NOT NULL,
                ADD COLUMN transcode_job_id uuid,
                ADD COLUMN playback_state text DEFAULT 'stopped'::text NOT NULL,
                ADD COLUMN wall_clock_position double precision DEFAULT 0 NOT NULL,
                ADD COLUMN playback_started_at timestamptz,
                ADD COLUMN paused_at_position double precision,
                ADD COLUMN is_active boolean DEFAULT true NOT NULL
            SQL);
        $this->addSql('ALTER TABLE party_sessions ADD CONSTRAINT fk_party_sessions_host_user_id FOREIGN KEY (host_user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE party_sessions ADD CONSTRAINT fk_party_sessions_transcode_job_id FOREIGN KEY (transcode_job_id) REFERENCES transcode_jobs (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE party_sessions ADD CONSTRAINT fk_party_sessions_video_id FOREIGN KEY (video_id) REFERENCES videos (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_party_sessions_is_active ON party_sessions USING btree (is_active)');
        $this->addSql('CREATE INDEX idx_party_sessions_transcode_job_id ON party_sessions USING btree (transcode_job_id)');
        $this->addSql('CREATE INDEX idx_party_sessions_video_id ON party_sessions USING btree (video_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE party_members (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                session_id uuid NOT NULL,
                role text DEFAULT 'member'::text NOT NULL,
                audio_profile_id text,
                subtitle_track_id text,
                last_sync_position double precision DEFAULT 0 NOT NULL,
                last_sync_at timestamptz,
                jitter_compensation double precision DEFAULT 0 NOT NULL,
                is_connected boolean DEFAULT true NOT NULL,
                joined_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT party_members_pkey PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('ALTER TABLE party_members ADD CONSTRAINT fk_party_members_session_id FOREIGN KEY (session_id) REFERENCES party_sessions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE party_members ADD CONSTRAINT fk_party_members_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_party_members_session_id ON party_members USING btree (session_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_members_public_id ON party_members USING btree (public_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_members_user_id_session_id ON party_members USING btree (user_id, session_id)');
    }
}
