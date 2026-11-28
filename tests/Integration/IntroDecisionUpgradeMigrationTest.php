<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\Infrastructure\Doctrine\Repository\LibraryRepository;
use App\Shared\Domain\Model\PublicId;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Symfony\Component\Clock\NativeClock;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class IntroDecisionUpgradeMigrationTest extends TestCase
{
    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires disposable PostgreSQL with the application extensions.');
        }
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'intro_upgrade_' . bin2hex(random_bytes(8));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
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

    public function testUpgradeFromPrecedingMigrationPreservesLibrariesAndStartsNoAnalysis(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/migrations/Version*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            if (basename($file, '.php') < 'Version20261128170000') {
                $this->migrate($file);
            }
        }
        self::assertFalse($this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'libraries' AND column_name = 'intro_analysis_enabled')"));
        $id = Uuid::v7()->toString();
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at)
            VALUES (:id, :public, 'Existing television', 'existing-television', '/media/television', 'tv_show', clock_timestamp(), clock_timestamp())
            SQL, ['id' => $id, 'public' => (new PublicId())->toString()]);
        $before = $this->connection->fetchAssociative('SELECT * FROM libraries WHERE id = ?', [$id]);
        self::assertNotFalse($before);
        foreach ($files as $file) {
            if (basename($file, '.php') >= 'Version20261128170000') {
                $this->migrate($file);
            }
        }
        $after = $this->connection->fetchAssociative('SELECT * FROM libraries WHERE id = ?', [$id]);
        self::assertNotFalse($after);
        self::assertSame([...$before, 'intro_analysis_enabled' => false], $after);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_decisions'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_runs'));
        self::assertSame('CASCADE', $this->connection->fetchOne(<<<'SQL'
            SELECT delete_rule FROM information_schema.referential_constraints
            WHERE constraint_schema = current_schema() AND constraint_name = 'fk_catalog_intro_decisions_link_id'
            SQL));
        $configuration = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        $configuration->enableNativeLazyObjects(true);
        $manager = new EntityManager($this->connection, $configuration);
        $repository = new LibraryRepository($manager, new NativeClock());
        $library = $repository->findByUuid(Uuid::fromString($id));
        self::assertNotNull($library);
        self::assertFalse($library->isIntroAnalysisEnabled());
        $library->setIntroAnalysisEnabled(true);
        $repository->save($library);
        $manager->clear();
        self::assertTrue($repository->findByUuid(Uuid::fromString($id))?->isIntroAnalysisEnabled());

    }

    private function migrate(string $file): void
    {
        require_once $file;
        $class = 'DoctrineMigrations\\' . basename($file, '.php');
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);
        $migration->up(new Schema());
        $this->connection->transactional(function () use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $sql = $query->getStatement() |> ltrim(...);
                if (preg_match('/\ACREATE EXTENSION\b/i', $sql) === 1) {
                    continue;
                }
                $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        });
    }
}
