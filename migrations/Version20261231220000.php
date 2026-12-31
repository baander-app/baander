<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count the workers that died with a batch of page pictures or a book, so that it cannot end them for ever';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE page_picture_batches ADD COLUMN lost_claims integer DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE page_picture_batches DROP COLUMN lost_claims');
    }
}
