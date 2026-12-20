<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add receiver_playback_grants: scoped delivery capabilities for external receiver media.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql(<<<'SQL'
            CREATE TABLE receiver_playback_grants (
                id uuid PRIMARY KEY,
                user_id uuid NOT NULL,
                session_id uuid NOT NULL,
                destination_id uuid NOT NULL,
                media_kind text NOT NULL CHECK (media_kind IN ('song', 'video')),
                media_public_id text NOT NULL,
                delivery jsonb NOT NULL,
                token_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                renewed_at timestamptz,
                expires_at timestamptz NOT NULL,
                revoked_at timestamptz,
                CONSTRAINT fk_receiver_playback_grants_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_receiver_playback_grants_session_id_user_id FOREIGN KEY (session_id, user_id) REFERENCES listening_sessions (id, user_id) ON DELETE CASCADE,
                CONSTRAINT fk_receiver_playback_grants_destination_id_user_id FOREIGN KEY (destination_id, user_id) REFERENCES playback_destinations (id, user_id) ON DELETE CASCADE,
                CONSTRAINT uniq_receiver_playback_grants_token_hash UNIQUE (token_hash)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_receiver_playback_grants_session_id_user_id ON receiver_playback_grants (session_id, user_id)');
        $this->addSql('CREATE INDEX idx_receiver_playback_grants_destination_id_user_id ON receiver_playback_grants (destination_id, user_id)');
        $this->addSql('CREATE INDEX idx_receiver_playback_grants_expires_at ON receiver_playback_grants (expires_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DROP TABLE receiver_playback_grants');
    }
}
