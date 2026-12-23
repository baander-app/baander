<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'End a companion association with its device, and find receiver grants by their owner.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // Forgetting a device used to leave the association of the companion that ran on it.
        $this->addSql(<<<'SQL'
            DELETE FROM companion_associations association
             WHERE NOT EXISTS (
                   SELECT 1 FROM devices device
                    WHERE device.device_id = association.device_id AND device.user_id = association.user_id)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE companion_associations
                ADD CONSTRAINT fk_companion_associations_device_id_user_id
                FOREIGN KEY (device_id, user_id) REFERENCES devices (device_id, user_id) ON DELETE CASCADE
            SQL);
        $this->addSql('CREATE INDEX idx_receiver_playback_grants_user_id_session_id ON receiver_playback_grants (user_id, session_id)');
        $this->addSql('DROP INDEX idx_receiver_playback_grants_session_id_user_id');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('CREATE INDEX idx_receiver_playback_grants_session_id_user_id ON receiver_playback_grants (session_id, user_id)');
        $this->addSql('DROP INDEX idx_receiver_playback_grants_user_id_session_id');
        $this->addSql('ALTER TABLE companion_associations DROP CONSTRAINT fk_companion_associations_device_id_user_id');
    }
}
