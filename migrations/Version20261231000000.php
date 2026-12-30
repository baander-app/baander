<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the passages that members highlight among their marks, and queue the words of pages beside the page pictures';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE page_marks
                ADD COLUMN text text DEFAULT NULL,
                ADD COLUMN color text DEFAULT NULL,
                ADD COLUMN lines jsonb DEFAULT NULL,
                ADD CONSTRAINT chk_page_marks_passage CHECK (num_nonnulls(text, color, lines) IN (0, 3)),
                ADD CONSTRAINT chk_page_marks_color CHECK (color IN ('yellow', 'green', 'blue', 'pink')),
                DROP CONSTRAINT uniq_page_marks_user_id_issue_id_page
            SQL);
        // One bookmark for each page, and any number of highlights.
        $this->addSql('CREATE UNIQUE INDEX uniq_page_marks_user_id_issue_id_page ON page_marks (user_id, issue_id, page) WHERE color IS NULL');
        $this->addSql('CREATE INDEX idx_page_marks_user_id_issue_id ON page_marks (user_id, issue_id)');
        $this->captureChangesOf('id,public_id,user_id,issue_id,page,note,text,color,lines,created_at,updated_at');

        $this->addSql('ALTER TABLE page_picture_batches ALTER COLUMN width DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM page_picture_batches WHERE width IS NULL');
        $this->addSql('ALTER TABLE page_picture_batches ALTER COLUMN width SET NOT NULL');

        $this->addSql('DELETE FROM page_marks WHERE color IS NOT NULL');
        $this->captureChangesOf('id,public_id,user_id,issue_id,page,note,created_at,updated_at');
        $this->addSql('DROP INDEX idx_page_marks_user_id_issue_id');
        $this->addSql('DROP INDEX uniq_page_marks_user_id_issue_id_page');
        $this->addSql(<<<'SQL'
            ALTER TABLE page_marks
                DROP COLUMN text,
                DROP COLUMN color,
                DROP COLUMN lines,
                ADD CONSTRAINT uniq_page_marks_user_id_issue_id_page UNIQUE (user_id, issue_id, page)
            SQL);
    }

    private function captureChangesOf(string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{{$columns}}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE OR REPLACE TRIGGER query_capture_{$event} AFTER {$event} ON page_marks {$rows} {$capture}");
        }
    }
}
