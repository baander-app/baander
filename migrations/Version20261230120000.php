<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Order the audio renditions by who still waits for them, and name the member and the length of an unfinished conversion';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audio_rendition_runtime ADD requested_at timestamptz, ADD requester_user_id uuid, ADD length_ms integer');
        $this->addSql('UPDATE audio_rendition_runtime SET requested_at = updated_at');
        $this->addSql('ALTER TABLE audio_rendition_runtime ALTER requested_at SET NOT NULL');
        $this->addSql('ALTER TABLE audio_rendition_runtime ADD CONSTRAINT fk_audio_rendition_runtime_requester_user_id FOREIGN KEY (requester_user_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE audio_rendition_runtime ADD CONSTRAINT chk_audio_rendition_runtime_requester CHECK (
                requester_user_id IS NULL OR (mode = 'encode' AND state IN ('pending', 'running')))
            SQL);
        $this->addSql('ALTER TABLE audio_rendition_runtime ADD CONSTRAINT chk_audio_rendition_runtime_length_ms CHECK (length_ms >= 0)');
        $this->addSql('CREATE INDEX idx_audio_rendition_runtime_requester_user_id ON audio_rendition_runtime (requester_user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audio_rendition_runtime DROP COLUMN length_ms, DROP COLUMN requester_user_id, DROP COLUMN requested_at');
    }
}
