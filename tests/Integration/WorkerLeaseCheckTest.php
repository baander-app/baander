<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerLeaseCheck;
use App\Tests\Support\FixtureSchema;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;

/** The check that control's processes make about once a second, against a PostgreSQL that gives no answer. */
final class WorkerLeaseCheckTest extends TestCase
{
    private const string DENIAL = 'The fixture lost its lease.';

    private Connection $checked;
    private Connection $other;
    private string $schema;
    private DeploymentLease $lease;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $this->checked = RecordedConnection::open($params);
        $this->other = RecordedConnection::open($params);
        $this->schema = FixtureSchema::take('worker_lease_check_test');
        $this->searchSchema($this->checked);
        $this->searchSchema($this->other);
        // Both connections belong to this process, so one that waits for the other would wait for ever.
        $this->other->executeStatement("SET lock_timeout TO '10s'");
        $this->lease = new DeploymentLease('baander.app:lease-check', str_repeat('a', 32), 3);
        $this->other->executeStatement("INSERT INTO worker_deployment_boots (namespace, boot_id, daemon_id, manifest_hash) VALUES (:namespace, :boot, 'lease-check.baander.app', :manifest)", ['namespace' => $this->lease->namespace, 'boot' => $this->lease->bootId, 'manifest' => str_repeat('f', 16)]);
        $this->other->executeStatement("INSERT INTO worker_deployment_leases (namespace, owner_boot_id, epoch, state, expires_at) VALUES (:namespace, :boot, 3, 'active', clock_timestamp() + interval '20 seconds')", ['namespace' => $this->lease->namespace, 'boot' => $this->lease->bootId]);
    }

    protected function tearDown(): void
    {
        if (isset($this->other)) {
            if ($this->other->isTransactionActive()) {
                $this->other->rollBack();
            }
            $this->other->close();
            $this->checked->close();
        }
    }

    public function testACheckWithoutAnAnswerPassesUntilTheConfirmedLeaseCanHaveEnded(): void
    {
        $check = $this->check();
        $check->assertActive();
        $this->other->beginTransaction();
        $this->other->executeStatement('LOCK TABLE worker_deployment_leases IN ACCESS EXCLUSIVE MODE');
        foreach ([1001.0, 1010.0, 1019.0] as $this->now) {
            $check->assertActive();
            self::assertFalse($this->checked->isConnected(), 'The next check starts on a fresh connection.');
            $this->searchSchema($this->checked);
        }
        // 20 s of the lease were left when the clock of this process read 1000, less what the query took.
        $this->now = 1020.0;
        $this->assertRefused('55P03', $check);
    }

    /** A clock that the database does not share: only what it says counts, from before it was asked. */
    public function testTheRemainderCountsFromBeforeTheDatabaseWasAsked(): void
    {
        $readings = [1000.0, 1000.0, 1000.0 + 19.0];
        $check = new WorkerLeaseCheck($this->checked, $this->lease, self::DENIAL, 500, 50, 0.0, function () use (&$readings): float {
            return array_shift($readings) ?? $this->now;
        });
        $check->assertActive();
        $this->other->beginTransaction();
        $this->other->executeStatement('LOCK TABLE worker_deployment_leases IN ACCESS EXCLUSIVE MODE');
        $readings = [];
        $this->now = 1019.5;
        $check->assertActive();
        $this->searchSchema($this->checked);
        // Counted from the answer, a second later, it would still pass here.
        $this->now = 1019.95;
        $this->assertRefused('55P03', $check);
    }

    public function testADenialEndsAuthorityAtOnceAndForGood(): void
    {
        $check = $this->check();
        $check->assertActive();
        $this->other->executeStatement('UPDATE worker_deployment_boots SET retirement_requested_at = clock_timestamp()');
        try {
            $check->assertActive();
            self::fail('A retiring boot kept its authority.');
        } catch (\RuntimeException $error) {
            self::assertSame(self::DENIAL, $error->getMessage());
        }
        // No answer after a denial confirms nothing.
        $this->searchSchema($this->checked);
        $this->other->beginTransaction();
        $this->other->executeStatement('LOCK TABLE worker_deployment_leases IN ACCESS EXCLUSIVE MODE');
        $this->assertRefused('55P03', $check);
    }

    public function testTheFirstCheckIsRepeatedForAWhile(): void
    {
        $attempts = 0;
        $check = new WorkerLeaseCheck($this->checked, $this->lease, self::DENIAL, 500, 50, 10.0, function () use (&$attempts): float {
            // The third reading comes after the first failed attempt; the lock is gone by the next one.
            if (++$attempts === 3) {
                $this->other->rollBack();
                $this->searchSchema($this->checked);
            }
            return $this->now += 0.1;
        });
        $this->other->beginTransaction();
        $this->other->executeStatement('LOCK TABLE worker_deployment_leases IN ACCESS EXCLUSIVE MODE');
        $check->assertActive();
        self::assertGreaterThan(3, $attempts);
    }

    public function testAnAnswerThatTheQueryIsWrongIsNotWaitedOut(): void
    {
        $check = $this->check();
        $check->assertActive();
        $this->checked->executeStatement('SET search_path TO pg_catalog');
        $this->assertRefused('42P01', $check);
    }

    private function check(): WorkerLeaseCheck
    {
        return new WorkerLeaseCheck($this->checked, $this->lease, self::DENIAL, 500, 50, 0.0, fn (): float => $this->now);
    }

    private function searchSchema(Connection $connection): void
    {
        $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
    }

    private function assertRefused(string $sqlState, WorkerLeaseCheck $check): void
    {
        try {
            $check->assertActive();
            self::fail('The check passed without a lease that is known to last.');
        } catch (DriverException $error) {
            self::assertSame($sqlState, $error->getSQLState());
        }
    }
}
