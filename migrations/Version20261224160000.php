<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Schedules the station sync of the countries that users subscribe to. */
final class Version20261224160000 extends AbstractMigration
{
    private const string JOB_ID = '01a2a8b0-f1fd-76e0-9085-5aac45560934';

    public function getDescription(): string
    {
        return 'Schedule the radio station sync';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            <<<'SQL'
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT :id, translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, '*/15 * * * *', 'messenger', :command, 'active',
                    :description, '[]', sampled.now, sampled.now,
                    date_bin(INTERVAL '15 minutes', sampled.now, TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '15 minutes',
                    sampled.now, 0
                FROM (SELECT clock_timestamp() AS now) AS sampled
                SQL,
            [
                'id' => self::JOB_ID,
                'name' => 'Sync radio stations',
                'command' => 'App\\Radio\\Application\\Command\\SyncDueRadioCountriesCommand',
                'description' => 'Fetches the stations of the countries users subscribe to, as often as each radio source\'s sync schedule says.',
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::JOB_ID]);
    }
}
