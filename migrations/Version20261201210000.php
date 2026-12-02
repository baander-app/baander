<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep private disc menu sessions of one player each, with their published state, queued input and worker claim.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE disc_menu_sessions (
                id UUID NOT NULL,
                owner_user_id UUID NOT NULL,
                client_id UUID NOT NULL,
                video_id UUID NOT NULL,
                video_public_id TEXT NOT NULL,
                status TEXT NOT NULL,
                revision INT NOT NULL,
                state JSONB NOT NULL,
                inputs JSONB NOT NULL,
                last_input_sequence INT NOT NULL,
                forwarded_input_sequence INT NOT NULL,
                claim_token TEXT DEFAULT NULL,
                lease_expires_at TIMESTAMPTZ DEFAULT NULL,
                client_read_at TIMESTAMPTZ NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_disc_menu_sessions_status CHECK (status IN ('preparing', 'menu', 'content', 'failed', 'closed')),
                CONSTRAINT chk_disc_menu_sessions_claim CHECK ((claim_token IS NULL) = (lease_expires_at IS NULL)),
                CONSTRAINT chk_disc_menu_sessions_counters CHECK (revision >= 0 AND last_input_sequence >= 0 AND forwarded_input_sequence >= 0),
                CONSTRAINT chk_disc_menu_sessions_inputs CHECK (jsonb_typeof(inputs) = 'array')
            )
            SQL);
        $this->addSql('CREATE INDEX idx_disc_menu_sessions_owner_user_id_status ON disc_menu_sessions (owner_user_id, status)');
        $this->addSql('CREATE INDEX idx_disc_menu_sessions_video_id ON disc_menu_sessions (video_id)');
        $this->addSql("CREATE INDEX idx_disc_menu_sessions_created_at_id ON disc_menu_sessions (created_at, id) WHERE status = 'preparing'");
        $this->addSql("CREATE UNIQUE INDEX uniq_disc_menu_sessions_owner_user_id_client_id ON disc_menu_sessions (owner_user_id, client_id) WHERE status IN ('preparing', 'menu', 'content')");
        $this->addSql('ALTER TABLE disc_menu_sessions ADD CONSTRAINT fk_disc_menu_sessions_owner_user_id FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE disc_menu_sessions ADD CONSTRAINT fk_disc_menu_sessions_video_id FOREIGN KEY (video_id) REFERENCES videos (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE disc_menu_sessions');
    }
}
