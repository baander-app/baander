<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Queue the page pictures of PDF files for the media worker, and record its job for them among the slot holders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE page_picture_batches (
                batch_key text NOT NULL,
                source_path text NOT NULL,
                source_hash text NOT NULL,
                width integer NOT NULL,
                first_page integer NOT NULL,
                last_page integer NOT NULL,
                requested_page integer DEFAULT NULL,
                state text NOT NULL,
                outcome text DEFAULT NULL,
                generation integer NOT NULL,
                worker_namespace text DEFAULT NULL,
                worker_boot_id text DEFAULT NULL,
                worker_id text DEFAULT NULL,
                worker_launch_generation bigint DEFAULT NULL,
                worker_lease_epoch bigint DEFAULT NULL,
                claim_token text DEFAULT NULL,
                lease_expires_at timestamptz DEFAULT NULL,
                updated_at timestamptz NOT NULL,
                CONSTRAINT page_picture_batches_pkey PRIMARY KEY (batch_key),
                CONSTRAINT chk_page_picture_batches_state CHECK (state IN ('pending', 'running', 'failed')),
                CONSTRAINT chk_page_picture_batches_outcome CHECK (
                    outcome IS NULL
                    OR (state = 'failed' AND outcome IN ('damaged', 'encrypted', 'limit_reached', 'confinement_unavailable'))),
                CONSTRAINT chk_page_picture_batches_owner CHECK (
                    num_nonnulls(worker_namespace, worker_boot_id, worker_id, worker_launch_generation, worker_lease_epoch, claim_token, lease_expires_at)
                    = CASE state WHEN 'running' THEN 7 ELSE 0 END)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_page_picture_batches_updated_at_batch_key
                ON page_picture_batches (updated_at, batch_key) WHERE state IN ('pending', 'running')
            SQL);
        $this->allowHolderKinds("'video', 'audio', 'disc-menu', 'download', 'page'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM media_slot_holders WHERE holder_kind = 'page'");
        $this->allowHolderKinds("'video', 'audio', 'disc-menu', 'download'");
        $this->addSql('DROP TABLE page_picture_batches');
    }

    private function allowHolderKinds(string $kinds): void
    {
        $this->addSql('ALTER TABLE media_slot_holders DROP CONSTRAINT chk_media_slot_holders_holder_kind');
        $this->addSql("ALTER TABLE media_slot_holders ADD CONSTRAINT chk_media_slot_holders_holder_kind CHECK (holder_kind IN ({$kinds}))");
    }
}
