<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep a library file due for another import until one succeeds or several failed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE library_file_index ADD import_due_at TIMESTAMPTZ DEFAULT NULL, ADD failed_imports SMALLINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE library_file_index DROP import_due_at, DROP failed_imports');
    }
}
