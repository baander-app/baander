<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain movie-library disc discovery observations across complete scans.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE library_disc_backups (id UUID NOT NULL, library_id UUID NOT NULL, relative_path TEXT NOT NULL, candidate_kind TEXT NOT NULL, observed_present BOOLEAN DEFAULT true NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_library_disc_backups_library_id_relative_path ON library_disc_backups (library_id, relative_path)');
        $this->addSql('ALTER TABLE library_disc_backups ADD CONSTRAINT fk_library_disc_backups_library_id FOREIGN KEY (library_id) REFERENCES libraries (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE library_disc_backups');
    }
}
