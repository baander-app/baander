<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember when the invited user declined a party invitation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE party_invitations ADD COLUMN declined_at timestamptz');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE party_invitations DROP COLUMN declined_at');
    }
}
