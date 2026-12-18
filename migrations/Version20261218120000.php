<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the device name a device authorization request sends on its device code, so the issued tokens can carry it.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE oauth_device_codes ADD COLUMN device_name TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE oauth_device_codes DROP COLUMN device_name');
    }
}
