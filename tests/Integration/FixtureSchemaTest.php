<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\FinalSchemaBootstrap;
use App\Tests\Support\FixtureSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FixtureSchemaTest extends TestCase
{
    private const string USER = "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (gen_random_uuid(), ?, 'Fixture', ?, 'hash', clock_timestamp(), clock_timestamp())";

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
    }

    public function testAUsedSchemaEqualsANewBuildAsOftenAsItIsTaken(): void
    {
        $names = [];
        for ($round = 0; $round < 40; ++$round) {
            $names[] = $name = FixtureSchema::take('fixture_schema');
            $connection = $this->on($name);
            $this->use($connection);
            self::assertGreaterThan(2, $connection->fetchOne('SELECT last_value FROM query_change_inbox_id_seq'));
            $connection->close();
        }
        $name = FixtureSchema::take('fixture_schema');
        $different = array_unique([...$names, $name]) |> count(...);
        self::assertLessThanOrEqual(2, $different, 'One autovacuum in between may lead to another schema, the helper itself may not.');

        $built = 'fixture_schema_built_' . bin2hex(random_bytes(8));
        $other = $this->connect();
        $other->executeStatement('CREATE SCHEMA ' . $built);
        try {
            $other->executeStatement('SET search_path TO ' . $built . ', public');
            FinalSchemaBootstrap::bootstrap($other);

            self::assertSame(self::contents($other, $built), self::contents($other, $name));
        } finally {
            $other->executeStatement('DROP SCHEMA ' . $built . ' CASCADE');
        }
    }

    public function testTheSeededJobsAreAsFreshAsAfterABuild(): void
    {
        $before = $this->on(FixtureSchema::take('fixture_schema'))->fetchOne('SELECT clock_timestamp()');
        $after = $this->on(FixtureSchema::take('fixture_schema'));

        self::assertSame([18, 0], $after->fetchNumeric('SELECT count(*), count(*) FILTER (WHERE created_at < ?) FROM scheduled_jobs', [$before]));
    }

    /** @return iterable<string, array{string}> */
    public static function changes(): iterable
    {
        yield 'a trigger' => ['CREATE TRIGGER fixture BEFORE UPDATE ON users FOR EACH ROW EXECUTE FUNCTION suppress_redundant_updates_trigger()'];
        yield 'triggers switched off' => ['ALTER TABLE users DISABLE TRIGGER USER'];
        yield 'a column' => ['ALTER TABLE users ADD fixture integer'];
        yield 'the default of a column' => ["ALTER TABLE users ALTER name SET DEFAULT 'fixture'"];
        yield 'a constraint' => ["ALTER TABLE users ADD CONSTRAINT fixture CHECK (name <> 'fixture')"];
        yield 'an index' => ['CREATE INDEX fixture ON users (name)'];
        yield 'a dropped table' => ['DROP TABLE worker_deployment_leases CASCADE'];
        yield 'a function' => ['CREATE FUNCTION fixture() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$'];
        yield 'a replaced function' => ['CREATE OR REPLACE FUNCTION query_live_libraries(route text, row_data jsonb) RETURNS TABLE(scope_id text) LANGUAGE sql STABLE AS $$ SELECT NULL::text $$'];
        yield 'a privilege' => ['GRANT SELECT ON users TO PUBLIC'];
        yield 'the statistics of a table' => ['ANALYZE scheduled_jobs'];
        yield 'more rows than ten pages hold' => ["INSERT INTO failed_messages (body, headers, queue_name, created_at, available_at) SELECT repeat('x', 1000), '{}', 'fixture', now(), now() FROM generate_series(1, 100)"];
    }

    #[DataProvider('changes')]
    public function testASchemaThatATestChangedOtherwiseIsNotUsedAgain(string $change): void
    {
        $name = FixtureSchema::take('fixture_schema');
        $this->on($name)->executeStatement($change);

        self::assertNotSame($name, FixtureSchema::take('fixture_schema'));
        self::assertFalse($this->connect()->fetchOne('SELECT EXISTS (SELECT FROM pg_namespace WHERE nspname = ?)', [$name]));
    }

    public function testASchemaThatAnotherSessionStillWritesToIsNotUsedAgain(): void
    {
        $name = FixtureSchema::take('fixture_schema');
        $late = $this->on($name);
        $late->beginTransaction();
        $late->executeStatement(self::USER, ['late', 'late@baander.app']);

        $next = FixtureSchema::take('fixture_schema');
        $late->commit();

        self::assertNotSame($name, $next);
        self::assertSame(0, $this->on($next)->fetchOne('SELECT count(*) FROM users'));
    }

    /** Leaves rows that refer to each other, what their triggers recorded, and seeds that are gone or changed. */
    private function use(Connection $connection): void
    {
        $connection->executeStatement(self::USER, ['fixture', 'fixture@baander.app']);
        $connection->executeStatement("INSERT INTO videos (id, public_id, path, hash, created_at, updated_at) VALUES (gen_random_uuid(), 'fixture', '/fixture/video.mp4', 'fixture', now(), now())");
        $connection->executeStatement(<<<'SQL'
            INSERT INTO transcode_jobs (id, public_id, video_id, owner_user_id, request_id, quality_tier_name, created_at, updated_at)
            SELECT gen_random_uuid(), 'fixture', videos.id, users.id, 'fixture', '1080p', now(), now() FROM videos, users
            SQL);
        $connection->executeStatement("INSERT INTO failed_messages (body, headers, queue_name, created_at, available_at) VALUES ('{}', '{}', 'fixture', now(), now())");
        $connection->executeStatement("SELECT setval('domain_event_outbox_id_seq', 500, false)");
        $connection->executeStatement('DELETE FROM scheduled_jobs WHERE id = (SELECT min(id::text)::uuid FROM scheduled_jobs)');
        $connection->executeStatement("UPDATE scheduled_jobs SET name = name || ' changed'");
    }

    /** @return array<string, mixed> every table's rows without what differs from build to build, and every sequence */
    private static function contents(Connection $connection, string $schema): array
    {
        $contents = [];
        foreach ($connection->fetchFirstColumn("SELECT relname FROM pg_class WHERE relnamespace = CAST(? AS regnamespace) AND relkind = 'S' ORDER BY relname", [$schema]) as $sequence) {
            $contents[$sequence] = $connection->fetchNumeric(sprintf('SELECT last_value, is_called FROM %s.%s', $schema, $sequence));
        }
        foreach ($connection->fetchFirstColumn("SELECT relname FROM pg_class WHERE relnamespace = CAST(? AS regnamespace) AND relkind = 'r' ORDER BY relname", [$schema]) as $table) {
            $contents[$table] = $connection->fetchFirstColumn(sprintf(
                "SELECT CAST(to_jsonb(entry) - '{public_id,revision,created_at,updated_at,next_run_at,recovery_after,transaction_id}'::text[] AS text) AS content FROM %s.%s AS entry ORDER BY content",
                $schema,
                $connection->quoteIdentifier($table),
            ));
        }

        return $contents;
    }

    private function on(string $schema): Connection
    {
        $connection = $this->connect();
        $connection->executeStatement('SET search_path TO ' . $schema . ', public');

        return $connection;
    }

    private function connect(): Connection
    {
        return $this->connections[] = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('OUTBOX_TEST_DATABASE_URL')));
    }
}
