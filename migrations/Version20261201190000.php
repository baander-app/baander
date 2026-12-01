<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain title and chapter metadata inspected during a disc backup scan.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE library_disc_backups ADD probe_metadata JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE library_disc_backups DROP probe_metadata');
    }
}
