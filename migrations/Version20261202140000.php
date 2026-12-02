<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Key private disc menu sessions by player: add the playback client and one open session per member and client.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        // A session from before this migration names no player, so no client can read or close it.
        $this->addSql('DELETE FROM disc_menu_sessions');
        $this->addSql('ALTER TABLE disc_menu_sessions ADD client_id UUID NOT NULL');
        $this->addSql("CREATE UNIQUE INDEX uniq_disc_menu_sessions_owner_user_id_client_id ON disc_menu_sessions (owner_user_id, client_id) WHERE status IN ('preparing', 'menu', 'content')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('DROP INDEX uniq_disc_menu_sessions_owner_user_id_client_id');
        $this->addSql('ALTER TABLE disc_menu_sessions DROP COLUMN client_id');
    }
}
