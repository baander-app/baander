<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record on transcode sessions and jobs the party and party item a playback was started for, so a party can count its members\' encoded playbacks and end them, and segment requests can re-check the party\'s playback grant.';
    }

    public function up(Schema $schema): void
    {
        // Adding columns and foreign keys takes ACCESS EXCLUSIVE on transcode_sessions and transcode_jobs,
        // which every playback report and segment request reads.
        $this->addSql("SET LOCAL lock_timeout = '2s'");

        // A playback started outside a party leaves both columns null. Deleting the party or its item
        // only clears the record: the playback then has no party grant to fall back on, and the party's
        // slot count skips it.
        $this->addSql('ALTER TABLE transcode_sessions ADD COLUMN party_id uuid, ADD COLUMN party_item_id uuid');
        $this->addSql('ALTER TABLE transcode_jobs ADD COLUMN party_id uuid, ADD COLUMN party_item_id uuid');
        $this->addSql('ALTER TABLE transcode_sessions ADD CONSTRAINT fk_transcode_sessions_party_id FOREIGN KEY (party_id) REFERENCES party_sessions (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE transcode_sessions ADD CONSTRAINT fk_transcode_sessions_party_item_id FOREIGN KEY (party_item_id) REFERENCES party_items (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE transcode_jobs ADD CONSTRAINT fk_transcode_jobs_party_id FOREIGN KEY (party_id) REFERENCES party_sessions (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE transcode_jobs ADD CONSTRAINT fk_transcode_jobs_party_item_id FOREIGN KEY (party_item_id) REFERENCES party_items (id) ON DELETE SET NULL');

        // The party's slot count and the end of its playbacks find sessions by party; deleting a party
        // or an item finds the rows its foreign keys clear.
        $this->addSql('CREATE INDEX idx_transcode_sessions_party_id ON transcode_sessions USING btree (party_id)');
        $this->addSql('CREATE INDEX idx_transcode_sessions_party_item_id ON transcode_sessions USING btree (party_item_id)');
        $this->addSql('CREATE INDEX idx_transcode_jobs_party_id ON transcode_jobs USING btree (party_id)');
        $this->addSql('CREATE INDEX idx_transcode_jobs_party_item_id ON transcode_jobs USING btree (party_item_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE transcode_sessions DROP COLUMN party_id, DROP COLUMN party_item_id');
        $this->addSql('ALTER TABLE transcode_jobs DROP COLUMN party_id, DROP COLUMN party_item_id');
    }
}
