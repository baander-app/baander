<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231110000 extends AbstractMigration
{
    private const string JOB_ID = '01a2ce5c-6ad0-7c63-9b7e-3f0f5a9d2c41';

    private const string COLUMNS = 'id,public_id,issue_id,library_id,path,relative_path,hash,size,name_read,condition,page_count,page_sizes,has_text,fully_read,cover_fingerprint,cover_image_id,created_at';

    public function getDescription(): string
    {
        return 'Keep the words that were recognized on pages without text, and how far each file is';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue_page_texts ADD COLUMN words jsonb DEFAULT NULL');
        $this->addSql("ALTER TABLE issue_page_texts ADD CONSTRAINT chk_issue_page_texts_words_array CHECK (jsonb_typeof(words) = 'array')");
        $this->addSql('ALTER TABLE issue_copies ADD COLUMN has_recognized_text boolean DEFAULT FALSE NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE issue_copy_recognitions (
                copy_id uuid NOT NULL,
                page integer DEFAULT 0 NOT NULL,
                attempts smallint DEFAULT 0 NOT NULL,
                retry_at timestamptz DEFAULT NULL,
                CONSTRAINT issue_copy_recognitions_pkey PRIMARY KEY (copy_id),
                CONSTRAINT chk_issue_copy_recognitions_page CHECK (page >= 0),
                CONSTRAINT chk_issue_copy_recognitions_attempts CHECK (attempts >= 0),
                CONSTRAINT fk_issue_copy_recognitions_copy_id FOREIGN KEY (copy_id) REFERENCES issue_copies(id) ON DELETE CASCADE
            )
            SQL);
        $this->captureCopies(self::COLUMNS . ',has_recognized_text');
        $this->addSql(
            <<<'SQL'
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT :id, translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, '45 * * * *', 'messenger', :command, 'active',
                    :description, '[]', sampled.now, sampled.now,
                    date_bin(INTERVAL '1 hour', sampled.now - INTERVAL '45 minutes', TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '105 minutes',
                    sampled.now, 0
                FROM (SELECT clock_timestamp() AS now) AS sampled
                SQL,
            [
                'id' => self::JOB_ID,
                'name' => 'Recognize scanned pages',
                'command' => 'App\\Reading\\Application\\Command\\RecognizePagesCommand',
                'description' => 'Reads the words of magazine pages that have no text while the reading.recognize_text setting is on.',
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::JOB_ID]);
        $this->captureCopies(self::COLUMNS);
        $this->addSql('DROP TABLE issue_copy_recognitions');
        $this->addSql('ALTER TABLE issue_copies DROP COLUMN has_recognized_text');
        $this->addSql('DELETE FROM issue_page_texts WHERE words IS NOT NULL');
        $this->addSql('ALTER TABLE issue_page_texts DROP COLUMN words');
    }

    private function captureCopies(string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')";
        foreach ([
            'insert' => 'AFTER INSERT ON issue_copies FOR EACH ROW',
            'update' => 'BEFORE UPDATE ON issue_copies FOR EACH ROW',
            'delete' => 'BEFORE DELETE ON issue_copies FOR EACH ROW WHEN (pg_trigger_depth() = 0)',
        ] as $event => $when) {
            $this->addSql("DROP TRIGGER query_capture_{$event} ON issue_copies");
            $this->addSql("CREATE TRIGGER query_capture_{$event} {$when} {$capture}");
        }
    }
}
