<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220170000 extends AbstractMigration
{
    public const string PURGE_JOB_ID = '01a285ac-0b7d-76db-abde-c9d9c202593f';
    public const string PURGE_COMMAND = 'App\\Download\\Application\\Command\\PurgeDownloadsCommand';
    public const string PURGE_EXPRESSION = '*/15 * * * *';

    public function getDescription(): string
    {
        return 'Schedule the download purge every 15 minutes, and index the downloads it ends, the storage they count against and the storage queue.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // A download keeps its row after it ends, so the table outgrows the downloads each of these
        // statements reads: the purge's fetched and ready downloads, the storage in use, and the
        // downloads waiting for storage. An expired download keeps its purge time.
        $this->addSql('DROP INDEX idx_offline_downloads_purge_after');
        $this->addSql("CREATE INDEX idx_offline_downloads_purge_after ON offline_downloads (purge_after) WHERE state = 'fetched'");
        $this->addSql("CREATE INDEX idx_offline_downloads_ready_at ON offline_downloads (ready_at) WHERE state = 'ready'");
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_offline_downloads_state_reason_reserved_bytes_file_bytes
                ON offline_downloads (state, reason, reserved_bytes, file_bytes)
                WHERE (selection ->> 'original') = 'false' AND state IN ('queued', 'preparing', 'paused', 'ready', 'fetched')
            SQL);
        $this->addSql("CREATE INDEX idx_offline_downloads_queued_at_id ON offline_downloads (queued_at, id) WHERE state = 'queued' AND reason = 'storage'");

        // The schedule starts at the next quarter hour, from one clock sample. The seed is installed
        // data, not a change an admin made, so its insert publishes no live update.
        $this->addSql('ALTER TABLE scheduled_jobs DISABLE TRIGGER query_capture_insert');
        $this->addSql(
            <<<'SQL'
                WITH sampled_clock AS MATERIALIZED (SELECT clock_timestamp() AS now)
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT CAST(:id AS uuid), translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, :expression, 'messenger', :command, 'active',
                    :description, CAST('[]' AS json), now, now,
                    date_bin(INTERVAL '15 minutes', now, TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '15 minutes',
                    now, 0
                FROM sampled_clock
                SQL,
            [
                'id' => self::PURGE_JOB_ID,
                'name' => 'Purge downloads',
                'expression' => self::PURGE_EXPRESSION,
                'command' => self::PURGE_COMMAND,
                'description' => 'Removes the files of downloads past their grace period, of ended downloads and of directories without a download, and releases files left unfetched.',
            ],
        );
        $this->addSql('ALTER TABLE scheduled_jobs ENABLE TRIGGER query_capture_insert');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::PURGE_JOB_ID]);
        $this->addSql('DROP INDEX idx_offline_downloads_queued_at_id');
        $this->addSql('DROP INDEX idx_offline_downloads_state_reason_reserved_bytes_file_bytes');
        $this->addSql('DROP INDEX idx_offline_downloads_ready_at');
        $this->addSql('DROP INDEX idx_offline_downloads_purge_after');
        $this->addSql('CREATE INDEX idx_offline_downloads_purge_after ON offline_downloads (purge_after) WHERE purge_after IS NOT NULL');
    }
}
