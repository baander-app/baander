<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225070000 extends AbstractMigration
{
    private const string CAPTURE = "'{id,public_id,user_id,name,created_at}', '{account}', '{user}'";

    public function getDescription(): string
    {
        return 'Keep the app keys members make for their music apps';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE app_keys (
                id uuid NOT NULL,
                public_id text NOT NULL,
                user_id uuid NOT NULL,
                name text NOT NULL,
                key_hash text NOT NULL,
                key_ciphertext text NOT NULL,
                created_at timestamptz NOT NULL,
                last_used_at timestamptz,
                CONSTRAINT app_keys_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_app_keys_public_id UNIQUE (public_id),
                CONSTRAINT uniq_app_keys_key_hash UNIQUE (key_hash),
                CONSTRAINT chk_app_keys_name CHECK (char_length(name) BETWEEN 1 AND 255)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_app_keys_user_id ON app_keys USING btree (user_id)');
        $this->addSql(<<<'SQL'
            ALTER TABLE ONLY app_keys
                ADD CONSTRAINT fk_app_keys_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            SQL);
        foreach ([
            'insert' => 'NEW TABLE AS query_new_rows',
            'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            'delete' => 'OLD TABLE AS query_old_rows',
        ] as $event => $rows) {
            $this->addSql(sprintf(
                'CREATE TRIGGER query_capture_%s AFTER %s ON app_keys REFERENCING %s FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement(%s)',
                $event,
                strtoupper($event),
                $rows,
                self::CAPTURE,
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE app_keys');
    }
}
