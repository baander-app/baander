<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220180000 extends AbstractMigration
{
    private const string RENDITION_COLUMNS = 'rendition_key,track_key,source_signature,source_path,format,bitrate,output_directory,state,generation,partial_path,final_path,error,mode,stream_index,output_container,source_hash,failed_aac_implementation';

    public function getDescription(): string
    {
        return 'Mark an audio rendition failure that the next request for the rendition retries.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // A constant default adds the column without a table rewrite; the check scans the table once.
        $this->addSql(<<<'SQL'
ALTER TABLE audio_rendition_runtime
    ADD COLUMN failure_retryable BOOLEAN DEFAULT false NOT NULL,
    ADD CONSTRAINT chk_audio_rendition_runtime_failure_retryable CHECK (
        NOT failure_retryable
        OR (state = 'failed' AND failed_aac_implementation IS NULL)
    )
SQL);
        $this->captureColumns(self::RENDITION_COLUMNS . ',failure_retryable');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // Without the mark a refusal would stay failed until its source changes. A rendition
        // without a row is admitted again by its next request, as a refusal is reopened by it.
        $this->addSql('DELETE FROM audio_rendition_runtime WHERE failure_retryable');
        $this->captureColumns(self::RENDITION_COLUMNS);
        $this->addSql('ALTER TABLE audio_rendition_runtime DROP CONSTRAINT chk_audio_rendition_runtime_failure_retryable, DROP COLUMN failure_retryable');
    }

    private function captureColumns(string $columns): void
    {
        $arguments = "'{" . $columns . "}', '{admin-media}', '{admin}'";
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON audio_rendition_runtime FOR EACH ROW EXECUTE FUNCTION query_live_capture_row({$arguments})");
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_insert AFTER INSERT ON audio_rendition_runtime FOR EACH ROW EXECUTE FUNCTION query_live_capture_row({$arguments})");
    }
}
