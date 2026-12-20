<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add subsonic_credentials: the sealed app-specific password for Subsonic-compatible API salt+token authentication.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql(<<<'SQL'
            CREATE TABLE subsonic_credentials (
                id UUID NOT NULL,
                user_id UUID NOT NULL,
                password_ciphertext TEXT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT subsonic_credentials_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_subsonic_credentials_user_id UNIQUE (user_id),
                CONSTRAINT fk_subsonic_credentials_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DROP TABLE subsonic_credentials');
    }
}
