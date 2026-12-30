<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the bookmarks that members set on the pages of issues';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE page_marks (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                issue_id uuid NOT NULL,
                page integer NOT NULL,
                -- Without a bound here, because joined issues keep the text of two notes in one.
                note text DEFAULT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT page_marks_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_page_marks_public_id UNIQUE (public_id),
                CONSTRAINT uniq_page_marks_user_id_issue_id_page UNIQUE (user_id, issue_id, page),
                CONSTRAINT chk_page_marks_page CHECK (page > 0),
                CONSTRAINT fk_page_marks_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_page_marks_issue_id FOREIGN KEY (issue_id) REFERENCES publication_issues(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_page_marks_issue_id ON page_marks (issue_id)');

        // The deletion of an account or an issue is captured once, there.
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{id,public_id,user_id,issue_id,page,note,created_at,updated_at}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON page_marks {$rows} {$capture}");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE page_marks');
    }
}
