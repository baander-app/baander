<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226234500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the IDs of the latest plays on the play row, so that a play sent again counts once';
    }

    public function up(Schema $schema): void
    {
        // A constant default is stored in the catalog, so no row is rewritten under the lock.
        $this->addSql("ALTER TABLE media_activities ADD COLUMN recent_play_ids jsonb DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_activities DROP COLUMN recent_play_ids');
    }
}
