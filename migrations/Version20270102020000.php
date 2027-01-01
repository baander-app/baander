<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102020000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Keep the public IDs of episodes that were merged into others';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE merged_tv_episodes (
                public_id text NOT NULL,
                episode_id uuid NOT NULL,
                CONSTRAINT merged_tv_episodes_pkey PRIMARY KEY (public_id),
                CONSTRAINT fk_merged_tv_episodes_episode_id FOREIGN KEY (episode_id) REFERENCES tv_episodes (id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_merged_tv_episodes_episode_id ON merged_tv_episodes (episode_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE merged_tv_episodes');
    }
}
