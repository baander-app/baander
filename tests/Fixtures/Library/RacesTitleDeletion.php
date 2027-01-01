<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

/**
 * The sessions of a test that races the deletion of a movie or a library over the migrated schema: a writer and a gate
 * in the test process, and children that each run a production handler (title-race.php). The rows are committed, so that
 * every session sees them, and go with the members, libraries and videos of the test.
 */
trait RacesTitleDeletion
{
    use SessionRequestRaces;

    /** What a required column holds when a test names no value, by type. */
    private const array FILLING = ['text' => '', 'jsonb' => '[]', 'boolean' => 'false', 'timestamp with time zone' => 'now', 'date' => 'today'];

    private Connection $writer;
    private Connection $gate;

    /** @var array{id: string, public_id: string} */
    private array $leaving;

    /** @var array{id: string, public_id: string} */
    private array $staying;
    private int $deadlocks;

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    /** @var array<string, list<string>> the IDs by table */
    private array $committed = [];

    /** @var array<string, array<string, string>> the types of the columns that need a value, by table */
    private array $required = [];

    public static function tearDownAfterClass(): void
    {
        self::removeRaceDirectory();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->bootRaceKernel();
        $this->writer = self::session();
        $this->gate = self::session();
        $this->leaving = $this->member('Ghita Nørby');
        $this->staying = $this->member('Ove Sprogøe');
        $this->deadlocks = $this->deadlocks();
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process'], 9);
                proc_close($child['process']);
            }
        }
        foreach ([$this->writer ?? null, $this->gate ?? null] as $connection) {
            while ($connection?->isTransactionActive() === true) {
                $connection->rollBack();
            }
            $connection?->close();
        }
        foreach (['party_sessions', 'libraries', 'videos', 'users'] as $table) {
            foreach ($this->committed[$table] ?? [] as $id) {
                $this->observer()->executeStatement("DELETE FROM {$table} WHERE id = ?", [$id]);
            }
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    /**
     * Runs the message's production handler in a session of its own.
     *
     * @param string|null $gate    the key of an advisory lock at which each transaction of a deletion stops before its commit
     * @param bool        $patient whether a deletion waits for longer than in production, as the order of its locks needs
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function start(object $message, ?string $gate = null, bool $patient = true): array
    {
        $application = 'title_race_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/title-race.php', self::$raceDirectory, $application, serialize($message) |> base64_encode(...)],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
            env_vars: [...getenv(), ...$gate === null ? [] : [SteppedDeletion::GATE => $gate], ...$patient ? [] : [PatientDeletionLock::IMPATIENT => '1']],
        );
        self::assertIsResource($process);

        return $this->children[] = ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /**
     * Waits until another session of the test keeps the child from a row of the table, or from an advisory lock.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    private function assertWaitsAt(string $table, array $child, string $message = ''): void
    {
        $wait = BlockedLockWait::waitOrExit($this->observer(), $child, BlockedLockWait::heldByTest(...), 'a session of the test', self::CHILD_STARTUP_SECONDS)
            ?? self::fail("The child ended without a wait at {$table}: " . $this->outputOf($child));

        self::assertSame($table, $wait['rowTable'] ?? $wait['locktype'], $message . ' ' . BlockedLockWait::describe($wait));
    }

    /** @param array{process: resource, output: resource, application: string} ...$children */
    private function assertAllComplete(array ...$children): void
    {
        $results = [];
        foreach ($children as $child) {
            $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
            while (proc_get_status($child['process'])['running'] && microtime(true) < $deadline) {
                usleep(5000);
            }
            $output = $this->outputOf($child);
            $results[] = json_decode($output, true) ?? $output;
        }

        $expected = array_fill(0, count($children), ['done' => true]);
        self::assertSame($expected, $results);
        // A deletion that PostgreSQL ended would have run again. An ended process has reported what it met.
        self::assertSame(0, $this->deadlocks() - $this->deadlocks, 'No session met a deadlock.');
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    private function outputOf(array $child): string
    {
        rewind($child['output']);

        return (string) stream_get_contents($child['output']);
    }

    private function deadlocks(): int
    {
        return (int) $this->observer()->fetchOne('SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()');
    }

    /** Takes the row in a transaction that the test ends with $this->gate->rollBack(). */
    private function hold(string $table, string $condition, mixed ...$values): void
    {
        if (!$this->gate->isTransactionActive()) {
            $this->gate->beginTransaction();
        }
        $held = $this->gate->fetchOne("SELECT 1 FROM {$table} WHERE {$condition} FOR UPDATE", array_values($values));
        self::assertSame(1, $held, "The gate holds a row of {$table}.");
    }

    /** @return array{id: string, public_id: string} */
    private function member(string $name): array
    {
        return $this->insert('users', ['name' => $name, 'email' => bin2hex(random_bytes(8)) . '@baander.app', 'password' => 'unused']);
    }

    /** @return array{id: string, public_id: string} */
    private function library(string $type): array
    {
        $slug = strtr($type, '_', '-') . '-' . bin2hex(random_bytes(6));

        return $this->insert('libraries', ['name' => $slug, 'slug' => $slug, 'path' => '/media/' . $slug, 'type' => $type]);
    }

    /**
     * Commits a row and fills the required columns that the test does not name.
     *
     * @param array<string, mixed> $values
     *
     * @return array{id: string, public_id: string} empty strings for a table without these columns
     */
    private function insert(string $table, array $values): array
    {
        $this->required[$table] ??= $this->observer()->fetchAllKeyValue(
            'SELECT attname, format_type(atttypid, NULL) FROM pg_attribute WHERE attrelid = CAST(? AS regclass) AND attnum > 0 AND NOT attisdropped AND attnotnull AND NOT atthasdef',
            [$table],
        );
        $identity = array_intersect_key(['id' => Uuid::v7()->toString(), 'public_id' => new PublicId()->toString()], $this->required[$table]);
        $filling = array_map(static fn (string $type): mixed => self::FILLING[$type] ?? 0, array_diff_key($this->required[$table], $values, $identity));
        $row = $values + $identity + $filling;
        $this->observer()->insert($table, $row);
        $id = (string) ($row['id'] ?? '');
        $this->committed[$table][] = $id;

        return ['id' => $id, 'public_id' => (string) ($row['public_id'] ?? '')];
    }

    private static function session(): Connection
    {
        return new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('OUTBOX_TEST_DATABASE_URL')) |> DriverManager::getConnection(...);
    }
}
