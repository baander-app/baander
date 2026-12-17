<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add media_slot_holders: the children of each live media worker launch, with their kind, key and the native slot each holds.';
    }

    public function up(Schema $schema): void
    {
        // One row per running child, rewritten by its media worker whenever its children change.
        // The key is the job ID, the audio runtime key or the disc menu session ID, so one text
        // column holds all three; audio keys are not UUIDs. No foreign keys: job cleanup deletes
        // runtime rows while their child may still run. Logged, not UNLOGGED: crash recovery would
        // empty an unlogged table under children that still hold their slots. The generations are
        // bigint because the worker's launch identity and native client generations run to PHP_INT_MAX.
        $this->addSql(<<<'SQL'
            CREATE TABLE media_slot_holders (
                namespace text NOT NULL,
                boot_id text NOT NULL,
                worker_id text NOT NULL,
                launch_generation bigint NOT NULL,
                lease_epoch bigint NOT NULL,
                holder_kind text NOT NULL,
                holder_key text NOT NULL,
                session_id uuid,
                client_id text,
                client_generation bigint,
                launched_at timestamptz NOT NULL,
                CONSTRAINT media_slot_holders_pkey PRIMARY KEY (namespace, boot_id, launch_generation, holder_kind, holder_key),
                CONSTRAINT chk_media_slot_holders_holder_kind CHECK (holder_kind IN ('video', 'audio', 'disc-menu'))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_media_slot_holders_namespace_client_id ON media_slot_holders USING btree (namespace, client_id) WHERE client_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE media_slot_holders');
    }
}
