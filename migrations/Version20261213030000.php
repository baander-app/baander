<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213030000 extends AbstractMigration
{
    public const string PURGE_JOB_ID = '01a26cc6-149d-7017-9a53-d08aaa81235b';
    public const string PURGE_COMMAND = 'App\\Party\\Application\\Command\\PurgeEndedPartiesCommand';
    public const string PURGE_EXPRESSION = '45 4 * * *';

    public function getDescription(): string
    {
        return 'Schedule the daily purge of parties that ended 30 or more days ago at 04:45 UTC.';
    }

    public function up(Schema $schema): void
    {
        // The schedule starts at its next 04:45 UTC, from one clock sample. The seed is installed
        // data, not a change an admin made, so its insert publishes no live update.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE scheduled_jobs DISABLE TRIGGER query_capture_insert');
        $this->addSql(
            <<<'SQL'
                WITH sampled_clock AS MATERIALIZED (SELECT clock_timestamp() AS now),
                schedule AS (
                    SELECT now, date_trunc('day', now, 'UTC') + INTERVAL '4 hours 45 minutes' AS today
                    FROM sampled_clock
                )
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT CAST(:id AS uuid), translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), 'Purge ended parties', :expression, 'messenger', :command, 'active',
                    'Deletes the parties that ended 30 or more days ago, once their recaps are no longer readable.',
                    CAST('[]' AS json), now, now,
                    CASE WHEN today > now THEN today ELSE today + INTERVAL '24 hours' END,
                    now, 0
                FROM schedule
                SQL,
            [
                'id' => self::PURGE_JOB_ID,
                'expression' => self::PURGE_EXPRESSION,
                'command' => self::PURGE_COMMAND,
            ],
        );
        $this->addSql('ALTER TABLE scheduled_jobs ENABLE TRIGGER query_capture_insert');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::PURGE_JOB_ID]);
    }
}
