<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202160000 extends AbstractMigration
{
    public const string EXPIRY_JOB_ID = '01a23741-0a30-7629-9501-05e981d56d95';
    public const string EXPIRY_COMMAND = 'App\\Transcode\\Application\\Command\\ExpireStaleTranscodeSessionsCommand';
    public const string EXPIRY_EXPRESSION = '* * * * *';
    public const string CLEANUP_JOB_ID = '01a23741-0a32-7784-8a82-34c2f58e393f';
    public const string CLEANUP_COMMAND = 'App\\Transcode\\Application\\Command\\CleanupOrphanedJobsCommand';
    public const string CLEANUP_EXPRESSION = '0 * * * *';

    public function getDescription(): string
    {
        return 'Schedule the expiry of transcode sessions whose client left, every minute, and the transcode job cleanup, every hour.';
    }

    public function up(Schema $schema): void
    {
        // The schedules are installed data, so their seed publishes no administrator change.
        $this->addSql('ALTER TABLE scheduled_jobs DISABLE TRIGGER query_capture_insert');
        foreach ([
            [self::EXPIRY_JOB_ID, 'Expire stale transcode sessions', self::EXPIRY_EXPRESSION, self::EXPIRY_COMMAND,
                'Ends transcode sessions whose client left, so the worker holding each one stops.', "INTERVAL '1 minute'"],
            [self::CLEANUP_JOB_ID, 'Clean up transcode jobs', self::CLEANUP_EXPRESSION, self::CLEANUP_COMMAND,
                'Expires stale transcode sessions, then removes the jobs no session uses, with their output.', "INTERVAL '1 hour'"],
        ] as [$id, $name, $expression, $command, $description, $period]) {
            $this->addSql(
                <<<SQL
                    WITH sampled_clock AS MATERIALIZED (SELECT clock_timestamp() AS now)
                    INSERT INTO scheduled_jobs (
                        id, public_id, revision, name, expression, job_type, command, status,
                        description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                    )
                    SELECT CAST(:id AS uuid), translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                        gen_random_uuid(), :name, :expression, 'messenger', :command, 'active',
                        :description, CAST('[]' AS json), now, now,
                        date_bin({$period}, now, TIMESTAMPTZ '2000-01-01 00:00:00+00') + {$period},
                        now, 0
                    FROM sampled_clock
                    SQL,
                ['id' => $id, 'name' => $name, 'expression' => $expression, 'command' => $command, 'description' => $description],
            );
        }
        $this->addSql('ALTER TABLE scheduled_jobs ENABLE TRIGGER query_capture_insert');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id IN (:expiry, :cleanup)', [
            'expiry' => self::EXPIRY_JOB_ID,
            'cleanup' => self::CLEANUP_JOB_ID,
        ]);
    }
}
