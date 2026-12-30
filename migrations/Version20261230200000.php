<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230200000 extends AbstractMigration
{
    /** The columns of the captured tables whose change a client can see. */
    private const array CAPTURED = [
        'podcast_shows' => 'id,public_id,library_id,folder,title,author,description,feed_url,locked_fields,ordered_by_number,cover_image_id,created_at',
        'podcast_episodes' => 'id,public_id,show_id,library_id,path,relative_path,hash,size,condition,length_ms,codec,stream_index,channels,title,published_at,published_on,date_source,season,number,description,guid,locked_fields,cover_image_id,created_at',
    ];

    public function getDescription(): string
    {
        return 'Keep podcast shows with their episodes, and what members choose and hear of them';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE podcast_shows (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                -- Null while another show has the folder and the episodes of this one were not found elsewhere.
                folder text DEFAULT NULL,
                title text NOT NULL,
                author text DEFAULT NULL,
                description text DEFAULT NULL,
                feed_url text DEFAULT NULL,
                described jsonb NOT NULL,
                locked_fields jsonb NOT NULL,
                ordered_by_number boolean NOT NULL,
                cover_image_id uuid DEFAULT NULL,
                cover_hash text DEFAULT NULL,
                search_key text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT podcast_shows_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_podcast_shows_public_id UNIQUE (public_id),
                -- Deferred, because shows that swap their folders move one statement after the other.
                CONSTRAINT uniq_podcast_shows_library_id_folder UNIQUE (library_id, folder) DEFERRABLE INITIALLY DEFERRED,
                CONSTRAINT fk_podcast_shows_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_shows_cover_image_id FOREIGN KEY (cover_image_id) REFERENCES images(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_podcast_shows_cover_image_id ON podcast_shows (cover_image_id)');
        $this->addSql('CREATE INDEX idx_podcast_shows_title_id ON podcast_shows (title, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE podcast_episodes (
                id uuid NOT NULL,
                public_id text NOT NULL,
                show_id uuid NOT NULL,
                library_id uuid NOT NULL,
                -- Null when another file took the path and where this one went is not known.
                path text DEFAULT NULL,
                relative_path text NOT NULL,
                hash text NOT NULL,
                audio_hash text DEFAULT NULL,
                size bigint NOT NULL,
                condition text NOT NULL,
                length_ms bigint NOT NULL,
                codec text DEFAULT NULL,
                stream_index smallint DEFAULT NULL,
                channels smallint DEFAULT NULL,
                embedded_cover_hash text DEFAULT NULL,
                tags jsonb NOT NULL,
                title text NOT NULL,
                published_at timestamptz NOT NULL,
                published_on date NOT NULL,
                date_source text NOT NULL,
                season integer DEFAULT NULL,
                number integer DEFAULT NULL,
                description text DEFAULT NULL,
                guid text DEFAULT NULL,
                described jsonb NOT NULL,
                locked_fields jsonb NOT NULL,
                cover_image_id uuid DEFAULT NULL,
                cover_hash text DEFAULT NULL,
                search_key text NOT NULL,
                sort_key text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT podcast_episodes_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_podcast_episodes_public_id UNIQUE (public_id),
                -- Deferred, because files that swap their names move one statement after the other.
                CONSTRAINT uniq_podcast_episodes_library_id_path UNIQUE (library_id, path) DEFERRABLE INITIALLY DEFERRED,
                CONSTRAINT chk_podcast_episodes_condition CHECK (condition IN ('readable', 'damaged', 'unsupported')),
                CONSTRAINT chk_podcast_episodes_readable_has_length CHECK (length_ms >= 0 AND (condition = 'readable') = (length_ms > 0)),
                CONSTRAINT chk_podcast_episodes_date_source CHECK (date_source IN ('corrected', 'tag', 'sidecar', 'name', 'year', 'file')),
                CONSTRAINT fk_podcast_episodes_show_id FOREIGN KEY (show_id) REFERENCES podcast_shows(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_episodes_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_episodes_cover_image_id FOREIGN KEY (cover_image_id) REFERENCES images(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_podcast_episodes_show_id_published_at ON podcast_episodes (show_id, published_at)');
        $this->addSql('CREATE INDEX idx_podcast_episodes_library_id_hash ON podcast_episodes (library_id, hash)');
        $this->addSql('CREATE INDEX idx_podcast_episodes_library_id_audio_hash ON podcast_episodes (library_id, audio_hash)');
        $this->addSql('CREATE INDEX idx_podcast_episodes_cover_image_id ON podcast_episodes (cover_image_id)');
        $this->addSql('CREATE INDEX idx_podcast_episodes_published_at_id ON podcast_episodes (published_at, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE podcast_chapters (
                episode_id uuid NOT NULL,
                position integer NOT NULL,
                title text DEFAULT NULL,
                start_ms bigint NOT NULL,
                end_ms bigint NOT NULL,
                CONSTRAINT podcast_chapters_pkey PRIMARY KEY (episode_id, position),
                CONSTRAINT chk_podcast_chapters_span CHECK (start_ms >= 0 AND end_ms > start_ms),
                CONSTRAINT fk_podcast_chapters_episode_id FOREIGN KEY (episode_id) REFERENCES podcast_episodes(id) ON DELETE CASCADE
            )
            SQL);
        foreach (self::CAPTURED as $table => $columns) {
            $capture = "EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')";
            $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON {$table} FOR EACH ROW {$capture}");
            $this->addSql("CREATE TRIGGER query_capture_update BEFORE UPDATE ON {$table} FOR EACH ROW {$capture}");
            // The deletion of a parent is captured once, at the parent.
            $this->addSql("CREATE TRIGGER query_capture_delete BEFORE DELETE ON {$table} FOR EACH ROW WHEN (pg_trigger_depth() = 0) {$capture}");
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE podcast_show_choices (
                user_id uuid NOT NULL,
                show_id uuid NOT NULL,
                oldest_first boolean NOT NULL,
                speed smallint DEFAULT NULL,
                CONSTRAINT podcast_show_choices_pkey PRIMARY KEY (user_id, show_id),
                CONSTRAINT chk_podcast_show_choices_speed CHECK (speed BETWEEN 50 AND 300 AND speed % 5 = 0),
                CONSTRAINT fk_podcast_show_choices_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_show_choices_show_id FOREIGN KEY (show_id) REFERENCES podcast_shows(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_podcast_show_choices_show_id ON podcast_show_choices (show_id)');
        $this->captureMembers('podcast_show_choices', 'user_id,show_id,oldest_first,speed');

        $this->addSql(<<<'SQL'
            ALTER TABLE listening_positions
                ALTER COLUMN audiobook_id DROP NOT NULL,
                ADD COLUMN podcast_episode_id uuid DEFAULT NULL,
                ADD CONSTRAINT uniq_listening_positions_user_id_podcast_episode_id UNIQUE (user_id, podcast_episode_id),
                ADD CONSTRAINT chk_listening_positions_item CHECK (num_nonnulls(audiobook_id, podcast_episode_id) = 1),
                -- The speed of an episode is that of its show.
                ADD CONSTRAINT chk_listening_positions_of_book CHECK (audiobook_id IS NOT NULL OR num_nonnulls(audiobook_file_id, speed) = 0)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE listening_positions
                ADD CONSTRAINT fk_listening_positions_podcast_episode_id FOREIGN KEY (podcast_episode_id) REFERENCES podcast_episodes(id) ON DELETE CASCADE
            SQL);
        $this->addSql('CREATE INDEX idx_listening_positions_podcast_episode_id ON listening_positions (podcast_episode_id)');
        $this->captureMembers('listening_positions', 'user_id,audiobook_id,podcast_episode_id,audiobook_file_id,offset_ms,time_ms,finished_at,speed');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM listening_positions WHERE podcast_episode_id IS NOT NULL');
        $this->captureMembers('listening_positions', 'user_id,audiobook_id,audiobook_file_id,offset_ms,time_ms,finished_at,speed');
        $this->addSql(<<<'SQL'
            ALTER TABLE listening_positions
                DROP CONSTRAINT chk_listening_positions_item,
                DROP CONSTRAINT chk_listening_positions_of_book,
                DROP COLUMN podcast_episode_id,
                ALTER COLUMN audiobook_id SET NOT NULL
            SQL);
        $this->addSql('DROP TABLE podcast_show_choices');
        $this->addSql('DROP TABLE podcast_chapters');
        $this->addSql('DROP TABLE podcast_episodes');
        $this->addSql('DROP TABLE podcast_shows');
    }

    /** The deletion of a parent is captured once, at the parent. */
    private function captureMembers(string $table, string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{{$columns}}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE OR REPLACE TRIGGER query_capture_{$event} AFTER {$event} ON {$table} {$rows} {$capture}");
        }
    }
}
