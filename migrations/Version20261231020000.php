<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep which magazine and newspaper titles members love';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE publication_loves (
                publication_id uuid NOT NULL,
                user_id uuid NOT NULL,
                loved_at timestamptz NOT NULL,
                CONSTRAINT publication_loves_pkey PRIMARY KEY (publication_id, user_id),
                CONSTRAINT fk_publication_loves_publication_id FOREIGN KEY (publication_id) REFERENCES publications(id) ON DELETE CASCADE,
                CONSTRAINT fk_publication_loves_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_publication_loves_user_id_loved_at_publication_id ON publication_loves (user_id, loved_at, publication_id)');

        // The deletion of an account or a title is captured once, there.
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{publication_id,user_id,loved_at}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON publication_loves {$rows} {$capture}");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE publication_loves');
    }
}
