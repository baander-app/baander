<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store what a download estimate measures and its progress, index the estimate queue and cache, and keep a download\'s measured estimate on its row.';
    }

    public function up(Schema $schema): void
    {
        // The foreign key takes SHARE ROW EXCLUSIVE on videos, which scans write.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // Nothing measured an estimate before this version, and an estimate is a cache; the new
        // columns have no value to give old rows.
        $this->addSql('DELETE FROM download_estimates');
        $this->addSql(<<<'SQL'
            ALTER TABLE download_estimates
                ADD COLUMN video_id UUID NOT NULL,
                ADD COLUMN sample_key TEXT NOT NULL,
                ADD COLUMN request JSONB NOT NULL,
                ADD COLUMN progress_percent INT NOT NULL,
                ADD CONSTRAINT fk_download_estimates_video_id FOREIGN KEY (video_id) REFERENCES videos (id) ON DELETE CASCADE
            SQL);
        $this->addSql('CREATE INDEX idx_download_estimates_video_id ON download_estimates (video_id)');
        $this->addSql("CREATE INDEX idx_download_estimates_state_created_at_id ON download_estimates (state, created_at, id) WHERE state IN ('queued', 'running')");
        $this->addSql("CREATE INDEX idx_download_estimates_sample_key_updated_at ON download_estimates (sample_key, updated_at) WHERE state = 'ready'");
        $this->addSql('ALTER TABLE offline_downloads ADD COLUMN estimate JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE offline_downloads DROP COLUMN estimate');
        $this->addSql('DROP INDEX idx_download_estimates_sample_key_updated_at');
        $this->addSql('DROP INDEX idx_download_estimates_state_created_at_id');
        $this->addSql('DROP INDEX idx_download_estimates_video_id');
        $this->addSql('ALTER TABLE download_estimates DROP CONSTRAINT fk_download_estimates_video_id, DROP COLUMN progress_percent, DROP COLUMN request, DROP COLUMN sample_key, DROP COLUMN video_id');
    }
}
