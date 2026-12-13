<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record on a party whether an administrator ended it, so its members are told so wherever the end was made.';
    }

    public function up(Schema $schema): void
    {
        // Adding the column and its check takes ACCESS EXCLUSIVE on party_sessions, which every
        // party turn locks.
        $this->addSql("SET LOCAL lock_timeout = '2s'");

        // The default fills the stored parties only: no stored end records an administrator. Every
        // new party states the value itself, as its other columns do.
        $this->addSql(<<<'SQL'
            ALTER TABLE party_sessions
                ADD COLUMN ended_by_administrator boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT chk_party_sessions_ended_by_administrator CHECK (NOT ended_by_administrator OR ended_at IS NOT NULL)
            SQL);
        $this->addSql('ALTER TABLE party_sessions ALTER COLUMN ended_by_administrator DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE party_sessions DROP COLUMN ended_by_administrator');
    }
}
