<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\UserPreference\Domain\Model\EqDeviceProfile;
use App\UserPreference\Infrastructure\Doctrine\Repository\EqDeviceProfileDoctrineRepository;
use App\UserPreference\Infrastructure\EqDeviceProfileAdapter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\TestCase;
use App\UserPreference\Infrastructure\Doctrine\Entity\EqProfileRecoveryEntity;

final class EqDeviceProfileWriteTest extends TestCase
{
    private Connection $connection;
    private EntityManager $manager;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Requires disposable migrated PostgreSQL.');
        }
        $this->schema = 'eq_profile_write_' . bin2hex(random_bytes(8));
        $this->manager = self::manager($this->schema, true);
        $this->connection = $this->manager->getConnection();
    }

    public static function manager(string $schema, bool $create = false): EntityManager
    {
        CustomTypesRegistrar::register();
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            throw new \LogicException('A disposable database is required.');
        }
        $connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        if ($create) {
            $connection->executeStatement('CREATE SCHEMA ' . $schema);
            foreach (['eq_device_profiles', 'eq_profile_recoveries'] as $table) {
                $connection->executeStatement("CREATE TABLE {$schema}.{$table} (LIKE public.{$table} INCLUDING ALL)");
            }
        }
        $connection->executeStatement('SET search_path TO ' . $schema);
        $configuration = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/UserPreference/Infrastructure/Doctrine/Entity'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        $configuration->enableNativeLazyObjects(true);

        return new EntityManager($connection, $configuration);
    }

    public static function adapter(EntityManager $manager): EqDeviceProfileAdapter
    {
        $transaction = new class ($manager) implements TransactionPortInterface {
            public function __construct(private EntityManager $manager) {}

            public function run(callable $operation): mixed
            {
                try {
                    return $this->manager->getConnection()->transactional(static fn(): mixed => $operation());
                } catch (\Throwable $error) {
                    $this->manager->clear();
                    throw $error;
                }
            }
        };

        return new EqDeviceProfileAdapter(new EqDeviceProfileDoctrineRepository($manager), $transaction);
    }

    public function testOverlappingWritesWaitAndPreserveTheFirstPayloadDuringMetadataUpdate(): void
    {
        $userId = Uuid::generate();
        $adapter = self::adapter($this->manager);
        $created = $adapter->createProfile($userId, 'Original', 'custom', 'ambiguous-token', ['legacy' => 7]);
        $profileId = PublicId::fromString($created['publicId']);
        $this->connection->beginTransaction();
        $first = $adapter->updateProfile($userId, $profileId, null, null, null, ['legacy' => 9], null, 1);
        $marker = tempnam(sys_get_temp_dir(), 'eq-contender-');
        self::assertIsString($marker);
        $output = tmpfile();
        self::assertIsResource($output);
        $code = <<<'CHILD'
            require $argv[1];
            $manager = \App\Tests\Integration\EqDeviceProfileWriteTest::manager($argv[2]);
            $manager->getConnection()->executeStatement("SET statement_timeout TO '10s'");
            $adapter = \App\Tests\Integration\EqDeviceProfileWriteTest::adapter($manager);
            $user = \App\Shared\Domain\Model\Uuid::fromString($argv[4]);
            $id = \App\Shared\Domain\Model\PublicId::fromString($argv[5]);
            $adapter->getProfile($user, $id);
            file_put_contents($argv[3], (string) $manager->getConnection()->fetchOne('SELECT pg_backend_pid()'));
            echo json_encode($adapter->updateProfile($user, $id, 'Second', null, null, null, null, 1), JSON_THROW_ON_ERROR);
            CHILD;
        $process = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2) . '/vendor/autoload.php', $this->schema, $marker, $userId->toString(), $profileId->toString()], [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output], $pipes);
        self::assertIsResource($process);
        try {
            $waiting = false;
            $deadline = microtime(true) + 5;
            do {
                $pid = (int) file_get_contents($marker);
                $waiting = $pid > 0 && $this->connection->fetchOne("SELECT wait_event_type = 'Lock' FROM pg_stat_activity WHERE pid = ?", [$pid]);
                if ($waiting) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertTrue((bool) $waiting, 'The second writer must wait for the first commit.');
            $this->connection->commit();
            self::assertSame(0, proc_close($process));
            $process = null;
            rewind($output);
            $second = json_decode(stream_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $first['version']);
            self::assertSame(3, $second['version']);
            self::assertTrue($second['superseded']);
            self::assertSame(['legacy' => 9], $second['payload']);
            $stored = $adapter->getProfile($userId, $profileId);
            self::assertSame($second['updatedAt'], $stored['updatedAt']);
            self::assertSame('Second', $stored['name']);
            self::assertSame('ambiguous-token', $stored['deviceId']);
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            fclose($output);
            unlink($marker);
        }
    }

    public function testReturnedInstantsMatchStorageWithAnotherDefaultTimezone(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Auckland');
        try {
            $user = Uuid::generate();
            $adapter = self::adapter($this->manager);
            $created = $adapter->createProfile($user, 'Timezone', 'custom', null, []);
            $this->manager->clear();
            $stored = $adapter->getProfile($user, PublicId::fromString($created['publicId']));
            self::assertSame($created['createdAt'], $stored['createdAt']);
            self::assertSame($created['updatedAt'], $stored['updatedAt']);
            self::assertStringEndsWith('+00:00', $created['updatedAt']);
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testMigratedReceiptMatchesMappedFieldsAndKeepsItsOwnerConstraint(): void
    {
        $columns = $this->connection->fetchAllKeyValue("SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'eq_profile_recoveries'");
        self::assertSame('uuid', $columns['id']);
        self::assertSame('uuid', $columns['user_id']);
        self::assertSame('uuid', $columns['recovery_key']);
        self::assertSame('jsonb', $columns['response']);
        self::assertSame('timestamp with time zone', $columns['created_at']);
        $metadata = $this->manager->getClassMetadata(EqProfileRecoveryEntity::class);
        $mapped = $metadata->getColumnNames();
        $actual = array_keys($columns);
        sort($mapped);
        sort($actual);
        self::assertSame($mapped, $actual);
        $constraints = $this->connection->fetchAllKeyValue("SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'public.eq_profile_recoveries'::regclass");
        self::assertStringContainsString('UNIQUE (user_id, recovery_key)', $constraints['uniq_eq_profile_recoveries_user_id_recovery_key']);
        self::assertStringContainsString('REFERENCES public.users(id) ON DELETE CASCADE', $constraints['fk_eq_profile_recoveries_user_id']);
    }

    public function testRecoveryAndProfileRollBackTogether(): void
    {
        $adapter = self::adapter($this->manager);
        $user = Uuid::generate();
        $key = Uuid::generate();
        $this->connection->beginTransaction();
        $adapter->createProfile($user, 'Recovered', 'custom', null, [], recoveryKey: $key);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM eq_profile_recoveries'));
        $this->connection->rollBack();
        $this->manager->clear();
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM eq_profile_recoveries'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM eq_device_profiles'));
        $saved = $adapter->createProfile($user, 'Recovered', 'custom', null, [], recoveryKey: $key);
        self::assertEquals($saved, $adapter->createProfile($user, 'Recovered', 'custom', null, [], recoveryKey: $key));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->manager->clear();
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }
}
