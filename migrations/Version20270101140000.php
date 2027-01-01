<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101140000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Keep the server\'s own keys for push messages, the sign-in of a push subscription, and which messages are listed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE push_server_keys (
                id smallint NOT NULL,
                public_key text NOT NULL,
                sealed_private_key text NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT push_server_keys_pkey PRIMARY KEY (id),
                CONSTRAINT chk_push_server_keys_id CHECK (id = 1)
            )
            SQL);
        $this->addSql('ALTER TABLE push_subscriptions ADD COLUMN chain_id uuid, ADD COLUMN server_key text');
        $this->addSql('ALTER TABLE notifications ADD COLUMN listed boolean DEFAULT TRUE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notifications DROP COLUMN listed');
        $this->addSql('ALTER TABLE push_subscriptions DROP COLUMN chain_id, DROP COLUMN server_key');
        $this->addSql('DROP TABLE push_server_keys');
    }
}
