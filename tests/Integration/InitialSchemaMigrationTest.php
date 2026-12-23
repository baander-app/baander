<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentInventory;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentLease;
use App\Tests\Support\FinalSchemaBootstrap;
use App\Transcode\Domain\ValueObject\AudioProfile;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\ExecuteCommand;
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
        self::assertCount(117, $factory->getMigrationRepository()->getMigrations());
        self::assertSame(0, $this->migrate($factory));
        self::assertSame([
            'DoctrineMigrations\\Version20261017000000',
            'DoctrineMigrations\\Version20261017130000',
            'DoctrineMigrations\\Version20261017150000',
            'DoctrineMigrations\\Version20261017160000',
            'DoctrineMigrations\\Version20261017170000',
            'DoctrineMigrations\\Version20261018130000',
            'DoctrineMigrations\\Version20261021120000',
            'DoctrineMigrations\\Version20261030210000',
            'DoctrineMigrations\\Version20261031120000',
            'DoctrineMigrations\\Version20261101190000',
            'DoctrineMigrations\\Version20261101203000',
            'DoctrineMigrations\\Version20261101210000',
            'DoctrineMigrations\\Version20261102190000',
            'DoctrineMigrations\\Version20261102191000',
            'DoctrineMigrations\\Version20261102200000',
            'DoctrineMigrations\\Version20261103120000',
            'DoctrineMigrations\\Version20261103210000',
            'DoctrineMigrations\\Version20261104120000',
            'DoctrineMigrations\\Version20261105120000',
            'DoctrineMigrations\\Version20261107120000',
            'DoctrineMigrations\\Version20261110120000',
            'DoctrineMigrations\\Version20261111180000',
            'DoctrineMigrations\\Version20261113120000',
            'DoctrineMigrations\\Version20261114120000',
            'DoctrineMigrations\\Version20261115090000',
            'DoctrineMigrations\\Version20261115100000',
            'DoctrineMigrations\\Version20261115110000',
            'DoctrineMigrations\\Version20261115120000',
            'DoctrineMigrations\\Version20261117130000',
            'DoctrineMigrations\\Version20261119120000',
            'DoctrineMigrations\\Version20261119130000',
            'DoctrineMigrations\\Version20261119220000',
            'DoctrineMigrations\\Version20261120090000',
            'DoctrineMigrations\\Version20261120100000',
            'DoctrineMigrations\\Version20261120110000',
            'DoctrineMigrations\\Version20261121143000',
            'DoctrineMigrations\\Version20261121194500',
            'DoctrineMigrations\\Version20261121194600',
            'DoctrineMigrations\\Version20261121194700',
            'DoctrineMigrations\\Version20261121194800',
            'DoctrineMigrations\\Version20261122150000',
            'DoctrineMigrations\\Version20261122160000',
            'DoctrineMigrations\\Version20261122170000',
            'DoctrineMigrations\\Version20261125090307',
            'DoctrineMigrations\\Version20261125141000',
            'DoctrineMigrations\\Version20261125142000',
            'DoctrineMigrations\\Version20261125151723',
            'DoctrineMigrations\\Version20261126211000',
            'DoctrineMigrations\\Version20261126212434',
            'DoctrineMigrations\\Version20261126213944',
            'DoctrineMigrations\\Version20261126220235',
            'DoctrineMigrations\\Version20261127194100',
            'DoctrineMigrations\\Version20261128121000',
            'DoctrineMigrations\\Version20261128121100',
            'DoctrineMigrations\\Version20261128122300',
            'DoctrineMigrations\\Version20261128123000',
            'DoctrineMigrations\\Version20261128123100',
            'DoctrineMigrations\\Version20261128123500',
            'DoctrineMigrations\\Version20261128123600',
            'DoctrineMigrations\\Version20261128124500',
            'DoctrineMigrations\\Version20261128140000',
            'DoctrineMigrations\\Version20261128160000',
            'DoctrineMigrations\\Version20261128170000',
            'DoctrineMigrations\\Version20261128220000',
            'DoctrineMigrations\\Version20261128230000',
            'DoctrineMigrations\\Version20261128231000',
            'DoctrineMigrations\\Version20261128232000',
            'DoctrineMigrations\\Version20261129120000',
            'DoctrineMigrations\\Version20261129120100',
            'DoctrineMigrations\\Version20261129120200',
            'DoctrineMigrations\\Version20261129120300',
            'DoctrineMigrations\\Version20261129173000',
            'DoctrineMigrations\\Version20261129173100',
            'DoctrineMigrations\\Version20261129221500',
            'DoctrineMigrations\\Version20261130175000',
            'DoctrineMigrations\\Version20261130175100',
            'DoctrineMigrations\\Version20261201160000',
            'DoctrineMigrations\\Version20261201190000',
            'DoctrineMigrations\\Version20261201200000',
            'DoctrineMigrations\\Version20261201210000',
            'DoctrineMigrations\\Version20261202140000',
            'DoctrineMigrations\\Version20261202150000',
            'DoctrineMigrations\\Version20261202160000',
            'DoctrineMigrations\\Version20261202174500',
            'DoctrineMigrations\\Version20261202203000',
            'DoctrineMigrations\\Version20261212140000',
            'DoctrineMigrations\\Version20261212182000',
            'DoctrineMigrations\\Version20261212200000',
            'DoctrineMigrations\\Version20261212221500',
            'DoctrineMigrations\\Version20261213010000',
            'DoctrineMigrations\\Version20261213030000',
            'DoctrineMigrations\\Version20261213040000',
            'DoctrineMigrations\\Version20261213050000',
            'DoctrineMigrations\\Version20261213060000',
            'DoctrineMigrations\\Version20261214123000',
            'DoctrineMigrations\\Version20261217120000',
            'DoctrineMigrations\\Version20261217130000',
            'DoctrineMigrations\\Version20261217150000',
            'DoctrineMigrations\\Version20261217160000',
            'DoctrineMigrations\\Version20261217170000',
            'DoctrineMigrations\\Version20261217180000',
            'DoctrineMigrations\\Version20261217190000',
            'DoctrineMigrations\\Version20261217220000',
            'DoctrineMigrations\\Version20261218090000',
            'DoctrineMigrations\\Version20261218090100',
            'DoctrineMigrations\\Version20261218120000',
            'DoctrineMigrations\\Version20261219170000',
            'DoctrineMigrations\\Version20261219180000',
            'DoctrineMigrations\\Version20261220120000',
            'DoctrineMigrations\\Version20261220140000',
            'DoctrineMigrations\\Version20261220150000',
            'DoctrineMigrations\\Version20261220160000',
            'DoctrineMigrations\\Version20261220170000',
            'DoctrineMigrations\\Version20261220180000',
            'DoctrineMigrations\\Version20261222100000',
            'DoctrineMigrations\\Version20261223110000',
            'DoctrineMigrations\\Version20261223170000',
        ], $this->connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version'));
        self::assertSame(145, (int) $this->connection->fetchOne("SELECT count(*) FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'"));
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
        self::assertStringContainsString('Favorites are loves now, and user_favorites is gone.', $failure);
        self::assertSame($catalog, $this->catalog('public'));
        self::assertSame($seeds, $this->connection->fetchAllAssociative('SELECT * FROM scheduled_jobs ORDER BY id'));
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions'));

        self::assertSame(0, $this->migrate($this->factory(true)));
        self::assertSame(count($history) + 1, (int) $this->connection->fetchOne('SELECT count(*) FROM doctrine_migration_versions'));
        self::assertSame('future_migration_probe', $this->connection->fetchOne("SELECT to_regclass('future_migration_probe')::text"));
    }

    public function testLiveCaptureUpgradePreservesAppliedHistoryDataAndPendingScopes(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261030210000'));
        $admin = Uuid::generate()->toString();
        $superAdmin = Uuid::generate()->toString();
        foreach ([[$admin, 'ROLE_ADMIN'], [$superAdmin, 'ROLE_SUPER_ADMIN']] as [$user, $role]) {
            $this->connection->executeStatement(
                "INSERT INTO users (id, public_id, name, email, password, roles, created_at, updated_at) VALUES (?, ?, 'Capture upgrade', ?, 'hash', ?::jsonb, clock_timestamp(), clock_timestamp())",
                [$user, new PublicId()->toString(), 'capture-upgrade-' . $role . '@baander.app', json_encode([$role], JSON_THROW_ON_ERROR)],
            );
        }
        $library = Uuid::generate()->toString();
        $this->connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at) VALUES (?, ?, 'Capture upgrade', 'capture-upgrade', '/capture-upgrade', 'music', clock_timestamp(), clock_timestamp())",
            [$library, new PublicId()->toString()],
        );
        $file = Uuid::generate()->toString();
        $this->connection->insert('library_file_index', [
            'id' => $file, 'library_id' => $library, 'path' => '/capture-upgrade/unmatched.flac',
            'hash' => 'capture-upgrade', 'size' => 100, 'extension' => 'flac',
            'modified_at' => 1, 'discovered_at' => '2026-10-31 12:00:00+00',
        ]);
        $this->connection->insert('query_scope_revision', [
            'family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library, 'revision' => 17,
        ]);
        $readers = fn(): array => $this->connection->fetchFirstColumn(
            "SELECT scope_id FROM query_live_recommendation_readers('song', :source, 'song', :target) ORDER BY scope_id",
            ['source' => $file, 'target' => $file],
        );
        $settingsReaders = fn(): array => $this->connection->fetchFirstColumn(
            "SELECT scope_id FROM query_live_capture('system_settings', '{}', '{recommendations}', '{}') ORDER BY scope_id",
        );
        $fileScopes = fn(): array => $this->connection->fetchAllAssociative(
            "SELECT * FROM query_live_capture('library_file_index', :row::jsonb, '{catalog,libraries,recommendations,admin-media}', '{library}') ORDER BY family, scope_kind, scope_id",
            ['row' => json_encode(['library_id' => $library, 'path' => '/capture-upgrade/unmatched.flac'], JSON_THROW_ON_ERROR)],
        );
        self::assertSame([$admin], $readers());
        self::assertSame([$admin], $settingsReaders());
        $scopes = $fileScopes();
        self::assertSame([
            ['family' => 'admin-media', 'scope_kind' => 'admin', 'scope_id' => '*'],
            ['family' => 'catalog', 'scope_kind' => 'library', 'scope_id' => $library],
            ['family' => 'libraries', 'scope_kind' => 'library', 'scope_id' => $library],
        ], $scopes);
        $snapshot = function (): array {
            $rows = [];
            foreach (['users', 'libraries', 'library_file_index', 'query_change_inbox'] as $table) {
                $rows[$table] = $this->connection->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY id');
            }
            $rows['query_scope_revision'] = $this->connection->fetchAllAssociative('SELECT * FROM query_scope_revision ORDER BY family, scope_kind, scope_id');

            return $rows;
        };
        $before = $snapshot();
        $history = $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions ORDER BY version');
        $catalog = $this->catalog('public');

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261031120000'));

        self::assertSame($before, $snapshot(), 'Replacing capture functions preserves data, pending changes and revision tombstones.');
        $afterHistory = $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions ORDER BY version');
        $leadingHistory = array_slice($afterHistory, 0, count($history));
        self::assertSame($history, $leadingHistory);
        self::assertSame('DoctrineMigrations\\Version20261031120000', $afterHistory[count($history)]['version']);
        $afterCatalog = $this->catalog('public');
        self::assertSame($catalog['relations'], $afterCatalog['relations'], 'Replacing capture functions preserves every relation OID and file node.');
        self::assertSame($catalog['types'], $afterCatalog['types']);
        self::assertSame(array_column($catalog['routines'], 'oid'), array_column($afterCatalog['routines'], 'oid'));
        $changed = [];
        foreach ($catalog['routines'] as $index => $routine) {
            if ($routine !== $afterCatalog['routines'][$index]) {
                $changed[] = $routine['proname'];
            }
        }
        self::assertEqualsCanonicalizing(['query_live_recommendation_readers', 'query_live_capture'], $changed);
        self::assertEqualsCanonicalizing([$admin, $superAdmin], $readers());
        self::assertEqualsCanonicalizing([$admin, $superAdmin], $settingsReaders());
        self::assertSame($scopes, $fileScopes());
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261031120000'));
        self::assertSame($afterHistory, $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions ORDER BY version'));
        self::assertSame(0, $this->migrate($this->factory()));
        self::assertSame(self::withLaterColumns($before), $snapshot(), 'Subsequent migrations preserve captured data and pending scopes.');
    }

    /**
     * Extend the saved rows with subsequently added column defaults.
     *
     * @param array<string, list<array<string, mixed>>> $snapshot
     * @return array<string, list<array<string, mixed>>>
     */
    private static function withLaterColumns(array $snapshot): array
    {
        $snapshot['users'] = array_map(static function (array $row): array {
            unset($row['totp_secret']);

            return [...$row, 'totp_secret_ciphertext' => null, 'totp_last_used_step' => null, 'pending_email' => null, 'credential_epoch' => 0, 'guest' => false, 'guest_expires_at' => null];
        }, $snapshot['users']);
        $snapshot['libraries'] = array_map(static fn(array $row): array => [...$row, 'intro_analysis_enabled' => false], $snapshot['libraries']);

        return $snapshot;
    }

    public function testMediaUpgradeKeepsKnownReceiptsAndDerivesOnlyEstablishedJobOwners(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261017150000'));
        $users = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        foreach ($users as $index => $user) {
            $this->connection->executeStatement("INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Media upgrade', ?, 'hash', clock_timestamp(), clock_timestamp())", [$user, new PublicId()->toString(), 'media-upgrade-' . $index . '@baander.app']);
        }
        $jobs = [];
        $videos = [];
        foreach (range(0, 3) as $index) {
            $video = Uuid::generate()->toString();
            $job = Uuid::generate()->toString();
            $videos[] = $video;
            $jobs[] = $job;
            $this->connection->executeStatement("INSERT INTO videos (id, public_id, path, hash, created_at, updated_at) VALUES (?, ?, ?, ?, clock_timestamp(), clock_timestamp())", [$video, new PublicId()->toString(), '/media-upgrade/' . $index . '.mp4', $video]);
            $this->connection->executeStatement("INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, created_at, updated_at) VALUES (?, ?, ?, '720p', clock_timestamp(), clock_timestamp())", [$job, new PublicId()->toString(), $video]);
        }
        $runtimeSession = null;
        foreach ([[$users[0], $users[1]], [$users[0], $users[0]], [$users[0], $users[1]]] as $index => $owners) {
            foreach ($owners as $ownerIndex => $owner) {
                $session = Uuid::generate()->toString();
                $this->connection->executeStatement('INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, clock_timestamp(), clock_timestamp())', [$session, new PublicId()->toString(), $owner, $jobs[$index], $videos[$index]]);
                if ($index === 0 && $ownerIndex === 0) {
                    $runtimeSession = $session;
                }
            }
        }
        $this->connection->executeStatement("UPDATE transcode_jobs SET status = 'completed', reference_count = 2, total_segments = 2, completed_segments = 2 WHERE id = ?", [$jobs[0]]);
        $this->connection->executeStatement("UPDATE transcode_sessions SET state = 'active' WHERE id = ?", [$runtimeSession]);
        $desired = json_encode(['status' => 'paused', 'position' => 10.0, 'segmentIndex' => 0, 'audioLanguages' => ['en'], 'audioProfile' => AudioProfile::streamingStereo()->jsonSerialize()], JSON_THROW_ON_ERROR);
        $this->connection->executeStatement(<<<'SQL'
INSERT INTO transcode_runtime_state (job_id, session_id, request_id, last_control_request_id, desired, desired_revision, observed_revision, generation, outcome, output_directory, admission_deadline, worker_namespace, worker_boot_id, worker_id, worker_launch_generation, worker_lease_epoch, claim_token, lease_expires_at, updated_at)
VALUES (?, ?, 'start-upgrade', 'seek-upgrade', CAST(? AS jsonb), 2, 2, 7, 'complete', '/old-output/generation-7', clock_timestamp() - interval '1 second', 'baander.app:workers', ?, 'media', 1, 1, 'old-claim', clock_timestamp() + interval '1 hour', clock_timestamp())
SQL, [$jobs[0], $runtimeSession, $desired, str_repeat('a', 32)]);

        self::assertSame(0, $this->migrate($this->factory()));

        $owners = $this->connection->fetchAllKeyValue('SELECT id::text, owner_user_id::text FROM transcode_jobs');
        self::assertSame($users[0], $owners[$jobs[0]], 'The runtime session establishes an owner even when older attachments have other users.');
        self::assertSame($users[0], $owners[$jobs[1]], 'One distinct session owner establishes ownership without a runtime.');
        self::assertNull($owners[$jobs[2]], 'Ambiguous history must remain unowned.');
        self::assertNull($owners[$jobs[3]], 'A job without sessions must remain unowned.');
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT count(*) FROM transcode_jobs'));
        self::assertSame(6, (int) $this->connection->fetchOne('SELECT count(*) FROM transcode_sessions'));
        self::assertSame('completed', $this->connection->fetchOne('SELECT status FROM transcode_jobs WHERE id = ?', [$jobs[0]]));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT reference_count FROM transcode_jobs WHERE id = ?', [$jobs[0]]));
        self::assertSame('seek-upgrade', $this->connection->fetchOne('SELECT request_id FROM transcode_control_receipts WHERE session_id = ?', [$runtimeSession]));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'transcode_runtime_state' AND column_name = 'last_control_request_id'"));
        $runtime = $this->connection->fetchAssociative('SELECT * FROM transcode_runtime_state WHERE job_id = ?', [$jobs[0]]);
        self::assertIsArray($runtime);
        self::assertSame('accepted', $runtime['outcome']);
        self::assertSame(8, $runtime['generation']);
        self::assertSame(0, $runtime['observed_revision']);
        self::assertSame(2, $runtime['desired_revision']);
        self::assertEquals(json_decode($desired, true, 512, JSON_THROW_ON_ERROR), json_decode($runtime['desired'], true, 512, JSON_THROW_ON_ERROR));
        self::assertNull($runtime['output_directory']);
        self::assertNull($runtime['claim_token']);
        self::assertNull($runtime['worker_boot_id']);
        self::assertNull($runtime['lease_expires_at']);
        $this->connection->executeStatement("INSERT INTO transcode_jobs (id, public_id, video_id, owner_user_id, request_id, quality_tier_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, '720p', clock_timestamp(), clock_timestamp())", [Uuid::generate()->toString(), new PublicId()->toString(), $videos[0], $users[1], Uuid::generate()->toString()]);
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT count(*) FROM transcode_jobs'));
    }

    public function testPopulatedPlaylistUpgradePreservesMetadataMembershipsAndIdentities(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261017000000'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM doctrine_migration_versions'));
        $ownerId = new Uuid()->toString();
        $collaboratorId = new Uuid()->toString();
        $libraryId = new Uuid()->toString();
        $albumId = new Uuid()->toString();
        $playlistId = new Uuid()->toString();
        foreach ([$ownerId => 'owner', $collaboratorId => 'collaborator'] as $id => $name) {
            $this->connection->executeStatement(
                "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 'hash', '2026-10-01 10:00:00+00', '2026-10-02 11:00:00+00')",
                [$id, new PublicId()->toString(), $name, $name . '@baander.app'],
            );
        }
        $this->connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at)
             VALUES (?, ?, 'Upgrade library', 'upgrade', '/upgrade', 'music', '2026-10-01 10:00:00+00', '2026-10-02 11:00:00+00')",
            [$libraryId, new PublicId()->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at)
             VALUES (?, ?, ?, 'Upgrade album', 'album', '2026-10-01 10:00:00+00', '2026-10-02 11:00:00+00')",
            [$albumId, new PublicId()->toString(), $libraryId],
        );
        $this->connection->executeStatement(
            "INSERT INTO playlists (id, public_id, user_id, name, description, is_public, is_collaborative, is_smart, smart_rules, created_at, updated_at)
             VALUES (?, ?, ?, 'Kept playlist', 'Kept description', true, true, false, '{\"limit\":17}', '2026-10-01 10:00:00+00', '2026-10-02 11:00:00+00')",
            [$playlistId, new PublicId()->toString(), $ownerId],
        );
        foreach ([3, 9] as $position) {
            $songId = new Uuid()->toString();
            $this->connection->executeStatement(
                "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, 512, 'audio/flac', '2026-10-01 10:00:00+00', '2026-10-02 11:00:00+00')",
                [$songId, new PublicId()->toString(), $albumId, 'Song ' . $position, '/upgrade/' . $position . '.flac'],
            );
            $this->connection->executeStatement(
                "INSERT INTO playlist_song (id, playlist_id, song_id, position, created_at, updated_at)
                 VALUES (?, ?, ?, ?, '2026-10-03 12:00:00+00', '2026-10-04 13:00:00+00')",
                [new Uuid()->toString(), $playlistId, $songId, $position],
            );
        }
        $this->connection->executeStatement(
            "INSERT INTO playlist_collaborators (id, playlist_id, user_id, role, created_at, updated_at)
             VALUES (?, ?, ?, 'editor', '2026-10-05 14:00:00+00', '2026-10-06 15:00:00+00')",
            [new Uuid()->toString(), $playlistId, $collaboratorId],
        );
        $snapshot = function (): array {
            $rows = [];
            foreach (['users', 'libraries', 'albums', 'songs', 'playlists', 'playlist_song', 'playlist_collaborators'] as $table) {
                $rows[$table] = $this->connection->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY id');
            }

            return $rows;
        };
        $before = $snapshot();

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261017130000'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM doctrine_migration_versions'));
        $after = $snapshot();
        self::assertSame(0, (int) $after['playlists'][0]['persistence_version']);
        $withoutVersion = $after;
        unset($withoutVersion['playlists'][0]['persistence_version']);
        self::assertSame($before, $withoutVersion, 'The forward migration preserves complete rows, including child identities, positions and timestamps.');
        $history = $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions ORDER BY version');
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261017130000'));
        self::assertSame($after, $snapshot());
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM doctrine_migration_versions ORDER BY version'));

        $this->connection->beginTransaction();
        try {
            try {
                $this->connection->executeStatement('UPDATE playlists SET persistence_version = -1 WHERE id = ?', [$playlistId]);
                self::fail('Playlist persistence versions must be non-negative.');
            } catch (DriverException $error) {
                self::assertSame('23514', $error->getSQLState());
                self::assertStringContainsString('chk_playlists_persistence_version', $error->getMessage());
            }
        } finally {
            $this->connection->rollBack();
        }
        self::assertSame($after, $snapshot());
        self::assertSame(0, $this->migrate($this->factory()));
        self::assertSame($after['playlists'], $snapshot()['playlists']);
        self::assertSame($after['playlist_song'], $snapshot()['playlist_song']);
        self::assertSame($after['playlist_collaborators'], $snapshot()['playlist_collaborators']);
    }

    public function testKeyBindingUpgradeDeletesUnboundAuthorizationCodesAndKeepsTheirClientsAndUsers(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261117130000'));
        [$user, $client] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Key binding upgrade', 'key-binding-upgrade@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$user, new PublicId()->toString()],
        );
        $this->connection->insert('oauth_clients', [
            'id' => $client, 'public_id' => new PublicId()->toString(), 'name' => 'Key binding upgrade',
            'redirect' => '["https://app.baander.app/callback"]', 'created_at' => '2026-11-19 12:00:00+00', 'updated_at' => '2026-11-19 12:00:00+00',
        ]);
        $this->connection->insert('oauth_auth_codes', [
            'id' => Uuid::generate()->toString(), 'code_id' => random_bytes(16) |> bin2hex(...), 'client_id' => $client, 'user_id' => $user,
            'redirect_uri' => 'https://app.baander.app/callback', 'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256', 'expires_at' => '2026-11-19 12:01:00+00', 'created_at' => '2026-11-19 12:00:00+00', 'updated_at' => '2026-11-19 12:00:00+00',
        ]);

        self::assertSame(0, $this->migrate($this->factory()));

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_auth_codes'), 'A code without a key binding cannot be given one.');
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_clients WHERE id = ?', [$client]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM users WHERE id = ?', [$user]));
        self::assertSame('NO', $this->connection->fetchOne(
            "SELECT is_nullable FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'oauth_auth_codes' AND column_name = 'dpop_jkt'",
        ));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_pushed_authorization_requests'));
    }

    /**
     * The credential epoch upgrade ends stored sessions and authorization codes, which carry
     * no epoch and raw refresh tokens, and keeps accounts, clients and device codes: users
     * start at epoch 0, and a stored device code approval has no epoch, so it issues nothing.
     */
    public function testCredentialEpochUpgradeEndsStoredSessionsAndCodesAndKeepsAccounts(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261120100000'));
        [$user, $client, $access, $refresh, $device] = [Uuid::generate()->toString(), Uuid::generate()->toString(), Uuid::generate()->toString(), Uuid::generate()->toString(), Uuid::generate()->toString()];
        $times = ['created_at' => '2026-11-20 12:00:00+00', 'updated_at' => '2026-11-20 12:00:00+00'];
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Epoch upgrade', 'epoch-upgrade@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$user, new PublicId()->toString()],
        );
        $this->connection->insert('oauth_clients', ['id' => $client, 'public_id' => new PublicId()->toString(), 'name' => 'Epoch upgrade', 'redirect' => '["https://app.baander.app/callback"]', ...$times]);
        $this->connection->insert('oauth_access_tokens', ['id' => $access, 'token_id' => random_bytes(40) |> bin2hex(...), 'client_id' => $client, 'user_id' => $user, ...$times]);
        $this->connection->insert('oauth_refresh_tokens', ['id' => $refresh, 'token_id' => random_bytes(40) |> bin2hex(...), 'access_token_id' => $access, ...$times]);
        $this->connection->insert('oauth_token_metadata', ['id' => Uuid::generate()->toString(), 'token_id' => $access, ...$times]);
        $this->connection->insert('oauth_auth_codes', [
            'id' => Uuid::generate()->toString(), 'code_id' => random_bytes(16) |> bin2hex(...), 'client_id' => $client, 'user_id' => $user,
            'redirect_uri' => 'https://app.baander.app/callback', 'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256', 'dpop_jkt' => 'NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs', 'expires_at' => '2026-11-20 12:01:00+00', ...$times,
        ]);
        $this->connection->insert('oauth_device_codes', [
            'id' => $device, 'device_code' => random_bytes(16) |> bin2hex(...), 'user_code' => 'BCDFGHJK', 'user_id' => $user, 'client_id' => $client,
            'verification_uri' => 'https://app.baander.app/device', 'approved' => 'true', ...$times,
        ]);

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261120110000'));

        foreach (['oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_token_metadata', 'oauth_auth_codes'] as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne(sprintf('SELECT count(*) FROM %s', $table)), $table);
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT credential_epoch FROM users WHERE id = ?', [$user]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_clients WHERE id = ?', [$client]));
        self::assertNull($this->connection->fetchOne('SELECT credential_epoch FROM oauth_device_codes WHERE id = ?', [$device]));
        self::assertSame(
            [
                ['table_name' => 'oauth_access_tokens', 'column_name' => 'credential_epoch', 'is_nullable' => 'NO', 'column_default' => null],
                ['table_name' => 'oauth_auth_codes', 'column_name' => 'credential_epoch', 'is_nullable' => 'NO', 'column_default' => null],
                ['table_name' => 'oauth_device_codes', 'column_name' => 'credential_epoch', 'is_nullable' => 'YES', 'column_default' => null],
                ['table_name' => 'oauth_refresh_tokens', 'column_name' => 'chain_expires_at', 'is_nullable' => 'NO', 'column_default' => null],
                ['table_name' => 'oauth_refresh_tokens', 'column_name' => 'credential_epoch', 'is_nullable' => 'NO', 'column_default' => null],
                ['table_name' => 'users', 'column_name' => 'credential_epoch', 'is_nullable' => 'NO', 'column_default' => '0'],
            ],
            $this->connection->fetchAllAssociative(
                "SELECT table_name, column_name, is_nullable, column_default FROM information_schema.columns
                  WHERE table_schema = 'public' AND column_name IN ('credential_epoch', 'chain_expires_at') ORDER BY table_name, column_name",
            ),
        );
    }

    public function testDiscMenuIdleUpgradeStartsEachStoredSessionsWaitAtItsLastChangeAndDownKeepsTheSessions(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261202160000'));
        [$user, $video] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Disc menu upgrade', 'disc-menu-upgrade@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$user, new PublicId()->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO videos (id, public_id, path, hash, created_at, updated_at) VALUES (?, ?, '/media-upgrade/VIDEO_TS', ?, clock_timestamp(), clock_timestamp())",
            [$video, new PublicId()->toString(), $video],
        );
        $sessions = [
            Uuid::generate()->toString() => ['menu', 'worker', '2026-12-02 16:59:58.123456+00'],
            Uuid::generate()->toString() => ['closed', null, '2026-12-01 08:00:00.5+00'],
        ];
        foreach ($sessions as $id => [$status, $claim, $changed]) {
            $this->connection->executeStatement(
                <<<'SQL'
                    INSERT INTO disc_menu_sessions (
                        id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs, last_input_sequence,
                        forwarded_input_sequence, claim_token, lease_expires_at, client_read_at, created_at, updated_at
                    )
                    SELECT :id, :user, :client, v.id, v.public_id, :status, 3, '{}', '[]', 0, 0, CAST(:claim AS text),
                        CASE WHEN CAST(:claim AS text) IS NULL THEN NULL ELSE CAST(:changed AS timestamptz) + interval '15 seconds' END,
                        :changed, :changed, :changed
                    FROM videos v WHERE v.id = :video
                    SQL,
                ['id' => $id, 'user' => $user, 'client' => Uuid::generate()->toString(), 'status' => $status, 'claim' => $claim, 'changed' => $changed, 'video' => $video],
            );
        }
        $stored = static fn (Connection $connection): array => $connection->fetchAllAssociative('SELECT id, status, revision, updated_at FROM disc_menu_sessions ORDER BY id');
        $before = $stored($this->connection);

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261202174500'));

        self::assertSame(
            ['data_type' => 'timestamp with time zone', 'is_nullable' => 'NO', 'column_default' => null],
            $this->connection->fetchAssociative("SELECT data_type, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'disc_menu_sessions' AND column_name = 'idle_since'"),
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne('SELECT count(*) FROM disc_menu_sessions WHERE idle_since IS DISTINCT FROM updated_at'),
            'Each stored session waits from its last change, to the microsecond.',
        );
        self::assertSame($before, $stored($this->connection));

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261202160000'));
        self::assertFalse($this->connection->fetchOne("SELECT 1 FROM information_schema.columns WHERE table_name = 'disc_menu_sessions' AND column_name = 'idle_since'"));
        self::assertSame($before, $stored($this->connection), 'Removing the column keeps every session.');
    }

    public function testPartySyncUpgradeGivesEachStoredItemItsOwnPublicIdAndDownKeepsThePartyRows(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261212140000'));
        [$user, $party] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $items = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Party sync upgrade', 'party-sync-upgrade@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$user, new PublicId()->toString()],
        );
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO party_sessions (id, public_id, host_user_id, max_members, kind, control_shared, wait_for_everyone, play_state, anchor_position, revision, created_at, updated_at)
                VALUES (?, ?, ?, 10, 'jam', false, false, 'stopped', 0, 4, clock_timestamp(), clock_timestamp())
                SQL,
            [$party, new PublicId()->toString(), $user],
        );
        foreach ($items as $position => $item) {
            $this->connection->executeStatement(
                "INSERT INTO party_items (id, session_id, position, media_kind, state, added_by, added_at) VALUES (?, ?, ?, 'song', 'queued', ?, clock_timestamp())",
                [$item, $party, $position, $user],
            );
        }
        $this->connection->executeStatement(
            "INSERT INTO party_participants (id, public_id, session_id, user_id, joined_at, member_state, updated_at) VALUES (?, ?, ?, ?, clock_timestamp(), 'following', clock_timestamp())",
            [Uuid::generate()->toString(), new PublicId()->toString(), $party, $user],
        );
        $storedItems = static fn (Connection $connection): array => $connection->fetchAllAssociative('SELECT id, session_id, position, state FROM party_items ORDER BY position');
        $storedParticipants = static fn (Connection $connection): array => $connection->fetchAllAssociative('SELECT id, session_id, user_id, member_state FROM party_participants');
        $before = [$storedItems($this->connection), $storedParticipants($this->connection)];

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261212182000'));

        $publicIds = $this->connection->fetchFirstColumn('SELECT public_id FROM party_items ORDER BY position');
        self::assertCount(2, $publicIds);
        self::assertCount(2, array_unique($publicIds), 'Each stored item gets an ID of its own.');
        foreach ($publicIds as $publicId) {
            self::assertIsString($publicId);
            self::assertMatchesRegularExpression(PublicId::REGEX, $publicId);
        }
        self::assertSame(
            ['item_loaded' => false, 'hold_used' => false, 'sync_health' => null],
            $this->connection->fetchAssociative('SELECT item_loaded, hold_used, sync_health FROM party_participants'),
            'A stored participation has loaded nothing and spent no hold.',
        );
        self::assertSame(
            [],
            $this->connection->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name IN ('party_participants', 'party_items') AND column_default IS NOT NULL"),
            'The defaults that filled the stored rows are gone.',
        );
        self::assertSame($before, [$storedItems($this->connection), $storedParticipants($this->connection)]);

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261212140000'));

        self::assertFalse($this->connection->fetchOne("SELECT to_regclass('party_command_receipts') IS NOT NULL"));
        self::assertSame(
            [],
            $this->connection->fetchFirstColumn(
                "SELECT column_name FROM information_schema.columns WHERE (table_name, column_name) IN (('party_items', 'public_id'), ('party_participants', 'sync_health'), ('party_participants', 'item_loaded'), ('party_participants', 'hold_used'), ('party_participants', 'reported_position'), ('party_participants', 'reported_drift'))",
            ),
        );
        self::assertSame($before, [$storedItems($this->connection), $storedParticipants($this->connection)], 'Removing the columns keeps every item and participation.');
    }

    public function testQueueItemSnapshotsGiveStoredItemsAnEmptyTitleAndDownKeepsTheItems(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261212200000'));
        [$user, $party] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Party snapshot upgrade', 'party-snapshot-upgrade@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$user, new PublicId()->toString()],
        );
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO party_sessions (id, public_id, host_user_id, max_members, kind, control_shared, wait_for_everyone, play_state, anchor_position, revision, created_at, updated_at)
                VALUES (?, ?, ?, 10, 'jam', false, false, 'stopped', 0, 0, clock_timestamp(), clock_timestamp())
                SQL,
            [$party, new PublicId()->toString(), $user],
        );
        $this->connection->executeStatement(
            "INSERT INTO party_items (id, public_id, session_id, position, media_kind, state, added_by, added_at) VALUES (?, ?, ?, 0, 'song', 'played', ?, clock_timestamp())",
            [Uuid::generate()->toString(), new PublicId()->toString(), $party, $user],
        );
        $storedItems = static fn (Connection $connection): array => $connection->fetchAllAssociative('SELECT id, public_id, session_id, position, state FROM party_items');
        $snapshotColumns = "SELECT column_name, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'party_items' AND column_name IN ('title', 'subtitle', 'artwork', 'added_by_name') ORDER BY column_name";
        $before = $storedItems($this->connection);

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261212221500'));

        self::assertSame(
            ['title' => '', 'subtitle' => null, 'artwork' => null, 'added_by_name' => null],
            $this->connection->fetchAssociative('SELECT title, subtitle, artwork, added_by_name FROM party_items'),
        );
        self::assertSame(
            [
                ['column_name' => 'added_by_name', 'is_nullable' => 'YES', 'column_default' => null],
                ['column_name' => 'artwork', 'is_nullable' => 'YES', 'column_default' => null],
                ['column_name' => 'subtitle', 'is_nullable' => 'YES', 'column_default' => null],
                ['column_name' => 'title', 'is_nullable' => 'NO', 'column_default' => null],
            ],
            $this->connection->fetchAllAssociative($snapshotColumns),
            'Only the stored rows take the empty title; a new item names its own.',
        );
        self::assertSame($before, $storedItems($this->connection));

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261212200000'));

        self::assertSame([], $this->connection->fetchAllAssociative($snapshotColumns));
        self::assertSame($before, $storedItems($this->connection), 'Removing the columns keeps every item.');
    }

    public function testAdministratorEndRecordGivesStoredPartiesNoAdministratorEndAndDownKeepsTheParties(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261213030000'));
        $user = Uuid::generate()->toString();
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Party end upgrade', 'party-end-upgrade@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$user, new PublicId()->toString()],
        );
        foreach (['NULL', 'clock_timestamp()'] as $endedAt) {
            $this->connection->executeStatement(
                <<<SQL
                    INSERT INTO party_sessions (id, public_id, host_user_id, max_members, kind, control_shared, wait_for_everyone, play_state, anchor_position, revision, ended_at, created_at, updated_at)
                    VALUES (?, ?, ?, 10, 'jam', false, false, 'stopped', 0, 0, {$endedAt}, clock_timestamp(), clock_timestamp())
                    SQL,
                [Uuid::generate()->toString(), new PublicId()->toString(), $user],
            );
        }
        $storedParties = static fn (Connection $connection): array => $connection->fetchAllAssociative('SELECT id, public_id, ended_at FROM party_sessions ORDER BY id');
        $before = $storedParties($this->connection);

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261213040000'));

        self::assertSame([false, false], $this->connection->fetchFirstColumn('SELECT ended_by_administrator FROM party_sessions ORDER BY id'), 'No stored end records an administrator.');
        self::assertSame(
            ['is_nullable' => 'NO', 'column_default' => null],
            $this->connection->fetchAssociative("SELECT is_nullable, column_default FROM information_schema.columns WHERE table_name = 'party_sessions' AND column_name = 'ended_by_administrator'"),
            'The default that filled the stored rows is gone.',
        );
        try {
            $this->connection->executeStatement('UPDATE party_sessions SET ended_by_administrator = true WHERE ended_at IS NULL');
            self::fail('A running party cannot record an administrator\'s end.');
        } catch (DriverException $violation) {
            self::assertSame('23514', $violation->getSQLState());
            self::assertStringContainsString('chk_party_sessions_ended_by_administrator', $violation->getMessage());
        }
        self::assertSame(1, $this->connection->executeStatement('UPDATE party_sessions SET ended_by_administrator = true WHERE ended_at IS NOT NULL'));
        self::assertSame($before, $storedParties($this->connection));

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261213030000'));

        self::assertFalse($this->connection->fetchOne("SELECT 1 FROM information_schema.columns WHERE table_name = 'party_sessions' AND column_name = 'ended_by_administrator'"));
        self::assertFalse($this->connection->fetchOne("SELECT 1 FROM pg_constraint WHERE conname = 'chk_party_sessions_ended_by_administrator'"));
        self::assertSame($before, $storedParties($this->connection), 'Removing the column keeps every party.');
    }

    public function testTheSyncHealthNoStreamIsStoredOnlyAfterItsUpgradeAndDownClearsItKeepingTheOtherReports(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261213040000'));
        $party = Uuid::generate()->toString();
        $users = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        foreach ($users as $index => $user) {
            $this->connection->executeStatement(
                "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Party stream upgrade', ?, 'hash', clock_timestamp(), clock_timestamp())",
                [$user, new PublicId()->toString(), sprintf('party-stream-upgrade-%d@baander.app', $index)],
            );
        }
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO party_sessions (id, public_id, host_user_id, max_members, kind, control_shared, wait_for_everyone, play_state, anchor_position, revision, ended_by_administrator, created_at, updated_at)
                VALUES (?, ?, ?, 10, 'watch_party', false, true, 'playing', 0, 3, false, clock_timestamp(), clock_timestamp())
                SQL,
            [$party, new PublicId()->toString(), $users[0]],
        );
        foreach ($users as $user) {
            $this->connection->executeStatement(
                <<<'SQL'
                    INSERT INTO party_participants (id, public_id, session_id, user_id, joined_at, member_state, sync_health, item_loaded, hold_used, updated_at)
                    VALUES (?, ?, ?, ?, clock_timestamp(), 'following', 'buffering', true, false, clock_timestamp())
                    SQL,
                [Uuid::generate()->toString(), new PublicId()->toString(), $party, $user],
            );
        }
        $noStream = static fn (Connection $connection, string $user): int => $connection->executeStatement(
            "UPDATE party_participants SET sync_health = 'no_stream' WHERE user_id = ?",
            [$user],
        );
        $refusedBySyncHealthCheck = static function (callable $write): void {
            try {
                $write();
                self::fail('The sync health check accepted the value.');
            } catch (DriverException $violation) {
                self::assertSame('23514', $violation->getSQLState());
                self::assertStringContainsString('chk_party_participants_sync_health', $violation->getMessage());
            }
        };
        $refusedBySyncHealthCheck(fn (): int => $noStream($this->connection, $users[1]));

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261213050000'));

        self::assertSame(1, $noStream($this->connection, $users[1]));
        $refusedBySyncHealthCheck(fn (): int => $this->connection->executeStatement("UPDATE party_participants SET sync_health = 'stalled' WHERE user_id = ?", [$users[0]]));
        $stored = static fn (Connection $connection): array => array_map(
            static fn (string $user): mixed => $connection->fetchOne('SELECT sync_health FROM party_participants WHERE user_id = ?', [$user]),
            $users,
        );
        self::assertSame(['buffering', 'no_stream'], $stored($this->connection));

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261213040000'));

        self::assertSame(
            ['buffering', null],
            $stored($this->connection),
            'The member without a stream reads as not yet reported, and the other report stays.',
        );
        $refusedBySyncHealthCheck(fn (): int => $noStream($this->connection, $users[1]));
    }

    public function testRollingBackTheCacheSweepScheduleRemovesOnlyItsSeed(): void
    {
        // The love, play-history, download and Favorites migrations after this version cannot be reversed.
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261214123000'));
        $seeds = $this->connection->fetchAllAssociative('SELECT * FROM scheduled_jobs ORDER BY id');
        $sweep = '01a23840-8197-7059-95b0-8e961a61be72';
        // The guest expiry and party purge jobs' migrations come later, so the rollback reverses them as well.
        $later = ['01a26b47-f78b-7f57-b360-5b8b5a6a64e9', '01a26cc6-149d-7017-9a53-d08aaa81235b'];
        self::assertContains($sweep, array_column($seeds, 'id'));
        self::assertSame($later, array_intersect(array_column($seeds, 'id'), $later) |> array_values(...));

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261202174500'));

        self::assertSame(
            array_values(array_filter($seeds, static fn (array $job): bool => !in_array($job['id'], [$sweep, ...$later], true))),
            $this->connection->fetchAllAssociative('SELECT * FROM scheduled_jobs ORDER BY id'),
        );
    }

    public function testTheIndexOfFinalDiscMenuSessionsIsAddedAndDownDropsIt(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261214123000'));
        self::assertSame(
            "CREATE INDEX idx_disc_menu_sessions_created_at_id_final ON public.disc_menu_sessions USING btree (created_at, id) WHERE (status = ANY (ARRAY['failed'::text, 'closed'::text]))",
            $this->connection->fetchOne("SELECT pg_get_indexdef('idx_disc_menu_sessions_created_at_id_final'::regclass)"),
        );

        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261213060000'));
        self::assertNull($this->connection->fetchOne("SELECT to_regclass('idx_disc_menu_sessions_created_at_id_final')::text"));
        self::assertSame(
            'idx_disc_menu_sessions_created_at_id',
            $this->connection->fetchOne("SELECT to_regclass('idx_disc_menu_sessions_created_at_id')::text"),
            'The index of preparing sessions stays.',
        );
    }

    /**
     * The code hashing upgrade deletes the stored authorization and device codes, which hold the
     * codes themselves, and keeps their clients and users.
     */
    public function testCodeHashingUpgradeDeletesStoredCodesAndKeepsTheirClientsAndUsers(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261122160000'));
        [$user, $client] = [Uuid::generate()->toString(), Uuid::generate()->toString()];
        $times = ['created_at' => '2026-11-22 12:00:00+00', 'updated_at' => '2026-11-22 12:00:00+00'];
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Code hashing upgrade', 'code-hashing-upgrade@baander.app', 'hash', clock_timestamp(), clock_timestamp())",
            [$user, new PublicId()->toString()],
        );
        $this->connection->insert('oauth_clients', ['id' => $client, 'public_id' => new PublicId()->toString(), 'name' => 'Code hashing upgrade', 'redirect' => '["https://app.baander.app/callback"]', ...$times]);
        $this->connection->insert('oauth_auth_codes', [
            'id' => Uuid::generate()->toString(), 'code_id' => random_bytes(40) |> bin2hex(...), 'client_id' => $client, 'user_id' => $user,
            'redirect_uri' => 'https://app.baander.app/callback', 'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256', 'dpop_jkt' => 'NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs', 'credential_epoch' => 0,
            'expires_at' => '2026-11-22 12:01:00+00', ...$times,
        ]);
        $this->connection->insert('oauth_device_codes', [
            'id' => Uuid::generate()->toString(), 'device_code' => random_bytes(40) |> bin2hex(...), 'user_code' => 'BCDF-GHJK', 'user_id' => $user,
            'client_id' => $client, 'verification_uri' => 'https://app.baander.app/device', 'approved' => 'true', 'credential_epoch' => 0, ...$times,
        ]);

        self::assertSame(0, $this->migrate($this->factory()));

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_auth_codes'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_device_codes'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_clients WHERE id = ?', [$client]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM users WHERE id = ?', [$user]));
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

    public function testTimeZoneMigrationSetsTheDatabaseDefaultAndDownRestoresIt(): void
    {
        // Upper case and a hyphen: the statement must quote the database name.
        $database = 'Time-Zone-' . (random_bytes(6) |> bin2hex(...));
        $this->admin->executeStatement('CREATE DATABASE ' . $this->admin->quoteIdentifier($database));
        $connection = DriverManager::getConnection(['dbname' => $database] + $this->connection->getParams());
        try {
            $serverDefault = $this->defaultZone($connection);
            self::assertSame([], $this->databaseSettings($connection));

            self::assertSame(0, $this->executeTimeZoneMigration($connection, '--up'));
            self::assertSame(['TimeZone=UTC'], $this->databaseSettings($connection));
            self::assertSame('UTC', $this->defaultZone($connection), 'New sessions start in UTC.');

            self::assertSame(0, $this->executeTimeZoneMigration($connection, '--down'));
            self::assertSame([], $this->databaseSettings($connection));
            self::assertSame($serverDefault, $this->defaultZone($connection), 'The server configuration applies again.');
        } finally {
            $connection->close();
            $this->admin->executeStatement('DROP DATABASE ' . $this->admin->quoteIdentifier($database) . ' WITH (FORCE)');
        }
    }

    private function executeTimeZoneMigration(Connection $connection, string $direction): int
    {
        $factory = DependencyFactory::fromConnection(new ConfigurationArray([
            'migrations_paths' => ['DoctrineMigrations' => dirname(__DIR__, 2) . '/migrations'],
            'table_storage' => ['table_name' => 'doctrine_migration_versions'],
        ]), new ExistingConnection($connection));

        return new CommandTester(new ExecuteCommand($factory))->execute(['versions' => ['DoctrineMigrations\\Version20261103210000'], $direction => true], ['interactive' => false]);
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
        // The last field says whether the initial schema seeded the job.
        $expected = [
            ['0199bf3c-8a00-7000-8000-0a07c0de9e01', '30 3 * * *', 'App\\Auth\\Application\\Command\\OAuth\\PurgeExpiredOAuthCodesCommand', [], '03:30:00', true],
            ['0199bf3c-8a00-7000-8000-0a07c0de9e02', '0 4 * * *', 'App\\Recommendation\\Application\\Command\\GenerateRecommendationsCommand', ['mode' => 'incremental', 'automatic' => true], '04:00:00', true],
            ['0199bf3c-8a00-7000-8000-0a07c0de9e04', '*/10 * * * *', 'App\\Catalog\\Application\\Command\\RecoverAlbumMatchQueueCommand', [], null, false],
            ['0199bf3c-8a00-7000-8000-0a07c0de9e06', '45 3 * * *', 'App\\Auth\\Application\\Command\\OAuth\\PurgeRevokedPersonalAccessClientsCommand', [], '03:45:00', false],
            ['01a2221e-ed3d-7870-a5e4-1944229e886f', '* * * * *', 'App\\Catalog\\Application\\Command\\RecoverVideoMatchQueueCommand', [], null, false],
            ['01a2221e-ed3d-7870-a5e4-1944229e8870', '* * * * *', 'App\\Catalog\\Application\\Command\\RecoverIntroAnalysisCommand', [], null, false],
            ['01a22224-553b-7708-87b8-d410a61bab19', '15 4 * * *', 'App\\Catalog\\Application\\Command\\RefreshVideoMatchesCommand', [], '04:15:00', false],
            ['01a23741-0a30-7629-9501-05e981d56d95', '* * * * *', 'App\\Transcode\\Application\\Command\\ExpireStaleTranscodeSessionsCommand', [], null, false],
            ['01a23741-0a32-7784-8a82-34c2f58e393f', '0 * * * *', 'App\\Transcode\\Application\\Command\\CleanupOrphanedJobsCommand', [], null, false],
            ['01a23840-8197-7059-95b0-8e961a61be72', '30 4 * * *', 'App\\Transcode\\Application\\Command\\SweepTranscodeCacheCommand', [], '04:30:00', false],
            ['01a26b47-f78b-7f57-b360-5b8b5a6a64e9', '* * * * *', 'App\\Auth\\Application\\Command\\User\\DisableExpiredGuestAccountsCommand', [], null, false],
            ['01a26cc6-149d-7017-9a53-d08aaa81235b', '45 4 * * *', 'App\\Party\\Application\\Command\\PurgeEndedPartiesCommand', [], '04:45:00', false],
            ['01a285ac-0b7d-76db-abde-c9d9c202593f', '*/15 * * * *', 'App\\Download\\Application\\Command\\PurgeDownloadsCommand', [], null, false],
        ];
        self::assertCount(count($expected), $jobs);
        foreach ($jobs as $index => $job) {
            [$id, $expression, $command, $parameters, $time, $initial] = $expected[$index];
            self::assertSame($id, $job['id']);
            self::assertSame($expression, $job['expression']);
            self::assertSame($command, $job['command']);
            self::assertSame($parameters, json_decode($job['parameters'], true, flags: JSON_THROW_ON_ERROR));
            self::assertSame('active', $job['status']);
            self::assertSame('messenger', $job['job_type']);
            self::assertSame(0, (int) $job['run_count']);
            self::assertNull($job['last_run_at']);
            self::assertNull($job['evaluated_through']);
            self::assertSame($job['created_at'], $job['updated_at']);
            self::assertSame($job['created_at'], $job['recovery_after']);
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{21}$/D', $job['public_id']);
            $sample = new \DateTimeImmutable($job['created_at']);
            $next = new \DateTimeImmutable($job['next_run_at']);
            self::assertGreaterThan($sample, $next);
            if ($time === null) {
                $interval = match ($expression) {
                    '* * * * *' => 1,
                    '0 * * * *' => 60,
                    '*/15 * * * *' => 15,
                    default => 10,
                };
                self::assertSame(0, (int) $next->format('i') % $interval);
                self::assertSame('00.000000', $next->format('s.u'));
                self::assertLessThanOrEqual($sample->modify('+' . $interval . ' minutes'), $next);
                continue;
            }
            if ($initial) {
                // The initial schema seeds its schedules from one clock sample.
                self::assertSame($jobs[0]['created_at'], $job['created_at']);
            }
            self::assertSame($time, $next->setTimezone(new \DateTimeZone('UTC'))->format('H:i:s'));
            self::assertLessThanOrEqual($sample->modify('+1 day'), $next);
        }
        self::assertSame(count($expected), array_column($jobs, 'public_id') |> array_unique(...) |> count(...));
        self::assertSame(count($expected), array_column($jobs, 'revision') |> array_unique(...) |> count(...));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM query_change_inbox WHERE family = 'admin-jobs'"));
        self::assertSame('O', $this->connection->fetchOne("SELECT tgenabled FROM pg_trigger WHERE tgrelid = 'scheduled_jobs'::regclass AND tgname = 'query_capture_insert'"));
    }

    public function testCompletedSingletonUpgradePreservesOriginalEvidenceAsTerminalImportedBoot(): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261017170000'));
        $namespace = 'baander.app:upgrade';
        $boot = str_repeat('a', 32);
        $daemon = 'baander.app:daemon';
        $container = str_repeat('c', 64);
        $recipe = str_repeat('f', 64);
        $created = '2026-10-17 10:20:30.123456+00';
        $intended = '2026-10-17 10:21:30.234567+00';
        $completed = '2026-10-17 10:22:30.345678+00';
        $this->connection->executeStatement('INSERT INTO worker_deployment_creations (namespace,boot_id,daemon_id,recipe_hash,created_at) VALUES (?,?,?,?,?)', [$namespace, $boot, $daemon, $recipe, $created]);
        $this->connection->executeStatement('INSERT INTO worker_deployment_containers (namespace,boot_id,daemon_id,container_id,created_at,start_claimed_at) VALUES (?,?,?,?,?,?)', [$namespace, $boot, $daemon, $container, $created, $created]);
        $this->connection->executeStatement('INSERT INTO worker_deployment_retirements (namespace,boot_id,daemon_id,container_id,intended_at,completed_at) VALUES (?,?,?,?,?,?)', [$namespace, $boot, $daemon, $container, $intended, $completed]);
        $this->connection->executeStatement("INSERT INTO worker_deployment_leases (namespace,owner_boot_id,epoch,state,expires_at) VALUES (?,?,3,'available',?)", [$namespace, $boot, $completed]);
        $before = [];
        foreach (['creations', 'containers', 'retirements', 'leases'] as $table) {
            $before[$table] = $this->connection->fetchAssociative('SELECT * FROM worker_deployment_' . $table);
        }
        self::assertSame(0, $this->migrate($this->factory()));
        foreach (['creations', 'containers', 'retirements'] as $table) {
            $row = $this->connection->fetchAssociative("SELECT * FROM worker_deployment_" . $table . " WHERE unit = 'control'");
            self::assertIsArray($row);
            foreach ($before[$table] as $column => $value) {
                self::assertSame($value, $row[$column], $table . '.' . $column);
            }
        }
        self::assertSame($before['leases'], $this->connection->fetchAssociative('SELECT * FROM worker_deployment_leases'));
        $inventory = new DoctrineDeploymentInventory($this->connection);
        $snapshot = $inventory->findBoot($namespace, $boot);
        self::assertNotNull($snapshot);
        self::assertTrue($snapshot->importedSingleton);
        self::assertTrue($snapshot->retired);
        self::assertTrue($snapshot->retirementRequested);
        self::assertNull($snapshot->manifestHash);
        self::assertSame($recipe, $snapshot->control->recipeHash);
        self::assertTrue($snapshot->control->retirement?->completed);
        self::assertTrue($snapshot->execution->cancelled);
        self::assertFalse($snapshot->execution->createClaimed);
        self::assertNull($snapshot->execution->binding);
        self::assertNull($snapshot->execution->recipeHash);
        self::assertNull(new DoctrineDeploymentLease($this->connection)->acquire($namespace, $boot, 60));
        self::assertNotNull($snapshot->control->binding);
        self::assertFalse($inventory->claimStart($snapshot->control->binding));
        self::assertSame(0, $this->migrate($this->factory()));
    }

    #[DataProvider('unresolvedSingletons')]
    public function testSingletonUpgradeRejectsUnresolvedOrInconsistentEvidenceWithoutMutation(string $kind): void
    {
        self::assertSame(0, $this->migrate($this->factory(), 'DoctrineMigrations\\Version20261017170000'));
        $namespace = 'baander.app:blocked-upgrade';
        $boot = str_repeat('a', 32);
        if ($kind === 'active lease') {
            $this->connection->executeStatement("INSERT INTO worker_deployment_leases (namespace,owner_boot_id,epoch,state,expires_at) VALUES (?,?,1,'active',clock_timestamp())", [$namespace, $boot]);
        } else {
            if ($kind !== 'completed binding without recipe') {
                $this->connection->executeStatement('INSERT INTO worker_deployment_creations (namespace,boot_id,daemon_id,recipe_hash) VALUES (?,?,?,?)', [$namespace, $boot, 'baander.app:daemon', str_repeat('f', 64)]);
            }
            if ($kind !== 'uncertain unbound create') {
                $this->connection->executeStatement('INSERT INTO worker_deployment_containers (namespace,boot_id,daemon_id,container_id) VALUES (?,?,?,?)', [$namespace, $boot, 'baander.app:daemon', str_repeat('c', 64)]);
            }
            if ($kind === 'completed binding without recipe') {
                $this->connection->executeStatement('INSERT INTO worker_deployment_retirements (namespace,boot_id,daemon_id,container_id,completed_at) VALUES (?,?,?,?,clock_timestamp())', [$namespace, $boot, 'baander.app:daemon', str_repeat('c', 64)]);
            }
        }
        $snapshot = function (): array {
            $rows = [];
            foreach (['worker_deployment_creations', 'worker_deployment_containers', 'worker_deployment_retirements', 'worker_deployment_leases', 'scheduled_jobs', 'doctrine_migration_versions'] as $table) {
                $rows[$table] = $this->connection->fetchAllAssociative('SELECT * FROM ' . $table);
            }
            return $rows;
        };
        $before = $snapshot();
        $catalog = $this->catalog('public');
        $failure = $this->refused($this->factory());
        self::assertStringContainsString('Unresolved or inconsistent singleton deployments', $failure);
        self::assertStringContainsString($namespace . '/' . $boot, $failure);
        self::assertSame($before, $snapshot());
        self::assertSame($catalog, $this->catalog('public'));
        self::assertNull($this->connection->fetchOne("SELECT to_regclass('worker_deployment_boots')::text"));
    }

    /** @return iterable<string,array{string}> */
    public static function unresolvedSingletons(): iterable
    {
        foreach (['active lease', 'uncertain unbound create', 'binding without removal proof', 'completed binding without recipe'] as $kind) {
            yield $kind => [$kind];
        }
    }

    private function assertIdentitiesAllocate(): void
    {
        self::assertSame(['d', 'd'], $this->connection->fetchFirstColumn("SELECT attidentity FROM pg_attribute WHERE attrelid IN ('domain_event_outbox'::regclass, 'domain_event_outbox_delivery'::regclass) AND attname = 'id' ORDER BY attrelid"));
        foreach (range(1, 2) as $expected) {
            self::assertSame($expected, (int) $this->connection->fetchOne("INSERT INTO domain_event_outbox (event_class, event_name, payload, created_at) VALUES ('Probe', 'probe', '{}', now()) RETURNING id"));
            self::assertSame($expected, (int) $this->connection->fetchOne("INSERT INTO domain_event_outbox_delivery (channel, notification_id, payload) VALUES ('email', ?, '{}') RETURNING id", ['baander.app:' . $expected]));
        }
    }

    private function factory(bool $future = false): DependencyFactory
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

        return DependencyFactory::fromConnection(new ConfigurationArray($configuration), new ExistingConnection($this->connection));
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
