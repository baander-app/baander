<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261212200000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The guest account migration lets an account be without an address or a password, adds the
 * guest columns, the setup token table and the expiry job, and its reversal restores the
 * former schema exactly, as long as every account still has an address and a password.
 */
final class GuestAccountMigrationTest extends TestCase
{
    private const string MIGRATION = 'Version20261212200000';
    private const string EXPIRY_JOB_ID = '01a26b47-f78b-7f57-b360-5b8b5a6a64e9';

    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'guest_account_migration_' . bin2hex(random_bytes(8));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement("SET TIME ZONE 'UTC'");
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testTheReversalRestoresTheFormerSchema(): void
    {
        $this->migrateToTheFormerRelease();
        $former = $this->snapshot();
        self::assertSame('NO', $former['users']['email'][0]);
        self::assertArrayNotHasKey('guest', $former['users']);

        $this->apply($this->upMigration());
        $migrated = $this->snapshot();
        self::assertSame('YES', $migrated['users']['email'][0]);
        self::assertSame('YES', $migrated['users']['password'][0]);
        self::assertSame(['NO', 'boolean', 'false'], $migrated['users']['guest']);
        self::assertSame(['YES', 'timestamp with time zone', null], $migrated['users']['guest_expires_at']);
        self::assertTrue($migrated['setupTokens']);
        self::assertSame(1, $migrated['expiryJobs']);
        foreach ($migrated['triggers'] as $definition) {
            self::assertStringContainsString(',guest,guest_expires_at}', $definition);
        }

        $this->apply($this->downMigration());

        self::assertSame($former, $this->snapshot());
    }

    public function testTheReversalIsRefusedWhileAnAccountHasNoAddress(): void
    {
        $this->migrateToTheFormerRelease();
        $this->apply($this->upMigration());
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, guest, created_at, updated_at) VALUES (?, ?, 'Guest', NULL, NULL, true, now(), now())",
            [new Uuid()->toString(), new PublicId()->toString()],
        );

        try {
            $this->downMigration();
            self::fail('The reversal ran while an account had no address.');
        } catch (AbortMigration $refused) {
            self::assertStringContainsString('no email address or no password', $refused->getMessage());
        }
        self::assertTrue($this->snapshot()['setupTokens'], 'Nothing was reversed.');
    }

    private function migrateToTheFormerRelease(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/migrations/Version*.php') ?: [];
        $files = array_values(array_filter($files, self::precedesTheMigration(...)));
        sort($files, SORT_STRING);
        self::assertNotSame([], $files);
        $this->connection->transactional(function () use ($files): void {
            foreach ($files as $file) {
                require_once $file;
                $class = 'DoctrineMigrations\\' . basename($file, '.php');
                $migration = new $class($this->connection, new NullLogger());
                self::assertInstanceOf(AbstractMigration::class, $migration);
                $migration->up(new Schema());
                $this->execute($migration);
            }
        });
    }

    private static function precedesTheMigration(string $file): bool
    {
        return strcmp(basename($file, '.php'), self::MIGRATION) < 0;
    }

    private function upMigration(): AbstractMigration
    {
        $migration = $this->migration();
        $migration->up(new Schema());

        return $migration;
    }

    private function downMigration(): AbstractMigration
    {
        $migration = $this->migration();
        $migration->down(new Schema());

        return $migration;
    }

    private function migration(): Version20261212200000
    {
        require_once dirname(__DIR__, 2) . '/migrations/' . self::MIGRATION . '.php';

        return new Version20261212200000($this->connection, new NullLogger());
    }

    /** Runs a planned migration's statements in one transaction, as Doctrine Migrations does. */
    private function apply(AbstractMigration $migration): void
    {
        $this->connection->transactional(fn () => $this->execute($migration));
    }

    /** Runs the planned statements; extensions are provisioned in the public schema, as FinalSchemaBootstrap expects. */
    private function execute(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            if (preg_match('/\ACREATE EXTENSION\b/i', $query->getStatement() |> ltrim(...)) === 1) {
                continue;
            }
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    /**
     * The parts of the schema the migration changes: the users columns, the users capture
     * triggers, the setup token table and the expiry job.
     *
     * @return array{users: array<string, array{string, string, string|null}>, triggers: array<string, string>, setupTokens: bool, expiryJobs: int}
     */
    private function snapshot(): array
    {
        $columns = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT column_name, is_nullable, data_type, column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY column_name',
            ['users'],
        ) as $column) {
            $columns[$column['column_name']] = [$column['is_nullable'], $column['data_type'], $column['column_default']];
        }

        return [
            'users' => $columns,
            'triggers' => $this->connection->fetchAllKeyValue(
                "SELECT tgname, pg_get_triggerdef(oid) FROM pg_trigger WHERE tgrelid = 'users'::regclass AND tgname LIKE 'query_capture_%' ORDER BY tgname",
            ),
            'setupTokens' => $this->connection->fetchOne("SELECT to_regclass('guest_setup_tokens') IS NOT NULL") === true,
            'expiryJobs' => (int) $this->connection->fetchOne('SELECT count(*) FROM scheduled_jobs WHERE id = ?', [self::EXPIRY_JOB_ID]),
        ];
    }
}
