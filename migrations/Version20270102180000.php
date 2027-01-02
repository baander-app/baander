<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102180000 extends AbstractMigration
{
    private const string JOB_ID = '01a2d6e4-3c1f-7b52-8a0d-5e7f2c9b4d16';

    #[\Override]
    public function getDescription(): string
    {
        return 'Mark an account whose deletion has begun, and finish a deletion that broke off';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE users
                ADD COLUMN deletion_began_at timestamptz DEFAULT NULL,
                -- When somebody last worked on the deletion. A scheduled job takes it up once this is two minutes ago.
                ADD COLUMN deletion_worked_at timestamptz DEFAULT NULL,
                ADD CONSTRAINT chk_users_deletion_began_at CHECK (
                    (deletion_began_at IS NULL) = (deletion_worked_at IS NULL) AND (deletion_began_at IS NULL OR disabled)
                )
            SQL);
        $this->addSql(
            <<<'SQL'
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT :id, translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, '* * * * *', 'messenger', :command, 'active',
                    :description, '[]', sampled.now, sampled.now,
                    date_bin(INTERVAL '1 minute', sampled.now, TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '1 minute',
                    sampled.now, 0
                FROM (SELECT clock_timestamp() AS now) AS sampled
                SQL,
            [
                'id' => self::JOB_ID,
                'name' => 'Finish account deletions',
                'command' => 'App\\Auth\\Application\\Command\\User\\FinishAccountDeletionsCommand',
                'description' => 'Goes on with the deletion of accounts that broke off, for example because the server stopped.',
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::JOB_ID]);
        $this->addSql('ALTER TABLE users DROP CONSTRAINT chk_users_deletion_began_at, DROP COLUMN deletion_began_at, DROP COLUMN deletion_worked_at');
    }
}
