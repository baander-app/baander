<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\DeploymentJournalLimits;
use App\Shared\Infrastructure\Worker\DeploymentJournalTransaction;
use App\Shared\Infrastructure\Worker\DeploymentNamespaceLock;
use App\Shared\Infrastructure\Worker\DeploymentTimeBudget;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentInventory;
use App\Shared\Infrastructure\Worker\LeaseAgentProcess;
use App\Shared\Infrastructure\Worker\LeaseAuthority;
use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use App\Tests\Support\DeploymentJournalFixture;
use App\Tests\Support\FixtureSchema;
use App\Tests\Support\LockOrder\RecordedConnection;
use App\Tests\Unit\Shared\Infrastructure\Worker\DeploymentPairManifestTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The deployment journal on a busy database: a command that runs once waits and tries again, and a
 * lease check gives up in time for the next one.
 */
final class WorkerDeploymentJournalTest extends TestCase
{
    private const string NAMESPACE = 'baander.app:workers';
    private const string BOOT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    /** Beyond the 250 ms for which a lease check waits for a lock. */
    private const int HOLD_MICROSECONDS = 600_000;
    /** Only a child that hangs reaches it. */
    private const int LONGEST_SECONDS = 60;

    private Connection $busy;
    private JournalRollBackConnection $writer;
    private string $url;
    private string $schema;
    /** @var list<resource> */
    private array $streams = [];
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->url = $url;
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $this->busy = RecordedConnection::open($params);
        $writer = RecordedConnection::open(['wrapperClass' => JournalRollBackConnection::class] + $params);
        self::assertInstanceOf(JournalRollBackConnection::class, $writer);
        $this->writer = $writer;
        $this->schema = FixtureSchema::take('deployment_journal_test');
        foreach ([$this->busy, $this->writer] as $connection) {
            $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        }
    }

    protected function tearDown(): void
    {
        foreach ([$this->busy ?? null, $this->writer ?? null] as $connection) {
            while ($connection?->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection?->close();
        }
        array_map(fclose(...), $this->streams);
        array_map(unlink(...), $this->files);
    }

    /** @return iterable<string,array{string}> */
    public static function limits(): iterable
    {
        yield 'a lock that another session holds' => ['55P03'];
        yield 'a statement that takes too long' => ['57014'];
    }

    #[DataProvider('limits')]
    public function testAnOperationThatALimitCancelledIsTriedAgainAndTakesEffectOnce(string $state): void
    {
        $this->reserve();
        $this->obstruct($state);
        $this->writer->afterRollBack = fn () => $this->clear($state);
        $inventory = new DoctrineDeploymentInventory($this->writer, new DeploymentJournalLimits(attempts: 3));

        self::assertTrue($inventory->claimCreate(self::NAMESPACE, self::BOOT, DeploymentUnit::Control));
        self::assertGreaterThan(0, $this->writer->rollBacks, 'The first try was cancelled.');
        self::assertFalse($inventory->claimCreate(self::NAMESPACE, self::BOOT, DeploymentUnit::Control), 'The permission was granted once.');
        self::assertSame(1, $this->claims());
    }

    #[DataProvider('limits')]
    public function testAnOperationEndsWithItsLastAttemptAndChangesNothing(string $state): void
    {
        $this->reserve();
        $this->obstruct($state);
        $inventory = new DoctrineDeploymentInventory($this->writer, new DeploymentJournalLimits(attempts: 2));
        try {
            $inventory->claimCreate(self::NAMESPACE, self::BOOT, DeploymentUnit::Control);
            self::fail('An operation passed a limit without an error.');
        } catch (DriverException $error) {
            self::assertSame($state, $error->getSQLState());
        }
        self::assertSame(2, $this->writer->rollBacks);
        self::assertFalse($this->writer->isConnected(), 'A failed operation discards its connection.');
        $this->clear($state);
        self::assertSame(0, $this->claims());
    }

    /** The pooler's queue or a restart of PostgreSQL ends a session before its first statement. */
    public function testAnOperationThatNeverBeganIsTriedAgainOnANewConnection(): void
    {
        $parameters = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($this->url);
        $database = 'deployment_journal_start_' . bin2hex(random_bytes(6));
        $this->busy->executeStatement('CREATE DATABASE ' . $database);
        $connection = null;
        try {
            $this->busy->executeStatement('ALTER DATABASE ' . $database . ' ALLOW_CONNECTIONS false');
            $connection = RecordedConnection::open(['wrapperClass' => JournalRollBackConnection::class, 'dbname' => $database] + $parameters);
            self::assertInstanceOf(JournalRollBackConnection::class, $connection);
            $closed = 0;
            $connection->afterClose = function () use (&$closed, $database): void {
                if (++$closed === 2) {
                    $this->busy->executeStatement('ALTER DATABASE ' . $database . ' ALLOW_CONNECTIONS true');
                }
            };
            $runs = 0;
            $operation = static function () use ($connection, &$runs): string {
                ++$runs;

                return (string) $connection->fetchOne('SELECT current_database()');
            };
            try {
                new DeploymentJournalTransaction($connection, new DeploymentJournalLimits())->run($operation);
                self::fail('A lease check leaves the repetition to the next one.');
            } catch (DriverException) {
                self::assertSame([1, 0], [$closed, $runs]);
            }
            self::assertSame($database, new DeploymentJournalTransaction($connection, DeploymentJournalLimits::acquisition())->run($operation));
            self::assertSame([2, 1], [$closed, $runs]);
        } finally {
            $connection?->close();
            $this->busy->executeStatement('DROP DATABASE ' . $database . ' WITH (FORCE)');
        }
    }

    public function testAnAcquisitionDoesNotRepeatWhatTheServerRefuses(): void
    {
        $parameters = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($this->url);
        $connection = RecordedConnection::open(['wrapperClass' => JournalRollBackConnection::class, 'dbname' => 'deployment_journal_unknown'] + $parameters);
        self::assertInstanceOf(JournalRollBackConnection::class, $connection);
        $closed = 0;
        $connection->afterClose = static function () use (&$closed): void {
            ++$closed;
        };
        try {
            new DeploymentJournalTransaction($connection, DeploymentJournalLimits::acquisition())->run(static fn (): string => 'The operation ran without a database.');
            self::fail('A database that does not exist answered.');
        } catch (DriverException $error) {
            self::assertStringContainsString('does not exist', $error->getMessage());
        }
        self::assertSame(1, $closed, 'One attempt, one connection.');
    }

    /** A wrong password or name in the configuration looks like a busy database otherwise. */
    public function testTheOperatorNamesARefusalOfTheDatabaseWithoutItsText(): void
    {
        $url = preg_replace('~^([^/]+//[^/]+/)[^?]*~', '${1}deployment_journal_unknown', $this->url);
        self::assertIsString($url);
        [$operator, $stdout, $stderr] = $this->operator($url);
        $this->finishOperator($operator);
        self::assertSame(1, $operator->exitCode());
        $diagnostic = json_decode(self::contents($stderr), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame(['worker_operator_unconfirmed', 'database'], [$diagnostic['event'], $diagnostic['databaseRefusal']]);
        self::assertStringNotContainsString('deployment_journal_unknown', self::contents($stdout) . self::contents($stderr));
    }

    public function testAnAcquisitionStopsTryingWhenItsTimeIsOver(): void
    {
        $now = 0.0;
        $budget = new DeploymentTimeBudget(13.0, static function () use (&$now): float {
            return $now;
        });
        $this->holdNamespace();
        $this->writer->afterRollBack = static function () use (&$now): void {
            $now += 6.5;
        };
        $limits = DeploymentJournalLimits::acquisition($budget);
        $runs = 0;
        try {
            new DeploymentJournalTransaction($this->writer, $limits)->run(function () use (&$runs): void {
                ++$runs;
                $this->writer->executeStatement("SELECT set_config('lock_timeout', '50ms', true)");
                DeploymentNamespaceLock::acquire($this->writer, self::NAMESPACE);
            });
            self::fail('The lock is held for the whole test.');
        } catch (DriverException $error) {
            self::assertSame('55P03', $error->getSQLState());
        }
        self::assertSame(2, $runs);
    }

    public function testAnOperatorCommandGetsMoreTimeThanALeaseCheckAndNeverMoreThanItHasLeft(): void
    {
        $now = 100.0;
        $budget = new DeploymentTimeBudget(20.0, static function () use (&$now): float {
            return $now;
        });
        self::assertSame(['1s', '250ms', '0'], $this->settings(new DeploymentJournalLimits()));
        $operator = DeploymentJournalLimits::operator($budget);
        self::assertSame(['10s', '5s', '15s'], $this->settings($operator));
        $now = 116.0;
        self::assertSame(['10s', '5s', '4s'], $this->settings($operator));
        $now = 120.0;
        try {
            $this->settings($operator);
            self::fail('An operation started after the command had used its time.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('has used its time', $error->getMessage());
        }
    }

    public function testAnOperatorCommandAnswersAfterAWaitThatALeaseCheckWouldNotSurvive(): void
    {
        $application = 'journal-operator-' . bin2hex(random_bytes(6));
        $this->busy->beginTransaction();
        $this->busy->executeStatement('LOCK TABLE worker_deployment_boots IN ACCESS EXCLUSIVE MODE');
        [$operator, $stdout, $stderr] = $this->operator($this->named($application));
        $this->holdUntilWaitedFor($application);
        $this->busy->rollBack();
        $this->finishOperator($operator);

        self::assertSame(0, $operator->exitCode(), self::contents($stdout) . self::contents($stderr));
        $reply = json_decode(self::contents($stdout), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['unregistered', 'none'], [$reply['result']['retirement'], $reply['result']['reservation']]);
    }

    public function testTheAcquisitionOfABootWaitsWhereItsRenewalGivesUp(): void
    {
        DeploymentJournalFixture::ready($this->busy, self::NAMESPACE, self::BOOT);

        $this->holdNamespace();
        $acquisition = $this->agent('acquire', null, $application = 'journal-acquire-' . bin2hex(random_bytes(6)));
        $this->holdUntilWaitedFor($application);
        $this->busy->rollBack();
        $acquired = $this->finish($acquisition);
        self::assertSame('acquired', $acquired['category']);

        $this->holdNamespace();
        $started = microtime(true);
        $renewed = $this->finish($this->agent('renew', $acquired['lease']['epoch'] ?? null, 'journal-renew'));
        self::assertContains($renewed['category'], LeaseAgentProcess::UNCONFIRMED_CATEGORIES);
        self::assertLessThan(8.0, microtime(true) - $started, 'A renewal that waits as long as an acquisition uses up the lease.');
    }

    /**
     * The operator's status action on this database, with its two output streams.
     *
     * @return array{WorkerChildProcess, resource, resource}
     */
    private function operator(string $databaseUrl): array
    {
        $manifest = $this->write(array_replace(DeploymentPairManifestTest::fields(), ['dockerBinary' => '/bin/true']));
        $credentials = $this->write(['controllerDatabaseUrl' => $databaseUrl, 'runtimeEnvironment' => [
            'APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => 'journal-secret',
            'DATABASE_URL' => 'postgresql://runtime:secret@db.baander.app/baander',
            'DATABASE_CONTROL_URL' => 'postgresql://runtime_control:secret@db.baander.app/baander_control',
            'REDIS_URL' => 'redis://redis.baander.app', 'MESSENGER_TRANSPORT_DSN' => 'redis://redis.baander.app/messages',
        ]]);
        $project = dirname(__DIR__, 2);
        [$stdout, $stderr] = [$this->stream(), $this->stream()];

        return [WorkerChildProcess::start([PHP_BINARY, $project . '/bin/worker-deployment.php', 'status', $manifest, $credentials], $project, $stdout, $stderr,
            ['APP_HOME' => '/var/www/html', 'PGOPTIONS' => $this->searchPath()]), $stdout, $stderr];
    }

    private function finishOperator(WorkerChildProcess $operator): void
    {
        $deadline = microtime(true) + self::LONGEST_SECONDS;
        while ($operator->poll(hrtime(true) / 1e9)) {
            self::assertLessThan($deadline, microtime(true), 'The operator command did not end.');
            usleep(1000);
        }
    }

    private function reserve(): void
    {
        self::assertTrue(new DoctrineDeploymentInventory($this->busy)->reserveBoot(self::NAMESPACE, self::BOOT, str_repeat('f', 16), str_repeat('d', 16),
            'baander.app:daemon', str_repeat('1', 64), str_repeat('2', 64)));
    }

    private function claims(): int
    {
        return (int) $this->busy->fetchOne('SELECT count(*) FROM worker_deployment_creations WHERE claimed_at IS NOT NULL');
    }

    /** Makes the claim of a unit run into the limit with this SQLSTATE. */
    private function obstruct(string $state): void
    {
        if ($state === '55P03') {
            $this->holdNamespace();
            return;
        }
        $this->busy->executeStatement(<<<'SQL'
            CREATE FUNCTION journal_test_slow() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM pg_sleep(60);
                RETURN NEW;
            END;
            $$
            SQL);
        $this->busy->executeStatement('CREATE TRIGGER journal_test_slow BEFORE UPDATE ON worker_deployment_creations FOR EACH ROW EXECUTE FUNCTION journal_test_slow()');
    }

    private function clear(string $state): void
    {
        if ($state === '57014') {
            $this->busy->executeStatement('DROP FUNCTION IF EXISTS journal_test_slow() CASCADE');
        } elseif ($this->busy->isTransactionActive()) {
            $this->busy->rollBack();
        }
    }

    private function holdNamespace(): void
    {
        $this->busy->beginTransaction();
        DeploymentNamespaceLock::acquire($this->busy, self::NAMESPACE);
    }

    /** Keeps the lock of the open transaction until the session of this name has waited longer than a lease check may. */
    private function holdUntilWaitedFor(string $application): void
    {
        $deadline = microtime(true) + self::LONGEST_SECONDS;
        do {
            self::assertLessThan($deadline, microtime(true), $application . ' never waited for the lock.');
            usleep(1000);
            $waiting = $this->busy->fetchOne('SELECT 1 FROM pg_locks JOIN pg_stat_activity USING (pid) WHERE application_name = ? AND NOT granted', [$application]);
            $this->busy->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
        } while ($waiting === false);
        usleep(self::HOLD_MICROSECONDS);
    }

    /** @return list<string> the settings that an operation with these limits runs under */
    private function settings(DeploymentJournalLimits $limits): array
    {
        return new DeploymentJournalTransaction($this->writer, $limits)->run(fn (): array => $this->writer->fetchNumeric(
            "SELECT current_setting('statement_timeout'), current_setting('lock_timeout'), current_setting('transaction_timeout')",
        ) ?: []);
    }

    private function agent(string $action, ?int $epoch, string $application): LeaseAgentProcess
    {
        return LeaseAgentProcess::start(
            ['action' => $action, 'sequence' => 1, 'namespace' => self::NAMESPACE, 'bootId' => self::BOOT, 'epoch' => $epoch, 'ttlSeconds' => 60, 'timeoutSeconds' => $action === 'acquire' ? LeaseAuthority::ACQUISITION_SECONDS : LeaseAuthority::FIRST_ATTEMPT_SECONDS],
            dirname(__DIR__, 2),
            hrtime(true) / 1e9,
            environment: [...getenv(), 'DATABASE_CONTROL_URL' => $this->named($application), 'PGOPTIONS' => $this->searchPath()],
        );
    }

    /** @return array<string,mixed> */
    private function finish(LeaseAgentProcess $agent): array
    {
        while ($agent->poll(hrtime(true) / 1e9)) {
            usleep(1000);
        }
        $result = $agent->takeResult();
        self::assertNotNull($result);

        return $result;
    }

    private function named(string $application): string
    {
        return $this->url . (str_contains($this->url, '?') ? '&' : '?') . 'application_name=' . $application;
    }

    private function searchPath(): string
    {
        return '-c search_path=' . $this->schema . ',public';
    }

    /** @return resource */
    private function stream(): mixed
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        return $this->streams[] = $stream;
    }

    /** @param resource $stream */
    private static function contents(mixed $stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** @param array<string,mixed> $document */
    private function write(array $document): string
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-journal-');
        self::assertIsString($path);
        $this->files[] = $path;
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));

        return $path;
    }
}

/** Counts the rollbacks, and lets a test change the database between an attempt and the next one. */
final class JournalRollBackConnection extends Connection
{
    public int $rollBacks = 0;
    public ?\Closure $afterRollBack = null;
    public ?\Closure $afterClose = null;

    public function rollBack(): void
    {
        parent::rollBack();
        ++$this->rollBacks;
        if ($this->afterRollBack !== null) {
            ($this->afterRollBack)();
        }
    }

    public function close(): void
    {
        parent::close();
        if ($this->afterClose !== null) {
            ($this->afterClose)();
        }
    }
}
