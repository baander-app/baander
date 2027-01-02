<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Party;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;

/**
 * The sessions of a test that races an account deletion over PartyDeletionRace's disposable schema:
 * one that writes, one that holds rows, one that observes, and child processes that each run a
 * command of party-deletion.php.
 */
trait RacesAccountDeletion
{
    private Connection $observer;
    private Connection $writer;
    private Connection $gate;
    private EntityManager $manager;
    private string $schema;

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'party_deletion_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // A row lock that waited rereads the row as committed only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        PartyDeletionRace::createSchema($this->observer, $this->schema);
        foreach (['users', 'party_sessions'] as $table) {
            self::assertSame(
                PartyDeletionRace::deleteActions($this->observer, 'public', $table),
                PartyDeletionRace::deleteActions($this->observer, $this->schema, $table),
                'The copies fire the foreign key actions of a DELETE from ' . $table . ' in the migrated order.',
            );
        }
        $this->writer = PartyCreationRace::connect($this->schema);
        $this->manager = PartyDeletionRace::entityManager($this->writer);
        $this->gate = PartyCreationRace::connect($this->schema);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['process']) && proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
        }
        foreach ([$this->gate ?? null, $this->writer ?? null] as $connection) {
            while ($connection?->isTransactionActive() === true) {
                $connection->rollBack();
            }
            $connection?->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /**
     * A committed, enabled account.
     *
     * @return array{id: Uuid, publicId: string, email: string}
     */
    private function user(string $name): array
    {
        $id = Uuid::v4();
        $publicId = new PublicId()->toString();
        $email = bin2hex(random_bytes(8)) . '@baander.app';
        $this->writer->executeStatement(
            'INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
            [$id->toString(), $publicId, $name, $email, 'test-only'],
        );

        return ['id' => $id, 'publicId' => $publicId, 'email' => $email];
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(string $command, string ...$arguments): array
    {
        $child = PartyDeletionRace::start($this->schema, $command, ...$arguments);
        $this->children[] = $child;

        return $child;
    }

    /**
     * Waits until the child waits on a lock that a session of the test holds, and answers the
     * table and ID of the row it waits on, `advisory`, or the lock and its blockers when it holds
     * no tuple lock while it waits. A wait behind another session, such as an autovacuum worker
     * truncating a table, does not count. A wait on an advisory lock counts only when expected:
     * another test's account change can hold the super admin removal lock for a moment.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    private function awaitWait(array $child, bool $advisory = false): string
    {
        return $this->awaitWaitOrExit($child, $advisory) ?? self::fail('The child must wait on a lock: ' . $this->childOutput($child));
    }

    /**
     * Waits until the child waits on a lock that a session of the test holds or has exited, and
     * answers what it waits on, or null once it has exited. A row lock's waiter holds the tuple
     * lock on the row version it waits for, which is the committed one this session reads.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    private function awaitWaitOrExit(array $child, bool $advisory = false): ?string
    {
        $wait = BlockedLockWait::waitOrExit(
            $this->observer,
            $child,
            static fn (array $wait): bool => BlockedLockWait::heldByTest($wait) && ($advisory || $wait['locktype'] !== 'advisory'),
            $advisory ? 'a session of the test' : 'a session of the test for a row or a table',
        );

        return match (true) {
            $wait === null => null,
            $wait['locktype'] === 'advisory' => 'advisory',
            $wait['rowTable'] === null => BlockedLockWait::describe($wait),
            default => $wait['rowTable'] . ' ' . $this->observer->fetchOne(
                // Not every table the deletion reaches has an ID column.
                "SELECT to_jsonb(waited) ->> 'id' FROM " . $wait['rowTable'] . ' waited WHERE waited.ctid = CAST(? AS tid)',
                [$wait['rowVersion']],
            ),
        };
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The child did not finish after the lock was released.');
            }
            usleep(1000);
        }
        $result = $this->childOutput($child);
        self::assertSame(0, proc_close($child['process']), $result);

        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    private function childOutput(array $child): string
    {
        rewind($child['output']);

        return (string) stream_get_contents($child['output']);
    }
}
