<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Opt TV libraries into intro analysis and persist episode placement intro decisions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE libraries ADD intro_analysis_enabled BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql("ALTER TABLE libraries ADD CONSTRAINT chk_libraries_intro_analysis_type CHECK (NOT intro_analysis_enabled OR type = 'tv_show')");
        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_intro_decisions (
                id UUID NOT NULL,
                link_id UUID NOT NULL,
                segment_type TEXT NOT NULL,
                file_hash TEXT NOT NULL,
                evidence_version TEXT NOT NULL,
                source TEXT NOT NULL,
                outcome TEXT NOT NULL,
                start_ms INTEGER DEFAULT NULL,
                end_ms INTEGER DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT uniq_catalog_intro_decisions_link_id_segment_type UNIQUE (link_id, segment_type),
                CONSTRAINT fk_catalog_intro_decisions_link_id FOREIGN KEY (link_id) REFERENCES video_placement_episode (id) ON DELETE CASCADE,
                CONSTRAINT chk_catalog_intro_decisions_type CHECK (segment_type = 'intro'),
                CONSTRAINT chk_catalog_intro_decisions_source CHECK (source IN ('manual', 'chapter', 'fingerprint')),
                CONSTRAINT chk_catalog_intro_decisions_evidence CHECK (file_hash <> '' AND evidence_version <> ''),
                CONSTRAINT chk_catalog_intro_decisions_interval CHECK (
                    (outcome = 'no_intro' AND start_ms IS NULL AND end_ms IS NULL)
                    OR (outcome = 'interval' AND start_ms IS NOT NULL AND end_ms IS NOT NULL AND start_ms >= 0 AND end_ms > start_ms)
                )
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Intro decisions and analysis opt-ins must not be discarded.');
    }
}
