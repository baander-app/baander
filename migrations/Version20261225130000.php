<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember which songs hold the text of the lyrics file beside them';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE songs ADD COLUMN lyrics_from_file boolean DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE songs DROP COLUMN lyrics_from_file');
    }
}
