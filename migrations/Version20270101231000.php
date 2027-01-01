<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A change of a movie collection looks up its movies for the live updates, and read all movies for it. */
final class Version20270101231000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the movies of a collection';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_movies_tmdb_collection_id ON movies (tmdb_collection_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_movies_tmdb_collection_id');
    }
}
