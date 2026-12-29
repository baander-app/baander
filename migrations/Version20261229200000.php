<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229200000 extends AbstractMigration
{
    /** The columns of the captured catalog tables whose change a client can see. */
    private const array LIBRARY_TABLES = [
        'publications' => 'id,public_id,library_id,title_key,title,title_locked,created_at',
        'publication_issues' => 'id,public_id,library_id,publication_id,issue_date,date_precision,week,number,year,sort_date,sort_number,designation_locked,publication_locked,created_at',
        'issue_copies' => 'id,public_id,issue_id,library_id,path,relative_path,hash,size,name_read,condition,page_count,page_sizes,has_text,fully_read,cover_fingerprint,cover_image_id,created_at',
    ];

    public function getDescription(): string
    {
        return 'Keep publications with their issues, the files and texts of these, and where members stopped reading';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE publications (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                title_key text NOT NULL,
                title text NOT NULL,
                title_locked boolean NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT publications_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_publications_public_id UNIQUE (public_id),
                CONSTRAINT uniq_publications_library_id_title_key UNIQUE (library_id, title_key),
                CONSTRAINT fk_publications_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE publication_issues (
                id uuid NOT NULL,
                public_id text NOT NULL,
                library_id uuid NOT NULL,
                publication_id uuid NOT NULL,
                issue_date date DEFAULT NULL,
                date_precision text DEFAULT NULL,
                week smallint DEFAULT NULL,
                number integer DEFAULT NULL,
                year smallint DEFAULT NULL,
                sort_date date DEFAULT NULL,
                sort_number integer DEFAULT NULL,
                designation_locked boolean NOT NULL,
                publication_locked boolean NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT publication_issues_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_publication_issues_public_id UNIQUE (public_id),
                CONSTRAINT chk_publication_issues_date_precision CHECK (
                    (issue_date IS NULL AND date_precision IS NULL)
                    OR (issue_date IS NOT NULL AND date_precision IS NOT NULL AND date_precision IN ('day', 'month'))
                ),
                CONSTRAINT chk_publication_issues_week_has_year CHECK (week IS NULL OR year IS NOT NULL),
                CONSTRAINT fk_publication_issues_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
                CONSTRAINT fk_publication_issues_publication_id FOREIGN KEY (publication_id) REFERENCES publications(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_publication_issues_publication_id ON publication_issues (publication_id)');
        $this->addSql('CREATE INDEX idx_publication_issues_library_id ON publication_issues (library_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE issue_copies (
                id uuid NOT NULL,
                public_id text NOT NULL,
                issue_id uuid NOT NULL,
                library_id uuid NOT NULL,
                path text NOT NULL,
                relative_path text NOT NULL,
                hash text NOT NULL,
                size bigint NOT NULL,
                name_read boolean NOT NULL,
                condition text NOT NULL,
                page_count integer NOT NULL,
                page_sizes jsonb NOT NULL,
                has_text boolean NOT NULL,
                fully_read boolean NOT NULL,
                cover_fingerprint text DEFAULT NULL,
                cover_image_id uuid DEFAULT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT issue_copies_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_issue_copies_public_id UNIQUE (public_id),
                -- Deferred, because two files that swap their names move in two statements.
                CONSTRAINT uniq_issue_copies_library_id_path UNIQUE (library_id, path) DEFERRABLE INITIALLY DEFERRED,
                CONSTRAINT chk_issue_copies_condition CHECK (condition IN ('readable', 'damaged', 'encrypted', 'unsupported')),
                CONSTRAINT chk_issue_copies_readable_has_pages CHECK ((condition = 'readable') = (page_count > 0)),
                CONSTRAINT fk_issue_copies_issue_id FOREIGN KEY (issue_id) REFERENCES publication_issues(id) ON DELETE CASCADE,
                CONSTRAINT fk_issue_copies_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
                CONSTRAINT fk_issue_copies_cover_image_id FOREIGN KEY (cover_image_id) REFERENCES images(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_issue_copies_library_id_hash ON issue_copies (library_id, hash)');
        $this->addSql('CREATE INDEX idx_issue_copies_issue_id ON issue_copies (issue_id)');
        $this->addSql('CREATE INDEX idx_issue_copies_cover_image_id ON issue_copies (cover_image_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE issue_page_texts (
                copy_id uuid NOT NULL,
                page integer NOT NULL,
                text text NOT NULL,
                CONSTRAINT issue_page_texts_pkey PRIMARY KEY (copy_id, page),
                CONSTRAINT fk_issue_page_texts_copy_id FOREIGN KEY (copy_id) REFERENCES issue_copies(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE reading_positions (
                user_id uuid NOT NULL,
                issue_id uuid NOT NULL,
                page integer DEFAULT NULL,
                observed_at timestamptz NOT NULL,
                read_at timestamptz DEFAULT NULL,
                CONSTRAINT reading_positions_pkey PRIMARY KEY (user_id, issue_id),
                CONSTRAINT chk_reading_positions_page CHECK (page > 0),
                CONSTRAINT fk_reading_positions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_reading_positions_issue_id FOREIGN KEY (issue_id) REFERENCES publication_issues(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_reading_positions_issue_id ON reading_positions (issue_id)');

        foreach (self::LIBRARY_TABLES as $table => $columns) {
            $this->captureRows($table, $columns);
        }
        $this->capturePositions();
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE reading_positions');
        $this->addSql('DROP TABLE issue_page_texts');
        $this->addSql('DROP TABLE issue_copies');
        $this->addSql('DROP TABLE publication_issues');
        $this->addSql('DROP TABLE publications');
    }

    /** The deletion of a parent is captured once, at the parent. */
    private function captureRows(string $table, string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')";
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON {$table} FOR EACH ROW {$capture}");
        $this->addSql("CREATE TRIGGER query_capture_update BEFORE UPDATE ON {$table} FOR EACH ROW {$capture}");
        $this->addSql("CREATE TRIGGER query_capture_delete BEFORE DELETE ON {$table} FOR EACH ROW WHEN (pg_trigger_depth() = 0) {$capture}");
    }

    private function capturePositions(): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{user_id,issue_id,page,read_at}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON reading_positions {$rows} {$capture}");
        }
    }
}
