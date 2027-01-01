<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101210000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Note which matched series still wait for the credits of their episodes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE video_match_states ADD COLUMN credits_due_at timestamptz');
        $this->addSql('CREATE INDEX idx_video_match_states_credits_due_at ON video_match_states (credits_due_at) WHERE credits_due_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_video_match_states_credits_due_at');
        $this->addSql('ALTER TABLE video_match_states DROP COLUMN credits_due_at');
    }
}
