<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record download children in media_slot_holders, and index the preparing downloads whose lease can lapse.';
    }

    public function up(Schema $schema): void
    {
        // The media worker records a download child on its video slot, as it records a disc menu
        // child. The session share store's slot counts name their kinds and leave downloads out.
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE media_slot_holders DROP CONSTRAINT chk_media_slot_holders_holder_kind');
        $this->addSql("ALTER TABLE media_slot_holders ADD CONSTRAINT chk_media_slot_holders_holder_kind CHECK (holder_kind IN ('video', 'audio', 'disc-menu', 'download'))");
        // The media worker's admission reads preparing downloads whose lease lapsed beside the queue;
        // a download keeps its row after it ends, so the table outgrows the work it holds.
        $this->addSql("CREATE INDEX idx_offline_downloads_lease_expires_at ON offline_downloads (lease_expires_at) WHERE state = 'preparing'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_offline_downloads_lease_expires_at');
        $this->addSql("DELETE FROM media_slot_holders WHERE holder_kind = 'download'");
        $this->addSql('ALTER TABLE media_slot_holders DROP CONSTRAINT chk_media_slot_holders_holder_kind');
        $this->addSql("ALTER TABLE media_slot_holders ADD CONSTRAINT chk_media_slot_holders_holder_kind CHECK (holder_kind IN ('video', 'audio', 'disc-menu'))");
    }
}
