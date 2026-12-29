<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep where members are in audiobooks, and find books by folded names';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE listening_positions (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                audiobook_id uuid NOT NULL,
                audiobook_file_id uuid DEFAULT NULL,
                offset_ms bigint DEFAULT NULL,
                time_ms bigint DEFAULT NULL,
                observed_at timestamptz DEFAULT NULL,
                finished_at timestamptz DEFAULT NULL,
                speed smallint DEFAULT NULL,
                CONSTRAINT listening_positions_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_listening_positions_user_id_audiobook_id UNIQUE (user_id, audiobook_id),
                CONSTRAINT chk_listening_positions_place CHECK (
                    num_nonnulls(offset_ms, time_ms) IN (0, 2)
                    AND (audiobook_file_id IS NULL OR offset_ms IS NOT NULL)
                    AND offset_ms >= 0 AND time_ms >= 0
                ),
                CONSTRAINT chk_listening_positions_finished CHECK (finished_at IS NULL OR time_ms IS NULL),
                CONSTRAINT chk_listening_positions_observed CHECK (observed_at IS NOT NULL OR num_nonnulls(time_ms, finished_at) = 0),
                CONSTRAINT chk_listening_positions_speed CHECK (speed BETWEEN 50 AND 300 AND speed % 5 = 0),
                CONSTRAINT fk_listening_positions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_listening_positions_audiobook_id FOREIGN KEY (audiobook_id) REFERENCES audiobooks(id) ON DELETE CASCADE,
                CONSTRAINT fk_listening_positions_audiobook_file_id FOREIGN KEY (audiobook_file_id) REFERENCES audiobook_files(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_listening_positions_audiobook_id ON listening_positions (audiobook_id)');
        $this->addSql('CREATE INDEX idx_listening_positions_audiobook_file_id ON listening_positions (audiobook_file_id)');
        $this->capturePositions();

        $this->addSql(<<<'SQL'
            ALTER TABLE audiobooks
                ADD COLUMN search_key text NOT NULL DEFAULT '',
                ADD COLUMN author_keys jsonb NOT NULL DEFAULT '[]',
                ADD COLUMN series_key text DEFAULT NULL
            SQL);
        // The import and the corrections compute the keys; the defaults serve the statement above alone.
        $this->addSql('ALTER TABLE audiobooks ALTER COLUMN search_key DROP DEFAULT, ALTER COLUMN author_keys DROP DEFAULT');
        $this->addSql('CREATE INDEX idx_audiobooks_title_id ON audiobooks (title, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_audiobooks_title_id');
        $this->addSql('ALTER TABLE audiobooks DROP COLUMN search_key, DROP COLUMN author_keys, DROP COLUMN series_key');
        $this->addSql('DROP TABLE listening_positions');
    }

    /** The deletion of a parent is captured once, at the parent. */
    private function capturePositions(): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{user_id,audiobook_id,audiobook_file_id,offset_ms,time_ms,finished_at,speed}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON listening_positions {$rows} {$capture}");
        }
    }
}
