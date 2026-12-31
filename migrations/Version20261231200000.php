<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231200000 extends AbstractMigration
{
    /** The columns of the captured catalog tables whose change a client can see. */
    private const array LIBRARY_TABLES = [
        'books' => 'id,public_id,library_id,title,authors,series,series_number,published_year,publisher,language,description,locked_fields,created_at',
        'book_files' => 'id,public_id,book_id,library_id,path,relative_path,hash,size,placed,condition,stated,identifier,text_digest,numbering,layout,character_count,rules_version,cover_image_id,created_at',
    ];

    /** The columns of what a member leaves in a book. */
    private const array MEMBER_TABLES = [
        'book_positions' => 'user_id,book_id,numbering,section,char_index,characters_before,read_at',
        'book_marks' => 'id,public_id,user_id,book_id,numbering,section,char_index,note,text,color,created_at,updated_at',
        'book_loves' => 'book_id,user_id,loved_at',
    ];

    public function getDescription(): string
    {
        return 'Keep books with their files and texts, where members stopped reading, what they marked and which books they love';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE books (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                title text NOT NULL,
                authors jsonb NOT NULL,
                series text DEFAULT NULL,
                series_number text DEFAULT NULL,
                published_year smallint DEFAULT NULL,
                publisher text DEFAULT NULL,
                language text DEFAULT NULL,
                description text DEFAULT NULL,
                locked_fields jsonb NOT NULL,
                title_key text NOT NULL,
                author_keys jsonb NOT NULL,
                series_key text DEFAULT NULL,
                search_key text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT books_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_books_public_id UNIQUE (public_id),
                CONSTRAINT chk_books_series_number CHECK (series_number IS NULL OR series IS NOT NULL),
                CONSTRAINT fk_books_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_books_library_id ON books (library_id)');
        $this->addSql('CREATE INDEX idx_books_title_id ON books (title, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE book_files (
                id uuid NOT NULL,
                public_id text NOT NULL,
                book_id uuid NOT NULL,
                library_id uuid NOT NULL,
                path text NOT NULL,
                relative_path text NOT NULL,
                hash text NOT NULL,
                size bigint NOT NULL,
                placed boolean NOT NULL,
                condition text NOT NULL,
                stated jsonb NOT NULL,
                identifier text DEFAULT NULL,
                text_digest text DEFAULT NULL,
                numbering text DEFAULT NULL,
                layout jsonb NOT NULL,
                character_count integer NOT NULL,
                rules_version integer NOT NULL,
                cover_image_id uuid DEFAULT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT book_files_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_book_files_public_id UNIQUE (public_id),
                -- Deferred, because two files that swap their names move in two statements.
                CONSTRAINT uniq_book_files_library_id_path UNIQUE (library_id, path) DEFERRABLE INITIALLY DEFERRED,
                CONSTRAINT chk_book_files_condition CHECK (condition IN ('readable', 'damaged', 'protected', 'unsupported')),
                CONSTRAINT chk_book_files_readable_has_places CHECK ((condition = 'readable') = (numbering IS NOT NULL)),
                CONSTRAINT chk_book_files_character_count CHECK (character_count >= 0),
                CONSTRAINT fk_book_files_book_id FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE,
                CONSTRAINT fk_book_files_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
                CONSTRAINT fk_book_files_cover_image_id FOREIGN KEY (cover_image_id) REFERENCES images(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_book_files_book_id ON book_files (book_id)');
        $this->addSql('CREATE INDEX idx_book_files_library_id_hash ON book_files (library_id, hash)');
        $this->addSql('CREATE INDEX idx_book_files_library_id_text_digest ON book_files (library_id, text_digest)');
        $this->addSql('CREATE INDEX idx_book_files_library_id_identifier ON book_files (library_id, identifier)');
        $this->addSql('CREATE INDEX idx_book_files_cover_image_id ON book_files (cover_image_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE book_section_texts (
                file_id uuid NOT NULL,
                section integer NOT NULL,
                text text NOT NULL,
                blocks jsonb NOT NULL,
                CONSTRAINT book_section_texts_pkey PRIMARY KEY (file_id, section),
                CONSTRAINT chk_book_section_texts_section CHECK (section > 0),
                CONSTRAINT fk_book_section_texts_file_id FOREIGN KEY (file_id) REFERENCES book_files(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE book_passages (
                file_id uuid NOT NULL,
                section integer NOT NULL,
                start_index integer NOT NULL,
                end_index integer NOT NULL,
                text text NOT NULL,
                CONSTRAINT book_passages_pkey PRIMARY KEY (file_id, section, start_index),
                CONSTRAINT chk_book_passages_span CHECK (start_index >= 0 AND end_index > start_index),
                CONSTRAINT fk_book_passages_file_id FOREIGN KEY (file_id) REFERENCES book_files(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_book_passages_text_pgroonga_ngram ON book_passages
                USING pgroonga (text) WITH (tokenizer='TokenNgram', normalizers='NormalizerNFKC150')
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE book_positions (
                user_id uuid NOT NULL,
                book_id uuid NOT NULL,
                numbering text DEFAULT NULL,
                section integer DEFAULT NULL,
                char_index integer DEFAULT NULL,
                text_before text DEFAULT NULL,
                text_after text DEFAULT NULL,
                characters_before integer DEFAULT NULL,
                observed_at timestamptz NOT NULL,
                read_at timestamptz DEFAULT NULL,
                CONSTRAINT book_positions_pkey PRIMARY KEY (user_id, book_id),
                CONSTRAINT chk_book_positions_place CHECK (
                    num_nonnulls(numbering, section, char_index, text_before, text_after, characters_before) IN (0, 6)
                    AND section > 0 AND char_index >= 0 AND characters_before >= 0
                ),
                CONSTRAINT fk_book_positions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_book_positions_book_id FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_book_positions_book_id ON book_positions (book_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE book_marks (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                book_id uuid NOT NULL,
                numbering text NOT NULL,
                section integer NOT NULL,
                char_index integer NOT NULL,
                text_before text NOT NULL,
                text_after text NOT NULL,
                -- Without a bound here, because joined books keep the text of two notes in one.
                note text DEFAULT NULL,
                passage text DEFAULT NULL,
                text text DEFAULT NULL,
                color text DEFAULT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT book_marks_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_book_marks_public_id UNIQUE (public_id),
                CONSTRAINT chk_book_marks_place CHECK (section > 0 AND char_index >= 0),
                CONSTRAINT chk_book_marks_highlight CHECK (num_nonnulls(passage, text, color) IN (0, 3)),
                CONSTRAINT chk_book_marks_color CHECK (color IN ('yellow', 'green', 'blue', 'pink')),
                CONSTRAINT fk_book_marks_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_book_marks_book_id FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_book_marks_user_id_book_id_numbering_section_char_index ON book_marks (user_id, book_id, numbering, section, char_index)
                WHERE (color IS NULL)
            SQL);
        $this->addSql('CREATE INDEX idx_book_marks_user_id_book_id ON book_marks (user_id, book_id)');
        $this->addSql('CREATE INDEX idx_book_marks_book_id ON book_marks (book_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE book_loves (
                book_id uuid NOT NULL,
                user_id uuid NOT NULL,
                loved_at timestamptz NOT NULL,
                CONSTRAINT book_loves_pkey PRIMARY KEY (book_id, user_id),
                CONSTRAINT fk_book_loves_book_id FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE,
                CONSTRAINT fk_book_loves_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_book_loves_user_id_loved_at_book_id ON book_loves (user_id, loved_at, book_id)');

        foreach (self::LIBRARY_TABLES as $table => $columns) {
            $this->captureRows($table, $columns);
        }
        foreach (self::MEMBER_TABLES as $table => $columns) {
            $this->captureMembers($table, $columns);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['book_loves', 'book_marks', 'book_positions', 'book_passages', 'book_section_texts', 'book_files', 'books'] as $table) {
            $this->addSql("DROP TABLE {$table}");
        }
    }

    /** The deletion of a parent is captured once, at the parent. */
    private function captureRows(string $table, string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')";
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON {$table} FOR EACH ROW {$capture}");
        $this->addSql("CREATE TRIGGER query_capture_update BEFORE UPDATE ON {$table} FOR EACH ROW {$capture}");
        $this->addSql("CREATE TRIGGER query_capture_delete BEFORE DELETE ON {$table} FOR EACH ROW WHEN (pg_trigger_depth() = 0) {$capture}");
    }

    private function captureMembers(string $table, string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{{$columns}}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON {$table} {$rows} {$capture}");
        }
    }
}
