<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231213000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep how far into a book a place lies, and read the texts of books again for a search that ignores accents';
    }

    public function up(Schema $schema): void
    {
        foreach (['book_positions', 'book_marks'] as $table) {
            $this->addSql("ALTER TABLE {$table} ADD share double precision DEFAULT NULL, ADD CONSTRAINT chk_{$table}_share CHECK (share BETWEEN 0 AND 1)");
        }
        // No rules have this version, so the next scan reads the files again and stores their passages anew.
        $this->addSql('UPDATE book_files SET rules_version = 0');
    }

    public function down(Schema $schema): void
    {
        foreach (['book_positions', 'book_marks'] as $table) {
            $this->addSql("ALTER TABLE {$table} DROP share");
        }
    }
}
