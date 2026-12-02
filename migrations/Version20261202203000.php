<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202203000 extends AbstractMigration
{
    public const string SWEEP_JOB_ID = '01a23840-8197-7059-95b0-8e961a61be72';
    public const string SWEEP_COMMAND = 'App\\Transcode\\Application\\Command\\SweepTranscodeCacheCommand';
    public const string SWEEP_EXPRESSION = '30 4 * * *';

    public function getDescription(): string
    {
        return 'Schedule the daily transcode cache sweep at 04:30 UTC.';
    }

    public function up(Schema $schema): void
    {
        // The schedule starts at its next 04:30 UTC, from one clock sample. The seed is installed
        // data, not a change an admin made, so its insert publishes no live update.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE scheduled_jobs DISABLE TRIGGER query_capture_insert');
        $this->addSql(
            <<<'SQL'
                WITH sampled_clock AS MATERIALIZED (SELECT clock_timestamp() AS now),
                schedule AS (
                    SELECT now, date_trunc('day', now, 'UTC') + INTERVAL '4 hours 30 minutes' AS today
                    FROM sampled_clock
                )
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT CAST(:id AS uuid), translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), 'Sweep the transcode cache', :expression, 'messenger', :command, 'active',
                    'Deletes idle transcode cache units by age and size budget, and the files of disc menu sessions no worker can run again.',
                    CAST('[]' AS json), now, now,
                    CASE WHEN today > now THEN today ELSE today + INTERVAL '24 hours' END,
                    now, 0
                FROM schedule
                SQL,
            [
                'id' => self::SWEEP_JOB_ID,
                'expression' => self::SWEEP_EXPRESSION,
                'command' => self::SWEEP_COMMAND,
            ],
        );
        $this->addSql('ALTER TABLE scheduled_jobs ENABLE TRIGGER query_capture_insert');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::SWEEP_JOB_ID]);
    }
}
