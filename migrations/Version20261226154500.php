<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226154500 extends AbstractMigration
{
    private const string JOB_ID = '01a2b2c8-ca1a-7ccc-8b48-78f70da56944';

    public function getDescription(): string
    {
        return 'Keep a record of administrator actions for a year';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE administrator_actions (
                id uuid NOT NULL,
                action text NOT NULL,
                occurred_at timestamptz NOT NULL,
                by_console boolean NOT NULL,
                actor_user_id uuid DEFAULT NULL,
                affected_user_id uuid DEFAULT NULL,
                subject_public_id text DEFAULT NULL,
                details jsonb NOT NULL,
                CONSTRAINT administrator_actions_pkey PRIMARY KEY (id),
                CONSTRAINT chk_administrator_actions_action CHECK (action IN (
                    'party_ended', 'party_member_removed', 'party_room_deleted',
                    'rate_limiters_cleared', 'user_setting_changed', 'person_changed'
                )),
                CONSTRAINT chk_administrator_actions_console_has_no_account CHECK (NOT by_console OR actor_user_id IS NULL),
                CONSTRAINT chk_administrator_actions_details_object CHECK (jsonb_typeof(details) = 'object'),
                CONSTRAINT fk_administrator_actions_actor_user_id FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_administrator_actions_affected_user_id FOREIGN KEY (affected_user_id) REFERENCES users(id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX idx_administrator_actions_occurred_at ON administrator_actions (occurred_at)');
        $this->addSql('CREATE INDEX idx_administrator_actions_actor_user_id ON administrator_actions (actor_user_id)');
        $this->addSql('CREATE INDEX idx_administrator_actions_affected_user_id ON administrator_actions (affected_user_id)');
        $this->addSql(
            <<<'SQL'
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT :id, translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, '0 5 * * *', 'messenger', :command, 'active',
                    :description, '[]', sampled.now, sampled.now,
                    date_bin(INTERVAL '24 hours', sampled.now - INTERVAL '5 hours', TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '29 hours',
                    sampled.now, 0
                FROM (SELECT clock_timestamp() AS now) AS sampled
                SQL,
            [
                'id' => self::JOB_ID,
                'name' => 'Purge administrator actions',
                'command' => 'App\\Auth\\Application\\Command\\AdministratorAction\\PurgeAdministratorActionsCommand',
                'description' => 'Deletes the records of administrator actions that are more than a year old.',
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::JOB_ID]);
        $this->addSql('DROP TABLE administrator_actions');
    }
}
