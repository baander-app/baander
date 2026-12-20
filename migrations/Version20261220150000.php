<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add companion pairing codes and paired local companion associations.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql(<<<'SQL'
            CREATE TABLE companion_pairing_codes (
                id uuid PRIMARY KEY,
                user_id uuid NOT NULL,
                code_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                consumed_at timestamptz,
                CONSTRAINT fk_companion_pairing_codes_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT uniq_companion_pairing_codes_code_hash UNIQUE (code_hash)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_companion_pairing_codes_user_id ON companion_pairing_codes (user_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE companion_associations (
                id uuid PRIMARY KEY,
                user_id uuid NOT NULL,
                device_id uuid NOT NULL,
                name text NOT NULL,
                credential_hash text NOT NULL,
                created_at timestamptz NOT NULL,
                last_seen_at timestamptz,
                revoked_at timestamptz,
                CONSTRAINT fk_companion_associations_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT uniq_companion_associations_credential_hash UNIQUE (credential_hash),
                CONSTRAINT uniq_companion_associations_device_id UNIQUE (device_id),
                CONSTRAINT uniq_companion_associations_id_user_id UNIQUE (id, user_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_companion_associations_user_id ON companion_associations (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DROP TABLE companion_associations');
        $this->addSql('DROP TABLE companion_pairing_codes');
    }
}
