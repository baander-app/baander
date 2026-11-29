<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129173000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain account-scoped EQ profile recovery receipts after profile deletion';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE eq_profile_recoveries (
                id UUID NOT NULL,
                user_id UUID NOT NULL,
                recovery_key UUID NOT NULL,
                fingerprint TEXT NOT NULL,
                profile_public_id TEXT NOT NULL,
                response JSONB NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT uniq_eq_profile_recoveries_user_id_recovery_key UNIQUE (user_id, recovery_key),
                CONSTRAINT fk_eq_profile_recoveries_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE eq_profile_recoveries');
    }
}
