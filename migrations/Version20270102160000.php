<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102160000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Let members play an artist for the first time while a match or an import gives it its MusicBrainz ID';
    }

    public function up(Schema $schema): void
    {
        // PostgreSQL counts the columns of a unique index as a key that foreign keys can refer to, unless the index is
        // partial. An UPDATE of a key locks the row FOR UPDATE, and every check of a foreign key to the row then waits.
        $this->addSql('DROP INDEX uniq_artists_mbid');
        $this->addSql('CREATE UNIQUE INDEX uniq_artists_mbid ON artists (mbid) WHERE mbid IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_artists_mbid');
        $this->addSql('CREATE UNIQUE INDEX uniq_artists_mbid ON artists (mbid)');
    }
}
