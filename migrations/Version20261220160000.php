<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add receiver grant renewal token hashes for CAF receiver renewal.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE receiver_playback_grants ADD COLUMN renewal_token_hash text DEFAULT NULL');
        $this->addSql('ALTER TABLE receiver_playback_grants ADD CONSTRAINT uniq_receiver_playback_grants_renewal_token_hash UNIQUE (renewal_token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE receiver_playback_grants DROP CONSTRAINT uniq_receiver_playback_grants_renewal_token_hash');
        $this->addSql('ALTER TABLE receiver_playback_grants DROP COLUMN renewal_token_hash');
    }
}
