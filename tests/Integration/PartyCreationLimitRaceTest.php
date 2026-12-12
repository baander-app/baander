<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

/**
 * When two users create a party at once and the server allows one more party, one creation
 * succeeds and the other is refused at the concurrent limit: creations serialize on an advisory
 * lock, and the second counts the running parties after the first committed.
 *
 * The test process holds its creation's transaction open after its writes while a child process
 * runs the other creation over its own PostgreSQL session; pg_stat_activity shows when the child
 * waits on the advisory lock. The production handler, services and repositories run over the
 * production mapping in a disposable schema.
 */
final class PartyCreationLimitRaceTest extends TestCase
{
    private const int CONCURRENT_LIMIT = 2;

    private Connection $writer;
    private Connection $observer;
    private EntityManager $manager;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'party_creation_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        // The count after the lock sees the other creation's commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        foreach (PartyCreationRace::TABLES as $table) {
            $this->observer->executeStatement('CREATE TABLE ' . $this->schema . '.' . $table . ' (LIKE public.' . $table . ' INCLUDING ALL)');
        }
        $this->writer = PartyCreationRace::connect($this->schema);
        $this->manager = PartyCreationRace::entityManager($this->writer);
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    public function testOfTwoCreationsForTheLastPlaceUnderTheLimitOneSucceedsAndTheOtherIsRefused(): void
    {
        // One party runs already, so one more may start.
        PartyCreationRace::create($this->manager, Uuid::v4(), self::CONCURRENT_LIMIT);
        $this->manager->clear();
        self::assertSame(1, $this->running());

        $child = null;
        $created = PartyCreationRace::create($this->manager, Uuid::v4(), self::CONCURRENT_LIMIT, function () use (&$child): void {
            // This creation holds the lock and has written its party, but not committed it.
            $child = PartyCreationRace::start($this->schema, Uuid::v4(), self::CONCURRENT_LIMIT);
            $this->awaitAdvisoryLockWait($child);
        });
        self::assertNotNull($child);

        self::assertSame(['refused' => 'party_concurrent_limit'], $this->finish($child));
        self::assertSame(self::CONCURRENT_LIMIT, $this->running());
        self::assertSame(
            $created->getId()->toString(),
            $this->observer->fetchOne(
                'SELECT id FROM ' . $this->schema . '.party_sessions WHERE public_id = ?',
                [$created->getPublicId()->toString()],
            ),
        );
    }

    public function testWithTwoPlacesLeftBothCreationsSucceedOneAfterTheOther(): void
    {
        $child = null;
        PartyCreationRace::create($this->manager, Uuid::v4(), self::CONCURRENT_LIMIT, function () use (&$child): void {
            $child = PartyCreationRace::start($this->schema, Uuid::v4(), self::CONCURRENT_LIMIT);
            $this->awaitAdvisoryLockWait($child);
        });
        self::assertNotNull($child);

        self::assertArrayHasKey('created', $this->finish($child));
        self::assertSame(2, $this->running());
    }

    public function testTheLockRequiresAnOpenTransaction(): void
    {
        $this->expectException(\LogicException::class);

        (new SyncedPartySessionRepository($this->manager))->lockCreations();
    }

    /** The parties that have not ended, as committed. */
    private function running(): int
    {
        return (int) $this->observer->fetchOne('SELECT count(*) FROM ' . $this->schema . '.party_sessions WHERE ended_at IS NULL');
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    private function awaitAdvisoryLockWait(array $child): void
    {
        $deadline = microtime(true) + 5;
        while (true) {
            $this->observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $waiting = $this->observer->fetchOne(
                'SELECT 1 FROM pg_stat_activity activity JOIN pg_locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted'
                . " WHERE activity.application_name = ? AND waiting.locktype = 'advisory'",
                [$child['application']],
            );
            if ($waiting !== false) {
                return;
            }
            if (microtime(true) > $deadline || !proc_get_status($child['process'])['running']) {
                rewind($child['output']);
                self::fail('The racing creation must wait on the advisory lock: ' . stream_get_contents($child['output']));
            }
            usleep(1000);
        }
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + 10;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The racing creation did not finish after the lock was released.');
            }
            usleep(1000);
        }
        rewind($child['output']);
        $result = (string) stream_get_contents($child['output']);
        fclose($child['output']);
        self::assertSame(0, proc_close($child['process']), $result);

        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
