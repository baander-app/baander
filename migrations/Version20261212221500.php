<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212221500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep what each party queue item showed when it was added: its title, its artist or series, its artwork and the name of the member who added it.';
    }

    public function up(Schema $schema): void
    {
        // Adding columns takes ACCESS EXCLUSIVE on party_items, which every party turn reads.
        $this->addSql("SET LOCAL lock_timeout = '2s'");

        // Members who cannot see an item's library, and the recap after its media or its adder's
        // account is deleted, show these. The default fills existing rows only.
        $this->addSql(<<<'SQL'
            ALTER TABLE party_items
                ADD COLUMN title text NOT NULL DEFAULT '',
                ADD COLUMN subtitle text,
                ADD COLUMN artwork text,
                ADD COLUMN added_by_name text
            SQL);
        $this->addSql('ALTER TABLE party_items ALTER COLUMN title DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql(<<<'SQL'
            ALTER TABLE party_items
                DROP COLUMN title,
                DROP COLUMN subtitle,
                DROP COLUMN artwork,
                DROP COLUMN added_by_name
            SQL);
    }
}
