<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Coordinate subtitle selections through the playback command fence.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE playback_commands DROP CONSTRAINT playback_commands_type_check');
        $this->addSql("ALTER TABLE playback_commands ADD CONSTRAINT playback_commands_type_check CHECK(type IN ('prepare','quiesce','start','stop','play','pause','seek','load','observe','volume','queue','advance','subtitle'))");
        $this->addSql('DROP INDEX idx_playback_commands_pending_controls');
        $this->addSql("CREATE INDEX idx_playback_commands_pending_controls ON playback_commands (session_id, created_at) WHERE acknowledged_at IS NULL AND type IN ('play', 'pause', 'seek', 'load', 'stop', 'volume', 'queue', 'advance', 'subtitle')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE playback_commands DROP CONSTRAINT playback_commands_type_check');
        $this->addSql("ALTER TABLE playback_commands ADD CONSTRAINT playback_commands_type_check CHECK(type IN ('prepare','quiesce','start','stop','play','pause','seek','load','observe','volume','queue','advance'))");
        $this->addSql('DROP INDEX idx_playback_commands_pending_controls');
        $this->addSql("CREATE INDEX idx_playback_commands_pending_controls ON playback_commands (session_id, created_at) WHERE acknowledged_at IS NULL AND type IN ('play', 'pause', 'seek', 'load', 'stop', 'volume', 'queue', 'advance')");
    }
}
