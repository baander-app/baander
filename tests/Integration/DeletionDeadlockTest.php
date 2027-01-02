<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Catalog\Application\Command\Album\DeleteAlbumCommand;
use App\Library\Application\Command\DeleteLibraryCommand;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use PHPUnit\Framework\TestCase;

/**
 * A deletion and a writer of a row below the deleted one wait for each other. The deletion lets go before PostgreSQL
 * looks for a deadlock and runs again, with the production container's transaction and entity manager.
 */
final class DeletionDeadlockTest extends TestCase
{
    use SessionRequestRaces;

    /** Locks the parent as a foreign key's check does, once another session waits for this transaction. */
    private const string CLOSE_THE_CYCLE = <<<'SQL'
        DO $$
        BEGIN
            FOR attempt IN 1..2000 LOOP
                EXIT WHEN EXISTS (
                    SELECT 1 FROM pg_locks
                    WHERE locktype = 'transactionid' AND NOT granted AND transactionid = CAST(pg_current_xact_id() AS xid)
                );
                PERFORM pg_sleep(0.01);
            END LOOP;
            PERFORM 1 FROM %s WHERE id = '%s' FOR KEY SHARE;
            IF NOT FOUND THEN
                RAISE EXCEPTION 'The deletion committed without the row below.';
            END IF;
        END
        $$
        SQL;

    private string $member;
    private string $library;

    /** @var array{process: resource, output: resource}|null */
    private ?array $child = null;

    public static function tearDownAfterClass(): void
    {
        self::removeRaceDirectory();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->bootRaceKernel();
        $this->member = $this->insert('users', ['name' => 'Member', 'email' => bin2hex(random_bytes(8)) . '@baander.app', 'password' => 'unused']);
        $slug = 'deadlock-' . bin2hex(random_bytes(8));
        $this->library = $this->insert('libraries', ['name' => 'Rock', 'slug' => $slug, 'path' => '/storage/media/' . $slug, 'type' => 'music']);
    }

    protected function tearDown(): void
    {
        if ($this->child !== null && is_resource($this->child['process'])) {
            proc_terminate($this->child['process'], 9);
            proc_close($this->child['process']);
        }
        if (isset($this->library)) {
            $this->observer()->executeStatement('DELETE FROM libraries WHERE id = ?', [$this->library]);
            $this->observer()->executeStatement('DELETE FROM users WHERE id = ?', [$this->member]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    public function testAnAccountBesideAWriteOfItsMembersDevice(): void
    {
        $device = Uuid::v7()->toString();
        $this->observer()->executeStatement(
            'INSERT INTO devices (id, user_id, device_id, name, created_at, public_id) VALUES (?, ?, ?, ?, now(), ?)',
            [$device, $this->member, Uuid::v4()->toString(), 'Phone', new PublicId()->toString()],
        );

        $this->assertGivesWayAndDeletes(
            "UPDATE devices SET name = 'Renamed' WHERE id = '{$device}'",
            'users',
            $this->member,
            fn (string $publicId): object => new DeleteUserCommand($publicId),
        );
    }

    public function testAnAlbumBesideAWriteOfAMembersLove(): void
    {
        $album = $this->insert('albums', ['library_id' => $this->library, 'title' => 'Abbey Road', 'type' => 'album']);
        $this->observer()->executeStatement('INSERT INTO album_loves (album_id, user_id, loved_at) VALUES (?, ?, now())', [$album, $this->member]);

        $this->assertGivesWayAndDeletes(
            "UPDATE album_loves SET loved_at = now() WHERE album_id = '{$album}'",
            'albums',
            $album,
            fn (string $publicId): object => new DeleteAlbumCommand($publicId),
        );
    }

    public function testALibraryBesideAWriteOfAMembersAccess(): void
    {
        $this->observer()->executeStatement('INSERT INTO user_library_access (library_id, user_id) VALUES (?, ?)', [$this->library, $this->member]);

        $this->assertGivesWayAndDeletes(
            "UPDATE user_library_access SET granted_at = now() WHERE library_id = '{$this->library}'",
            'libraries',
            $this->library,
            fn (string $publicId): object => new DeleteLibraryCommand($publicId),
        );
    }

    /** @param \Closure(string): object $deletion the command for the public ID */
    private function assertGivesWayAndDeletes(string $writeBelow, string $table, string $id, \Closure $deletion): void
    {
        $publicId = (string) $this->observer()->fetchOne("SELECT public_id FROM {$table} WHERE id = ?", [$id]);
        $deadlocks = $this->deadlocks();
        $this->holdUntilTheDeletionWaits([$writeBelow, sprintf(self::CLOSE_THE_CYCLE, $table, $id)]);

        $this->bus()->dispatch($deletion($publicId));

        self::assertSame(['done' => true], $this->childResult(), 'The member\'s write commits.');
        self::assertSame($deadlocks, $this->deadlocks(), 'PostgreSQL ended neither of them.');
        self::assertFalse($this->observer()->fetchOne("SELECT 1 FROM {$table} WHERE id = ?", [$id]), 'The deletion commits.');
    }

    /** An ended session has reported what it met, and this one reports it before it answers. */
    private function deadlocks(): int
    {
        $this->entityManager()->getConnection()->executeQuery('SELECT pg_stat_force_next_flush()')->free();

        return (int) $this->observer()->fetchOne('SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()');
    }

    /** @param array<string, string> $values */
    private function insert(string $table, array $values): string
    {
        $values += ['id' => Uuid::v7()->toString(), 'public_id' => new PublicId()->toString(), 'created_at' => date(DATE_ATOM), 'updated_at' => date(DATE_ATOM)];
        $this->observer()->insert($table, $values);

        return $values['id'];
    }

    /** @param list<string> $statements */
    private function holdUntilTheDeletionWaits(array $statements): void
    {
        $application = 'deletion_deadlock_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Shared/lock-wait-child.php', 'public', $application, json_encode($statements, JSON_THROW_ON_ERROR)],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        $this->child = ['process' => $process, 'output' => $output];

        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while ($this->observer()->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event = 'PgSleep'", [$application]) === false) {
            self::assertTrue(proc_get_status($process)['running'] && microtime(true) < $deadline, 'The child must hold its row: ' . $this->childOutput());
            usleep(5000);
        }
    }

    /** @return array<string, mixed> */
    private function childResult(): array
    {
        self::assertNotNull($this->child);
        $exit = proc_close($this->child['process']);
        self::assertSame(0, $exit, $this->childOutput());

        return json_decode($this->childOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function childOutput(): string
    {
        rewind($this->child['output'] ?? throw new \LogicException('No child was started.'));

        return (string) stream_get_contents($this->child['output']);
    }
}
