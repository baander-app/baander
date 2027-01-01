<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101100000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Keep the podcasts of a list until the server has subscribed to them';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE podcast_awaited_subscriptions (
                id uuid NOT NULL,
                user_id uuid NOT NULL,
                library_id uuid NOT NULL,
                name text NOT NULL,
                -- It can hold the key of a subscriber. Null for one that the server does not ask, which can hold a password.
                address text DEFAULT NULL,
                address_digest text NOT NULL,
                state text NOT NULL,
                reason text DEFAULT NULL,
                tries integer DEFAULT 0 NOT NULL,
                next_try_at timestamptz DEFAULT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT podcast_awaited_subscriptions_pkey PRIMARY KEY (id),
                CONSTRAINT uniq_podcast_awaited_subscriptions_user_library_digest UNIQUE (user_id, library_id, address_digest),
                CONSTRAINT chk_podcast_awaited_subscriptions_state CHECK (CASE state
                    WHEN 'waiting' THEN address IS NOT NULL AND reason IS NULL AND next_try_at IS NOT NULL
                    WHEN 'refused' THEN reason IS NOT NULL AND next_try_at IS NULL
                    ELSE FALSE
                END),
                CONSTRAINT fk_podcast_awaited_subscriptions_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_podcast_awaited_subscriptions_library_id FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_podcast_awaited_subscriptions_library_id ON podcast_awaited_subscriptions (library_id)');
        $this->addSql('CREATE INDEX idx_podcast_awaited_subscriptions_next_try_at ON podcast_awaited_subscriptions (next_try_at)');

        // Without the columns of a try, so that taking one announces nothing.
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{user_id,library_id,name,state,reason}', '{catalog}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON podcast_awaited_subscriptions {$rows} {$capture}");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE podcast_awaited_subscriptions');
    }
}
