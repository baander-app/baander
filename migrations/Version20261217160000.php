<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store offline downloads, their size estimates and device presets.';
    }

    public function up(Schema $schema): void
    {
        // The foreign keys take SHARE ROW EXCLUSIVE on users, devices and videos, which sign-ins,
        // device registrations and scans write; the new tables are empty.
        $this->addSql("SET LOCAL lock_timeout = '2s'");

        $this->addSql(<<<'SQL'
            CREATE TABLE offline_downloads (
                id UUID NOT NULL,
                public_id TEXT NOT NULL,
                user_id UUID NOT NULL,
                device_public_id TEXT NOT NULL,
                video_id UUID DEFAULT NULL,
                state TEXT NOT NULL,
                stage TEXT DEFAULT NULL,
                reason TEXT DEFAULT NULL,
                progress_percent INT NOT NULL,
                selection JSONB NOT NULL,
                encoder_pin JSONB DEFAULT NULL,
                source_pin JSONB NOT NULL,
                request_id TEXT NOT NULL,
                generation INT NOT NULL,
                lease_holder TEXT DEFAULT NULL,
                lease_expires_at TIMESTAMPTZ DEFAULT NULL,
                transfer_generation INT NOT NULL,
                reserved_bytes BIGINT NOT NULL,
                file_bytes BIGINT DEFAULT NULL,
                sha256 TEXT DEFAULT NULL,
                queued_at TIMESTAMPTZ NOT NULL,
                ready_at TIMESTAMPTZ DEFAULT NULL,
                fetched_at TIMESTAMPTZ DEFAULT NULL,
                purge_after TIMESTAMPTZ DEFAULT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT offline_downloads_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_offline_downloads_public_id UNIQUE (public_id),
                CONSTRAINT uniq_offline_downloads_user_id_request_id UNIQUE (user_id, request_id),
                CONSTRAINT chk_offline_downloads_state CHECK (state IN ('queued', 'preparing', 'paused', 'ready', 'fetched', 'expired', 'failed', 'cancelled', 'released')),
                CONSTRAINT fk_offline_downloads_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_offline_downloads_device_public_id_user_id FOREIGN KEY (device_public_id, user_id) REFERENCES devices (public_id, user_id) ON DELETE CASCADE,
                CONSTRAINT fk_offline_downloads_video_id FOREIGN KEY (video_id) REFERENCES videos (id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_offline_downloads_device_public_id_user_id ON offline_downloads (device_public_id, user_id)');
        $this->addSql('CREATE INDEX idx_offline_downloads_video_id ON offline_downloads (video_id)');
        // The global queue: the rows waiting for a slot, oldest first.
        $this->addSql("CREATE INDEX idx_offline_downloads_state_queued_at_id ON offline_downloads (state, queued_at, id) WHERE state IN ('queued', 'paused')");
        $this->addSql('CREATE INDEX idx_offline_downloads_purge_after ON offline_downloads (purge_after) WHERE purge_after IS NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE download_estimates (
                id UUID NOT NULL,
                public_id TEXT NOT NULL,
                user_id UUID NOT NULL,
                cache_key TEXT NOT NULL,
                state TEXT NOT NULL,
                reason TEXT DEFAULT NULL,
                result JSONB DEFAULT NULL,
                generation INT NOT NULL,
                lease_holder TEXT DEFAULT NULL,
                lease_expires_at TIMESTAMPTZ DEFAULT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT download_estimates_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_download_estimates_public_id UNIQUE (public_id),
                CONSTRAINT uniq_download_estimates_user_id_cache_key UNIQUE (user_id, cache_key),
                CONSTRAINT chk_download_estimates_state CHECK (state IN ('queued', 'running', 'ready', 'failed', 'cancelled')),
                CONSTRAINT fk_download_estimates_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE download_presets (
                id UUID NOT NULL,
                public_id TEXT NOT NULL,
                user_id UUID NOT NULL,
                device_public_id TEXT NOT NULL,
                name TEXT NOT NULL,
                choices JSONB NOT NULL,
                is_default BOOLEAN NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT download_presets_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_download_presets_public_id UNIQUE (public_id),
                CONSTRAINT uniq_download_presets_user_id_device_public_id_name UNIQUE (user_id, device_public_id, name),
                CONSTRAINT fk_download_presets_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_download_presets_device_public_id_user_id FOREIGN KEY (device_public_id, user_id) REFERENCES devices (public_id, user_id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_download_presets_user_id_device_public_id ON download_presets (user_id, device_public_id) WHERE is_default');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Dropping the download tables would lose members\' downloads, estimates and presets.');
    }
}
