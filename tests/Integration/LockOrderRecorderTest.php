<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Service\SuperAdminContinuity;
use App\Catalog\Infrastructure\Doctrine\Repository\GenreRepository;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Application\Service\RepeatedTransaction;
use App\Shared\Infrastructure\Doctrine\DoctrineTransaction;
use App\Shared\Infrastructure\Doctrine\UniqueConflictRetry;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveChangeProjector;
use App\Tests\Support\LockOrder\LaneReport;
use App\Tests\Support\LockOrder\RecordedConnection;
use App\Tests\Support\LockOrder\RecordingConnection;
use App\Tests\Support\LockOrder\RecordsTransactions;
use App\Tests\Support\LockOrder\SchemaLocks;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The recorder and the reader of the schema against the migrated database. */
final class LockOrderRecorderTest extends TestCase
{
    use RecordsTransactions;

    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('DATABASE_URL');
        self::assertIsString($url);
        $this->startRecording();
        $this->connection = RecordedConnection::open(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->connection->fetchOne('SELECT 1');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $this->stopRecording();
    }

    public function testATransactionOfTheApplicationIsRecordedWithItsOpener(): void
    {
        $this->asApplication(static fn (Connection $own) => $own->transactional(static function (Connection $connection): void {
            $connection->fetchAllAssociative('SELECT id FROM users WHERE id = gen_random_uuid() FOR UPDATE');
            $connection->fetchOne('SELECT count(*) FROM users');
            $connection->executeStatement('DELETE FROM user_settings WHERE key = ?', ['lock-order-recorder']);
            $connection->executeStatement('DELETE FROM user_settings WHERE key = ?', ['lock-order-recorder-2']);
        }));

        self::assertSame([[
            'opener' => SuperAdminContinuity::class . '::testATransactionOfTheApplicationIsRecordedWithItsOpener',
            'statements' => [['SELECT id FROM users WHERE id = gen_random_uuid() FOR UPDATE', []], ['DELETE FROM user_settings WHERE key = ?', []]],
        ]], $this->records());
    }

    public function testARolledBackTransactionIsRecordedAndARollbackToASavepointReleasesItsLocks(): void
    {
        $this->asApplication(static function (Connection $connection): void {
            $connection->beginTransaction();
            $connection->executeStatement('DELETE FROM user_settings WHERE key = ?', ['a']);
            $connection->beginTransaction();
            $connection->executeStatement('DELETE FROM notifications WHERE title = ?', ['b']);
            $connection->rollBack();
            $connection->executeStatement('DELETE FROM devices WHERE name = ?', ['c']);
            $connection->rollBack();
        });

        self::assertSame([
            ['DELETE FROM user_settings WHERE key = ?', 'DELETE FROM notifications WHERE title = ?'],
            ['DELETE FROM user_settings WHERE key = ?', 'DELETE FROM devices WHERE name = ?'],
        ], array_map(static fn (array $record): array => array_column($record['statements'], 0), $this->records()));
    }

    public function testNothingOutsideATransactionOfTheApplicationIsRecorded(): void
    {
        $delete = static fn (Connection $connection) => $connection->executeStatement('DELETE FROM user_settings WHERE key = ?', ['d']);
        $this->asApplication($delete);
        $this->connection->transactional($delete);
        RecordingConnection::withoutRecording(fn () => $this->asApplication(static fn (Connection $connection) => $connection->transactional($delete)));

        self::assertSame([], $this->records());
    }

    public function testAMessageOfSeveralStatementsIsATransaction(): void
    {
        try {
            new DoctrineLiveChangeProjector($this->connection)->project();
        } catch (DriverException) {
            // A busy machine may need longer than the projector allows. The record is written before.
        }

        [$record] = $this->records();
        self::assertSame(DoctrineLiveChangeProjector::class . '::project', $record['opener']);
        $report = new LaneReport(SchemaLocks::fromDatabase($this->connection));
        self::assertSame(['query_scope_revision', 'query_change_inbox'], array_merge(...array_map(array_keys(...), array_column($report->steps($record['statements']), 'locks'))));
        self::assertSame([], $report->build([])['unread']);
    }

    /** @param class-string $runner */
    #[TestWith([DoctrineTransaction::class])]
    #[TestWith([RepeatedTransaction::class])]
    #[TestWith([DeletionTransaction::class])]
    #[TestWith([UniqueConflictRetry::class])]
    public function testTheMethodThatCallsAnotherClassToRunItsTransactionIsTheOpener(string $runner): void
    {
        $run = \Closure::bind(static fn (\Closure $operation) => $operation(), null, $runner);
        $this->asApplication(static fn (Connection $own) => $run(
            static fn () => $own->transactional(static fn (Connection $connection) => $connection->executeStatement('DELETE FROM user_settings WHERE key = ?', ['e'])),
        ));

        self::assertSame([SuperAdminContinuity::class . '::testTheMethodThatCallsAnotherClassToRunItsTransactionIsTheOpener'], array_column($this->records(), 'opener'));
    }

    public function testARepositorysTransactionIsNamedAfterItsCaller(): void
    {
        $save = \Closure::bind(
            static fn (Connection $own) => $own->transactional(static fn (Connection $connection) => $connection->executeStatement('DELETE FROM user_settings WHERE key = ?', ['f'])),
            null,
            GenreRepository::class,
        );
        $save($this->connection);
        $this->asApplication(static fn (Connection $own) => array_map($save, [$own]));

        self::assertSame([
            GenreRepository::class . '::testARepositorysTransactionIsNamedAfterItsCaller',
            SuperAdminContinuity::class . '::testARepositorysTransactionIsNamedAfterItsCaller',
        ], array_column($this->records(), 'opener'));
    }

    public function testADeletedAccountLocksWhatItsCascadesReachInTheMigratedSchema(): void
    {
        [$account, $others] = $this->locks('DELETE FROM users WHERE id = ?');

        self::assertSame(['users' => 'FOR UPDATE'], $account);
        self::assertSame('FOR UPDATE', $others['watched_marks']);
        self::assertSame('FOR UPDATE', $others['receiver_playback_grants'], 'A cascade reaches the rows below a session.');
        self::assertSame('FOR NO KEY UPDATE', $others['party_sessions'], 'A party loses its host.');
        self::assertArrayNotHasKey('videos', $others);
        self::assertSame([['users' => 'FOR NO KEY UPDATE'], ['users' => 'FOR UPDATE']], $this->locks('UPDATE users SET name = ?', 'UPDATE users SET email = ?'));
    }

    public function testAnEpisodeLocksWhatItsTriggersLock(): void
    {
        $locks = array_merge(...$this->locks('UPDATE tv_episodes SET retired = TRUE'));

        self::assertSame('FOR NO KEY UPDATE', $locks['catalog_intro_runs']);
        self::assertSame('FOR NO KEY UPDATE', $locks['catalog_outro_runs']);
        self::assertSame([['tv_episodes' => 'FOR NO KEY UPDATE']], $this->locks('UPDATE tv_episodes SET name = ?'));
    }

    /** @return list<array<string, string>> */
    private function locks(string ...$statements): array
    {
        $read = array_map(static fn (string $sql): array => [$sql, []], array_values($statements));

        return array_column(new LaneReport(SchemaLocks::fromDatabase($this->connection))->steps($read), 'locks');
    }

    /**
     * Runs a closure as a method of an application class, so that its transactions are the application's.
     *
     * @param \Closure(Connection): mixed $operation
     */
    private function asApplication(\Closure $operation): void
    {
        \Closure::bind($operation, null, SuperAdminContinuity::class)($this->connection);
    }
}
