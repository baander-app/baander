<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Tests\Support\FinalSchemaBootstrap;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use DoctrineMigrations\Version20990101000000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Migration commands run against databases created and removed exclusively by this test. */
final class InitialSchemaMigrationTest extends TestCase
{
    private Connection $admin;
    private Connection $connection;
    private string $database;
    private string $password;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires disposable PostgreSQL with permission to create test databases.');
        }
        $parameters = new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url);
        $this->password = (string) ($parameters['password'] ?? '');
        $configuration = new Configuration();
        $configuration->setMiddlewares([new BaanderDriverMiddleware()]);
        $this->admin = DriverManager::getConnection($parameters, $configuration);
        $this->database = 'initial_migration_test_' . (random_bytes(8) |> bin2hex(...));
        $this->admin->executeStatement('CREATE DATABASE ' . $this->admin->quoteIdentifier($this->database));
        $parameters['dbname'] = $this->database;
        $this->connection = DriverManager::getConnection($parameters, $configuration);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
        if (isset($this->database)) {
            $this->admin->executeStatement('DROP DATABASE ' . $this->admin->quoteIdentifier($this->database) . ' WITH (FORCE)');
        }
        if (isset($this->admin)) {
            $this->admin->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function existingObjects(): iterable
    {
        yield 'empty table' => ['CREATE TABLE unrelated.saved (id integer)'];
        yield 'populated table' => ['CREATE TABLE unrelated.saved (id integer); INSERT INTO unrelated.saved VALUES (17)'];
        yield 'view' => ['CREATE VIEW unrelated.saved AS SELECT 17 AS id'];
        yield 'materialized view' => ['CREATE MATERIALIZED VIEW unrelated.saved AS SELECT 17 AS id'];
        yield 'sequence' => ['CREATE SEQUENCE unrelated.saved START 17'];
        yield 'enum' => ["CREATE TYPE unrelated.saved AS ENUM ('kept')"];
        yield 'domain' => ['CREATE DOMAIN unrelated.saved AS integer CHECK (VALUE > 0)'];
        yield 'composite' => ['CREATE TYPE unrelated.saved AS (id integer)'];
        yield 'collation' => ['CREATE COLLATION unrelated.saved FROM pg_catalog."C"'];
        yield 'text search configuration' => ['CREATE TEXT SEARCH CONFIGURATION unrelated.saved (COPY = pg_catalog.simple)'];
        yield 'routine' => ["CREATE FUNCTION unrelated.saved() RETURNS integer LANGUAGE sql AS 'SELECT 17'"];
    }

    #[DataProvider('existingObjects')]
    public function testNonInteractiveCommandRefusesExistingObjectsWithoutMutation(string $sql): void
    {
        $this->connection->executeStatement('CREATE SCHEMA unrelated');
        $this->connection->executeStatement($sql);
        $before = $this->catalog('unrelated');
        $failure = $this->refused($this->factory());

        self::assertStringContainsString($this->database, $failure);
        self::assertStringContainsString('explicit approval', $failure);
        self::assertStringContainsString('separate manual reset', $failure);
        if ($this->password !== '') {
            self::assertStringNotContainsString($this->password, $failure);
        }
        self::assertSame($before, $this->catalog('unrelated'));
        self::assertNull($this->connection->fetchOne("SELECT to_regclass('public.users')") ?: null);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM doctrine_migration_versions'));
        if (str_contains($sql, 'INSERT INTO')) {
            self::assertSame([17], array_map(intval(...), $this->connection->fetchFirstColumn('SELECT id FROM unrelated.saved')));
        }
        if (str_contains($sql, 'CREATE FUNCTION')) {
            self::assertSame(17, (int) $this->connection->fetchOne('SELECT unrelated.saved()'));
        }
    }

    public function testExtensionsAndEmptyMetadataCanInitializeAndRerunAndAcceptFutureMigrations(): void
    {
        // A new database copies the extensions from the template, as the preset's helper creates them.
        self::assertSame(
            ['citext', 'ltree', 'pg_stat_statements', 'pg_trgm', 'pgcrypto', 'pgroonga', 'uuid-ossp'],
            $this->connection->fetchFirstColumn("SELECT extname FROM pg_extension WHERE extname <> 'plpgsql' ORDER BY extname"),
        );
        $factory = $this->factory();
        $factory->getMetadataStorage()->ensureInitialized();
        self::assertSame(0, $this->migrate($factory));
        self::assertSame(
            [
                'DoctrineMigrations\\Version20261223210000',
                'DoctrineMigrations\\Version20261224160000',
                'DoctrineMigrations\\Version20261225041500',
                'DoctrineMigrations\\Version20261225050000',
                'DoctrineMigrations\\Version20261225060000',
                'DoctrineMigrations\\Version20261225070000',
                'DoctrineMigrations\\Version20261225130000',
                'DoctrineMigrations\\Version20261225150000',
                'DoctrineMigrations\\Version20261225220000',
                'DoctrineMigrations\\Version20261226013800',
                'DoctrineMigrations\\Version20261226023000',
                'DoctrineMigrations\\Version20261226030000',
                'DoctrineMigrations\\Version20261226111500',
                'DoctrineMigrations\\Version20261226125000',
                'DoctrineMigrations\\Version20261226154500',
                'DoctrineMigrations\\Version20261226234500',
                'DoctrineMigrations\\Version20261227133000',
                'DoctrineMigrations\\Version20261227220000',
                'DoctrineMigrations\\Version20261228230000',
                'DoctrineMigrations\\Version20261229200000',
                'DoctrineMigrations\\Version20261229210000',
                'DoctrineMigrations\\Version20261229220000',
                'DoctrineMigrations\\Version20261229230000',
                'DoctrineMigrations\\Version20261230000000',
                'DoctrineMigrations\\Version20261230050000',
                'DoctrineMigrations\\Version20261230100000',
                'DoctrineMigrations\\Version20261230120000',
                'DoctrineMigrations\\Version20261230200000',
                'DoctrineMigrations\\Version20261230213000',
                'DoctrineMigrations\\Version20261230220000',
                'DoctrineMigrations\\Version20261231000000',
                'DoctrineMigrations\\Version20261231020000',
                'DoctrineMigrations\\Version20261231110000',
                'DoctrineMigrations\\Version20261231150000',
                'DoctrineMigrations\\Version20261231200000',
                'DoctrineMigrations\\Version20261231203000',
                'DoctrineMigrations\\Version20261231210000',
                'DoctrineMigrations\\Version20261231213000',
                'DoctrineMigrations\\Version20261231220000',
                'DoctrineMigrations\\Version20270101050000',
                'DoctrineMigrations\\Version20270101060000',
                'DoctrineMigrations\\Version20270101070000',
                'DoctrineMigrations\\Version20270101080000',
                'DoctrineMigrations\\Version20270101100000',
                'DoctrineMigrations\\Version20270101120000',
                'DoctrineMigrations\\Version20270101140000',
                'DoctrineMigrations\\Version20270101170000',
                'DoctrineMigrations\\Version20270102000000',
                'DoctrineMigrations\\Version20270102010000',
                'DoctrineMigrations\\Version20270102020000',
                'DoctrineMigrations\\Version20270102030000',
                'DoctrineMigrations\\Version20270102040000',
                'DoctrineMigrations\\Version20270102050000',
                'DoctrineMigrations\\Version20270102060000',
                'DoctrineMigrations\\Version20270102070000',
                'DoctrineMigrations\\Version20270102140000',
                'DoctrineMigrations\\Version20270102150000',
                'DoctrineMigrations\\Version20270102160000',
                'DoctrineMigrations\\Version20270102180000',
            ],
            $this->connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version'),
        );
        self::assertSame(181, (int) $this->connection->fetchOne("SELECT count(*) FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'"));
        foreach ([
            'video_placements',
            'video_placement_episode',
            'library_provider_orders',
            'series_viewing_progress',
            'catalog_outro_runs',
            'catalog_outro_windows',
            'catalog_outro_decisions',
            'member_series_subtitle_preferences',
            'member_series_audio_preferences',
            'eq_profile_recoveries',
            'eq_output_assignments',
            'user_settings',
        ] as $table) {
            self::assertSame($table, $this->connection->fetchOne('SELECT to_regclass(?)::text', [$table]));
        }
        self::assertSame(['TimeZone=UTC'], $this->databaseSettings($this->connection));
        $this->assertSchedules();
        $this->assertIdentitiesAllocate();
        $catalog = $this->catalog('public');
        $seeds = $this->connection->fetchAllAssociative('SELECT * FROM scheduled_jobs ORDER BY id');
        $history = $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions');
        self::assertSame(0, $this->migrate($this->factory()));
        self::assertSame($catalog, $this->catalog('public'));
        self::assertSame($seeds, $this->connection->fetchAllAssociative('SELECT * FROM scheduled_jobs ORDER BY id'));
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions'));

        $failure = $this->refused($this->factory(), '0');
        self::assertStringContainsString('The initial application schema cannot be downgraded.', $failure);
        self::assertSame($catalog, $this->catalog('public'));
        self::assertSame($seeds, $this->connection->fetchAllAssociative('SELECT * FROM scheduled_jobs ORDER BY id'));
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions'));

        self::assertSame(0, $this->migrate($this->factory(true)));
        self::assertSame(count($history) + 1, (int) $this->connection->fetchOne('SELECT count(*) FROM doctrine_migration_versions'));
        self::assertSame('future_migration_probe', $this->connection->fetchOne("SELECT to_regclass('future_migration_probe')::text"));
    }

    public function testAFreshDatabaseMigratesToTheEndAsItsUnprivilegedOwner(): void
    {
        self::assertSame(
            [false, true],
            [
                (bool) $this->connection->fetchOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user'),
                (bool) $this->connection->fetchOne('SELECT datdba = (SELECT oid FROM pg_roles WHERE rolname = current_user) FROM pg_database WHERE datname = current_database()'),
            ],
        );
        self::assertSame(0, $this->migrate($this->factory()));
        $this->assertSchedules();
        self::assertSame(7, (int) $this->connection->fetchOne("SELECT count(*) FROM pg_extension WHERE extname <> 'plpgsql'"));
    }

    public function testFixtureBootstrapRefusesAnExistingTableWithoutTouchingData(): void
    {
        $this->connection->executeStatement('CREATE SCHEMA fixture');
        $this->connection->executeStatement('SET search_path TO fixture, public');
        $this->connection->executeStatement('CREATE TABLE saved (id integer); INSERT INTO saved VALUES (17)');
        try {
            FinalSchemaBootstrap::bootstrap($this->connection);
            self::fail('Fixture bootstrap must reject a populated namespace.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('fixture', $exception->getMessage());
        }
        self::assertSame(17, (int) $this->connection->fetchOne('SELECT id FROM saved'));
        self::assertNull($this->connection->fetchOne("SELECT to_regclass('fixture.users')") ?: null);
    }

    public function testSessionsOfAMigratedDatabaseStartInUtc(): void
    {
        // Upper case and a hyphen: the statement must quote the database name.
        $database = 'Time-Zone-' . (random_bytes(6) |> bin2hex(...));
        $this->admin->executeStatement('CREATE DATABASE ' . $this->admin->quoteIdentifier($database));
        $connection = DriverManager::getConnection(['dbname' => $database] + $this->connection->getParams());
        try {
            self::assertSame([], $this->databaseSettings($connection));
            self::assertSame(0, $this->migrate($this->factory(connection: $connection)));
            self::assertSame(['TimeZone=UTC'], $this->databaseSettings($connection));
            self::assertSame('UTC', $this->defaultZone($connection));
        } finally {
            $connection->close();
            $this->admin->executeStatement('DROP DATABASE ' . $this->admin->quoteIdentifier($database) . ' WITH (FORCE)');
        }
    }

    /** @return list<string> the current database's own settings, for every role */
    private function databaseSettings(Connection $connection): array
    {
        return $connection->fetchFirstColumn('SELECT unnest(setconfig) FROM pg_db_role_setting WHERE setrole = 0 AND setdatabase = (SELECT oid FROM pg_database WHERE datname = current_database())');
    }

    /** The zone a new session of $connection's database starts with. */
    private function defaultZone(Connection $connection): string
    {
        $session = DriverManager::getConnection($connection->getParams());
        try {
            return (string) $session->fetchOne("SELECT reset_val FROM pg_settings WHERE name = 'TimeZone'");
        } finally {
            $session->close();
        }
    }

    private function assertSchedules(): void
    {
        $jobs = $this->connection->fetchAllAssociative('SELECT * FROM scheduled_jobs ORDER BY id');
        $expected = [
            ['0199bf3c-8a00-7000-8000-0a07c0de9e01', '30 3 * * *', 'App\\Auth\\Application\\Command\\OAuth\\PurgeExpiredOAuthCodesCommand', [], '03:30:00'],
            ['0199bf3c-8a00-7000-8000-0a07c0de9e02', '0 4 * * *', 'App\\Recommendation\\Application\\Command\\GenerateRecommendationsCommand', ['mode' => 'incremental', 'automatic' => true], '04:00:00'],
            ['0199bf3c-8a00-7000-8000-0a07c0de9e04', '*/10 * * * *', 'App\\Catalog\\Application\\Command\\RecoverAlbumMatchQueueCommand', [], null],
            ['0199bf3c-8a00-7000-8000-0a07c0de9e06', '45 3 * * *', 'App\\Auth\\Application\\Command\\OAuth\\PurgeRevokedPersonalAccessClientsCommand', [], '03:45:00'],
            ['01a2221e-ed3d-7870-a5e4-1944229e886f', '* * * * *', 'App\\Catalog\\Application\\Command\\RecoverVideoMatchQueueCommand', [], null],
            ['01a2221e-ed3d-7870-a5e4-1944229e8870', '* * * * *', 'App\\Catalog\\Application\\Command\\RecoverIntroAnalysisCommand', [], null],
            ['01a22224-553b-7708-87b8-d410a61bab19', '15 4 * * *', 'App\\Catalog\\Application\\Command\\RefreshVideoMatchesCommand', [], '04:15:00'],
            ['01a23741-0a30-7629-9501-05e981d56d95', '* * * * *', 'App\\Transcode\\Application\\Command\\ExpireStaleTranscodeSessionsCommand', [], null],
            ['01a23741-0a32-7784-8a82-34c2f58e393f', '0 * * * *', 'App\\Transcode\\Application\\Command\\CleanupOrphanedJobsCommand', [], null],
            ['01a23840-8197-7059-95b0-8e961a61be72', '30 4 * * *', 'App\\Transcode\\Application\\Command\\SweepTranscodeCacheCommand', [], '04:30:00'],
            ['01a26b47-f78b-7f57-b360-5b8b5a6a64e9', '* * * * *', 'App\\Auth\\Application\\Command\\User\\DisableExpiredGuestAccountsCommand', [], null],
            ['01a26cc6-149d-7017-9a53-d08aaa81235b', '45 4 * * *', 'App\\Party\\Application\\Command\\PurgeEndedPartiesCommand', [], '04:45:00'],
            ['01a285ac-0b7d-76db-abde-c9d9c202593f', '*/15 * * * *', 'App\\Download\\Application\\Command\\PurgeDownloadsCommand', [], null],
            ['01a2a8b0-f1fd-76e0-9085-5aac45560934', '*/15 * * * *', 'App\\Radio\\Application\\Command\\SyncDueRadioCountriesCommand', [], null],
            ['01a2b2c8-ca1a-7ccc-8b48-78f70da56944', '0 5 * * *', 'App\\Auth\\Application\\Command\\AdministratorAction\\PurgeAdministratorActionsCommand', [], '05:00:00'],
            ['01a2be9d-812d-7f2d-91f7-66e5385e0ce8', '15 * * * *', 'App\\Recommendation\\Application\\Command\\MeasureSongSoundsCommand', [], null],
            ['01a2ce5c-6ad0-7c63-9b7e-3f0f5a9d2c41', '45 * * * *', 'App\\Reading\\Application\\Command\\RecognizePagesCommand', [], null],
            ['01a2cfc7-af60-726e-9424-d0ce2a4d848a', '*/15 * * * *', 'App\\SpokenAudio\\Application\\Command\\ReadDueFeedsCommand', [], null],
            ['01a2d6e4-3c1f-7b52-8a0d-5e7f2c9b4d16', '* * * * *', 'App\\Auth\\Application\\Command\\User\\FinishAccountDeletionsCommand', [], null],
        ];
        self::assertCount(count($expected), $jobs);
        foreach ($jobs as $index => $job) {
            [$id, $expression, $command, $parameters, $time] = $expected[$index];
            self::assertSame($id, $job['id']);
            self::assertSame($expression, $job['expression']);
            self::assertSame($command, $job['command']);
            self::assertSame($parameters, json_decode($job['parameters'], true, flags: JSON_THROW_ON_ERROR));
            self::assertSame('active', $job['status']);
            self::assertSame('messenger', $job['job_type']);
            self::assertSame(0, (int) $job['run_count']);
            self::assertNull($job['last_run_at']);
            self::assertNull($job['evaluated_through']);
            $ofALaterMigration = [
                'App\\Radio\\Application\\Command\\SyncDueRadioCountriesCommand',
                'App\\Auth\\Application\\Command\\AdministratorAction\\PurgeAdministratorActionsCommand',
                'App\\Recommendation\\Application\\Command\\MeasureSongSoundsCommand',
                'App\\Reading\\Application\\Command\\RecognizePagesCommand',
                'App\\SpokenAudio\\Application\\Command\\ReadDueFeedsCommand',
                'App\\Auth\\Application\\Command\\User\\FinishAccountDeletionsCommand',
            ];
            if (!in_array($command, $ofALaterMigration, true)) {
                self::assertSame($jobs[0]['created_at'], $job['created_at'], 'The jobs of the initial migration share one clock sample.');
            }
            self::assertSame($job['created_at'], $job['updated_at']);
            self::assertSame($job['created_at'], $job['recovery_after']);
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{21}$/D', $job['public_id']);
            $sample = new \DateTimeImmutable($job['created_at']);
            $next = new \DateTimeImmutable($job['next_run_at']);
            self::assertGreaterThan($sample, $next);
            if ($time === null) {
                [$interval, $minute] = match ($expression) {
                    '* * * * *' => [1, 0],
                    '0 * * * *' => [60, 0],
                    '15 * * * *' => [60, 15],
                    '45 * * * *' => [60, 45],
                    '*/15 * * * *' => [15, 0],
                    default => [10, 0],
                };
                self::assertSame($minute, (int) $next->format('i') % $interval);
                self::assertSame('00.000000', $next->format('s.u'));
                self::assertLessThanOrEqual($sample->modify('+' . $interval . ' minutes'), $next);
                continue;
            }
            self::assertSame($time, $next->setTimezone(new \DateTimeZone('UTC'))->format('H:i:s'));
            self::assertLessThanOrEqual($sample->modify('+1 day'), $next);
        }
        self::assertSame(count($expected), array_column($jobs, 'public_id') |> array_unique(...) |> count(...));
        self::assertSame(count($expected), array_column($jobs, 'revision') |> array_unique(...) |> count(...));
        self::assertSame(
            1,
            (int) $this->connection->fetchOne("SELECT count(*) FROM query_change_inbox WHERE family = 'admin-jobs'"),
            'The initial migration seeds its jobs before it creates the triggers; the jobs of five later migrations are captured, and a still later one keeps their scope once.',
        );
        self::assertSame('O', $this->connection->fetchOne("SELECT tgenabled FROM pg_trigger WHERE tgrelid = 'scheduled_jobs'::regclass AND tgname = 'query_capture_insert'"));
    }

    private function assertIdentitiesAllocate(): void
    {
        self::assertSame(['d', 'd'], $this->connection->fetchFirstColumn("SELECT attidentity FROM pg_attribute WHERE attrelid IN ('domain_event_outbox'::regclass, 'domain_event_outbox_delivery'::regclass) AND attname = 'id' ORDER BY attrelid"));
        foreach (range(1, 2) as $expected) {
            self::assertSame($expected, (int) $this->connection->fetchOne("INSERT INTO domain_event_outbox (event_class, event_name, payload, created_at) VALUES ('Probe', 'probe', '{}', now()) RETURNING id"));
            self::assertSame($expected, (int) $this->connection->fetchOne("INSERT INTO domain_event_outbox_delivery (channel, notification_id, payload) VALUES ('email', ?, '{}') RETURNING id", ['baander.app:' . $expected]));
        }
    }

    private function factory(bool $future = false, ?Connection $connection = null): DependencyFactory
    {
        $configuration = [
            'migrations_paths' => ['DoctrineMigrations' => dirname(__DIR__, 2) . '/migrations'],
            'table_storage' => ['table_name' => 'doctrine_migration_versions'],
            'all_or_nothing' => true,
        ];
        if ($future) {
            require_once dirname(__DIR__) . '/Fixtures/Migrations/Version20990101000000.php';
            $configuration['migrations'] = [Version20990101000000::class];
        }

        return DependencyFactory::fromConnection(new ConfigurationArray($configuration), new ExistingConnection($connection ?? $this->connection));
    }

    private function migrate(DependencyFactory $factory, string $version = 'latest'): int
    {
        return new CommandTester(new MigrateCommand($factory))->execute(['version' => $version], ['interactive' => false]);
    }

    private function refused(DependencyFactory $factory, string $version = 'latest'): string
    {
        $tester = new CommandTester(new MigrateCommand($factory));
        try {
            $exit = $tester->execute(['version' => $version], ['interactive' => false]);
        } catch (\Throwable $exception) {
            return $exception->getMessage() . $tester->getDisplay();
        }
        self::assertNotSame(0, $exit, 'Migration must refuse this target.');

        return $tester->getDisplay();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function catalog(string $schema): array
    {
        return [
            'relations' => $this->connection->fetchAllAssociative('SELECT c.oid, c.relname, c.relkind, c.relfilenode FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? ORDER BY c.oid', [$schema]),
            'types' => $this->connection->fetchAllAssociative('SELECT t.oid, t.typname, t.typtype FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = ? ORDER BY t.oid', [$schema]),
            'routines' => $this->connection->fetchAllAssociative('SELECT p.oid, p.proname, p.prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = ? ORDER BY p.oid', [$schema]),
        ];
    }
}
