<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist member series audio intent independently of episode fallback.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql(<<<'SQL'
            CREATE TABLE member_series_audio_preferences (
                user_id UUID NOT NULL,
                series_id UUID NOT NULL,
                mode TEXT NOT NULL,
                language TEXT DEFAULT NULL,
                channels INT DEFAULT NULL,
                commentary BOOLEAN DEFAULT NULL,
                version INT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                PRIMARY KEY (user_id, series_id),
                CONSTRAINT fk_member_series_audio_preferences_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_member_series_audio_preferences_series_id FOREIGN KEY (series_id) REFERENCES tv_series(id) ON DELETE CASCADE,
                CONSTRAINT chk_member_series_audio_preferences_mode CHECK (mode IN ('inherit', 'track')),
                CONSTRAINT chk_member_series_audio_preferences_selection CHECK (
                    (mode = 'inherit' AND language IS NULL AND channels IS NULL AND commentary IS NULL)
                    OR (mode = 'track' AND language IS NOT NULL AND language ~ '^[a-z]{2,3}(-[a-zA-Z0-9]{2,8})*$' AND channels IS NOT NULL AND channels > 0 AND commentary IS NOT NULL)
                ),
                CONSTRAINT chk_member_series_audio_preferences_version CHECK (version > 0)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_member_series_audio_preferences_series_id ON member_series_audio_preferences (series_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE member_series_audio_preferences');
    }
}
