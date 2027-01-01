<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101220000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Let members write about an episode while a match gives it another number';
    }

    public function up(Schema $schema): void
    {
        // PostgreSQL counts the columns of a unique index as a key that foreign keys can refer to, unless the index is
        // partial. An UPDATE of a key locks the row FOR UPDATE, and every check of a foreign key to the row then waits.
        $this->addSql('DROP INDEX uniq_tv_episodes_season_id_episode_number');
        $this->addSql('CREATE UNIQUE INDEX uniq_tv_episodes_season_id_episode_number ON tv_episodes (season_id, episode_number) WHERE season_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_tv_episodes_season_id_episode_number');
        $this->addSql('CREATE UNIQUE INDEX uniq_tv_episodes_season_id_episode_number ON tv_episodes (season_id, episode_number)');
    }
}
