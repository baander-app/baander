<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230000000 extends AbstractMigration
{
    /** The columns of the captured tables whose change a client can see. */
    private const array CAPTURED = [
        'audiobooks' => 'id,public_id,library_id,title,subtitle,authors,narrators,series,series_place,published_year,publisher,description,asin,isbn,locked_fields,length_ms,cover_image_id,created_at',
        'audiobook_files' => 'id,public_id,book_id,library_id,path,relative_path,hash,size,condition,length_ms,codec,stream_index,channels,tags,position,created_at',
    ];

    public function getDescription(): string
    {
        return 'Keep audiobooks with their files and the chapters of these';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE audiobooks (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                title text NOT NULL,
                subtitle text DEFAULT NULL,
                authors jsonb NOT NULL,
                narrators jsonb NOT NULL,
                series text DEFAULT NULL,
                series_place text DEFAULT NULL,
                published_year smallint DEFAULT NULL,
                publisher text DEFAULT NULL,
                description text DEFAULT NULL,
                asin text DEFAULT NULL,
                isbn text DEFAULT NULL,
                described jsonb NOT NULL,
                locked_fields jsonb NOT NULL,
                length_ms bigint NOT NULL,
                cover_image_id uuid DEFAULT NULL,
                cover_hash text DEFAULT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT audiobooks_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_audiobooks_public_id UNIQUE (public_id),
                CONSTRAINT chk_audiobooks_length_ms CHECK (length_ms >= 0),
                CONSTRAINT fk_audiobooks_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
                CONSTRAINT fk_audiobooks_cover_image_id FOREIGN KEY (cover_image_id) REFERENCES images(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_audiobooks_library_id ON audiobooks (library_id)');
        $this->addSql('CREATE INDEX idx_audiobooks_cover_image_id ON audiobooks (cover_image_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE audiobook_files (
                id uuid NOT NULL,
                public_id text NOT NULL,
                book_id uuid NOT NULL,
                library_id uuid NOT NULL,
                -- Null when another file took the path and where this one went is not known.
                path text DEFAULT NULL,
                relative_path text NOT NULL,
                import_folder text DEFAULT NULL,
                hash text NOT NULL,
                audio_hash text DEFAULT NULL,
                size bigint NOT NULL,
                condition text NOT NULL,
                length_ms bigint NOT NULL,
                codec text DEFAULT NULL,
                stream_index smallint DEFAULT NULL,
                channels smallint DEFAULT NULL,
                has_cover boolean NOT NULL,
                tags jsonb NOT NULL,
                placed boolean NOT NULL,
                position integer DEFAULT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT audiobook_files_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_audiobook_files_public_id UNIQUE (public_id),
                -- Deferred, because files that swap their names move one statement after the other.
                CONSTRAINT uniq_audiobook_files_library_id_path UNIQUE (library_id, path) DEFERRABLE INITIALLY DEFERRED,
                CONSTRAINT chk_audiobook_files_condition CHECK (condition IN ('readable', 'damaged', 'unsupported')),
                CONSTRAINT chk_audiobook_files_readable_has_length CHECK (length_ms >= 0 AND (condition = 'readable') = (length_ms > 0)),
                CONSTRAINT chk_audiobook_files_path CHECK ((path IS NULL) = (import_folder IS NULL)),
                CONSTRAINT chk_audiobook_files_position CHECK (position > 0),
                CONSTRAINT fk_audiobook_files_book_id FOREIGN KEY (book_id) REFERENCES audiobooks(id) ON DELETE CASCADE,
                CONSTRAINT fk_audiobook_files_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_audiobook_files_book_id ON audiobook_files (book_id)');
        $this->addSql('CREATE INDEX idx_audiobook_files_library_id_hash ON audiobook_files (library_id, hash)');
        $this->addSql('CREATE INDEX idx_audiobook_files_library_id_audio_hash ON audiobook_files (library_id, audio_hash)');
        // Ordered by bytes, whatever the collation, so that the folders below one are a range.
        $this->addSql('CREATE INDEX idx_audiobook_files_library_id_import_folder ON audiobook_files (library_id, import_folder text_pattern_ops)');
        $this->addSql(<<<'SQL'
            CREATE TABLE audiobook_chapters (
                file_id uuid NOT NULL,
                position integer NOT NULL,
                title text DEFAULT NULL,
                start_ms bigint NOT NULL,
                end_ms bigint NOT NULL,
                CONSTRAINT audiobook_chapters_pkey PRIMARY KEY (file_id, position),
                CONSTRAINT chk_audiobook_chapters_span CHECK (start_ms >= 0 AND end_ms > start_ms),
                CONSTRAINT fk_audiobook_chapters_file_id FOREIGN KEY (file_id) REFERENCES audiobook_files(id) ON DELETE CASCADE
            )
            SQL);

        foreach (self::CAPTURED as $table => $columns) {
            $this->captureRows($table, $columns);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE audiobook_chapters');
        $this->addSql('DROP TABLE audiobook_files');
        $this->addSql('DROP TABLE audiobooks');
    }

    /** The deletion of a parent is captured once, at the parent. */
    private function captureRows(string $table, string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')";
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON {$table} FOR EACH ROW {$capture}");
        $this->addSql("CREATE TRIGGER query_capture_update BEFORE UPDATE ON {$table} FOR EACH ROW {$capture}");
        $this->addSql("CREATE TRIGGER query_capture_delete BEFORE DELETE ON {$table} FOR EACH ROW WHEN (pg_trigger_depth() = 0) {$capture}");
    }
}
