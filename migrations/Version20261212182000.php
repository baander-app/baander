<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212182000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Follow the party timeline: each participant\'s latest sync report and state on the current item, a public ID per queue item, and the receipts that make party commands replay idempotently.';
    }

    public function up(Schema $schema): void
    {
        // The foreign key locks party_sessions against writes while it is added.
        $this->addSql("SET LOCAL lock_timeout = '2s'");

        // The latest report of the participant's following device, and whether that device has
        // loaded the current item and spent its hold on it. The defaults fill existing rows only.
        $this->addSql(<<<'SQL'
            ALTER TABLE party_participants
                ADD COLUMN sync_health text,
                ADD COLUMN item_loaded boolean NOT NULL DEFAULT false,
                ADD COLUMN hold_used boolean NOT NULL DEFAULT false,
                ADD COLUMN reported_position double precision,
                ADD COLUMN reported_drift double precision,
                ADD CONSTRAINT chk_party_participants_sync_health CHECK (sync_health IN ('in_sync', 'catching_up', 'buffering'))
            SQL);
        $this->addSql('ALTER TABLE party_participants ALTER COLUMN item_loaded DROP DEFAULT, ALTER COLUMN hold_used DROP DEFAULT');

        // Members' players name the item a report is about by its public ID.
        $this->addSql('ALTER TABLE party_items ADD COLUMN public_id text');
        $this->addSql("UPDATE party_items SET public_id = translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_')");
        $this->addSql('ALTER TABLE party_items ALTER COLUMN public_id SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_party_items_public_id ON party_items USING btree (public_id)');

        // One row per accepted command: a command sent again with its request ID answers with
        // the revision it produced and changes nothing. The primary key leads with the party, so
        // it also serves the foreign key.
        $this->addSql(<<<'SQL'
            CREATE TABLE party_command_receipts (
                session_id uuid NOT NULL,
                request_id uuid NOT NULL,
                revision bigint NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT party_command_receipts_pkey PRIMARY KEY (session_id, request_id),
                CONSTRAINT chk_party_command_receipts_revision CHECK (revision >= 0)
            )
            SQL);
        $this->addSql('ALTER TABLE party_command_receipts ADD CONSTRAINT fk_party_command_receipts_session_id FOREIGN KEY (session_id) REFERENCES party_sessions (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DROP TABLE party_command_receipts');
        $this->addSql('DROP INDEX uniq_party_items_public_id');
        $this->addSql('ALTER TABLE party_items DROP COLUMN public_id');
        $this->addSql(<<<'SQL'
            ALTER TABLE party_participants
                DROP CONSTRAINT chk_party_participants_sync_health,
                DROP COLUMN sync_health,
                DROP COLUMN item_loaded,
                DROP COLUMN hold_used,
                DROP COLUMN reported_position,
                DROP COLUMN reported_drift
            SQL);
    }
}
