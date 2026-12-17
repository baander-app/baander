<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyDeletionRace;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\TranscodeExecutionClaim;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Infrastructure\Doctrine\TranscodeAccountDeletionLock;
use App\Transcode\Infrastructure\Doctrine\TranscodeRuntimeState;
use App\Transcode\Infrastructure\Doctrine\TranscodeSessionShareStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An account deletion and a media worker that persists under its ownership of one of the user's
 * transcodes both commit, one after the other. The worker locks the runtime row FOR UPDATE and
 * then updates the job or the session; the deletion locks the user's runtime rows before any job
 * or session row, so it waits for the worker at the runtime row instead of holding the job and
 * the session its cascade deleted while it waits there. The same holds for the user's own disc
 * menu open, which locks the menu it replaces and the sessions that give way in session ID order
 * and then inserts the new menu, whose foreign key takes FOR KEY SHARE on the user's row: the
 * deletion locks the user's menus and runtime rows in that order before it deletes the user.
 *
 * The test process runs the worker's ownership transaction through the production
 * TranscodeRuntimeState over a disposable schema, whose tables copy the migrated ones with their
 * indexes and foreign keys; a child process runs the production account deletion over its own
 * PostgreSQL session. pg_locks shows the deletion waiting before the worker writes. The catalogue
 * decides which transcode rows the deletion reaches: a cascade into another transcode table needs
 * a place in TranscodeAccountDeletionLock's order.
 */
final class AccountDeletionTranscodeLockTest extends TestCase
{
    private Connection $observer;
    private Connection $worker;
    private TranscodeRuntimeState $runtime;
    private string $schema;

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'transcode_deletion_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        PartyDeletionRace::createSchema($this->observer, $this->schema);
        foreach (['users', 'transcode_jobs', 'transcode_sessions'] as $table) {
            self::assertSame(
                PartyDeletionRace::deleteActions($this->observer, 'public', $table),
                PartyDeletionRace::deleteActions($this->observer, $this->schema, $table),
                'The copies fire the foreign key actions of a DELETE from ' . $table . ' in the migrated order.',
            );
        }
        $this->worker = PartyCreationRace::connect($this->schema);
        $this->runtime = new TranscodeRuntimeState(
            $this->worker,
            PartyCreationRace::transaction(PartyDeletionRace::entityManager($this->worker), null),
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['process']) && proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
        }
        if (isset($this->worker)) {
            while ($this->worker->isTransactionActive()) {
                $this->worker->rollBack();
            }
            $this->worker->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /** @return iterable<string, array{string}> the worker's write after its runtime row lock */
    public static function workerWrites(): iterable
    {
        yield 'the job, as a persist of encoding progress' => ['UPDATE transcode_jobs SET status = \'running\', updated_at = clock_timestamp() WHERE id = :job'];
        yield 'the session, as the report of its first ready segment' => ['UPDATE transcode_sessions SET state = \'active\', updated_at = clock_timestamp() WHERE id = :session'];
    }

    #[DataProvider('workerWrites')]
    public function testADeletionWaitsForTheWorkerAtTheRuntimeRowAndBothCommit(string $write): void
    {
        $departing = $this->user('Departing viewer');
        $job = $this->job($departing['id']);
        $session = $this->admitted($job, $this->session($departing['id'], $job));
        $claim = $this->claim($job, $session);

        $deletion = null;
        $deletionWait = null;
        $owned = null;
        $worker = PartyDeletionRace::outcome(function () use ($claim, $write, $job, $session, $departing, &$deletion, &$deletionWait, &$owned): void {
            $owned = $this->runtime->withOwnership($claim, function () use ($write, $job, $session, $departing, &$deletion, &$deletionWait): void {
                $deletion = $this->start('delete', $departing['email']);
                $deletionWait = $this->awaitWait($deletion);
                $this->worker->executeStatement($write, array_intersect_key(['job' => $job->toString(), 'session' => $session->toString()], array_flip(self::parameters($write))));
            });
        });

        self::assertIsArray($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $worker);
        self::assertTrue($owned, 'The worker kept its ownership through the write.');
        self::assertSame('transcode_runtime_state ' . $job->toString(), $deletionWait, 'The deletion waits for the worker at the runtime row.');
        self::assertSame(['jobs' => 0, 'sessions' => 0, 'runtimes' => 0], $this->transcodesOf($departing['id'], $job));
    }

    /** @return iterable<string, array{bool}> whether a session of the user gives way beside the menu */
    public static function menuOpens(): iterable
    {
        yield 'the player\'s open menu, which the new one replaces' => [false];
        yield 'the player\'s open menu and a session of the user after it in session ID order' => [true];
    }

    #[DataProvider('menuOpens')]
    public function testADeletionWaitsForTheUsersMenuOpenAtTheMenuItReplacesAndBothCommit(bool $endsASession): void
    {
        $departing = $this->user('Departing viewer');
        $client = Uuid::v4();
        [$menuId, $sessionId] = self::ascending(2);
        $menu = $this->menu($departing['id'], $client, $menuId);
        $job = $this->job($departing['id']);
        $session = $this->admitted($job, $this->session($departing['id'], $job, $sessionId));
        $share = new TranscodeSessionShareStore($this->worker, new DeploymentProfile());

        $deletion = null;
        $deletionWait = null;
        $open = PartyDeletionRace::outcome(function () use ($share, $menu, $session, $endsASession, $departing, $client, &$deletion, &$deletionWait): void {
            $this->worker->transactional(function () use ($share, $menu, $session, $endsASession, $departing, $client, &$deletion, &$deletionWait): void {
                // As makeRoomForDiscMenu locks what gives way in session ID order and ends it.
                $ending = [$share->lockDiscMenu($menu) ?? self::fail('The player\'s menu is open.')];
                $deletion = $this->start('delete', $departing['email']);
                $deletionWait = $this->awaitWait($deletion);
                if ($endsASession) {
                    $ending[] = $share->lock($session) ?? self::fail('The session holds its job.');
                }
                foreach ($ending as $held) {
                    $share->end($held);
                }
                $this->openMenu($departing['id'], $client);
            });
        });

        self::assertIsArray($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $open);
        self::assertSame('disc_menu_sessions ' . $menu->toString(), $deletionWait, 'The deletion waits for the open at the menu it replaces.');
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM disc_menu_sessions WHERE owner_user_id = ?', [$departing['id']->toString()]));
        self::assertSame(['jobs' => 0, 'sessions' => 0, 'runtimes' => 0], $this->transcodesOf($departing['id'], $job));
    }

    public function testTheLockTakesEveryTranscodeRowTheUsersDeletionCascadesToAndNoOther(): void
    {
        $departing = $this->user('Departing viewer')['id'];
        $staying = $this->user('Staying viewer')['id'];
        $job = $this->job($departing);
        $session = $this->admitted($job, $this->session($departing, $job));
        $onTheirJob = $this->session($staying, $job);
        $theirJob = $this->job($staying);
        $onTheirJobAdmitted = $this->admitted($theirJob, $this->session($departing, $theirJob));
        $unrelatedJob = $this->job($staying);
        $unrelated = $this->admitted($unrelatedJob, $this->session($staying, $unrelatedJob));
        $menu = $this->menu($departing, Uuid::v4());
        $unrelatedMenu = $this->menu($staying, Uuid::v4());

        $this->worker->beginTransaction();
        new TranscodeAccountDeletionLock($this->worker)->lockFor($departing);

        self::assertSame(
            [
                'the runtime row of the user\'s job' => true,
                'the runtime row the user\'s session holds on another job' => true,
                'the user\'s session' => true,
                'the user\'s session on another job' => true,
                'another user\'s session on the user\'s job' => true,
                'the user\'s job' => true,
                'the user\'s disc menu' => true,
                'the other job the user\'s session holds' => false,
                'an unrelated runtime row' => false,
                'an unrelated session' => false,
                'an unrelated job' => false,
                'an unrelated disc menu' => false,
            ],
            [
                'the runtime row of the user\'s job' => $this->isLocked('transcode_runtime_state', 'job_id', $job),
                'the runtime row the user\'s session holds on another job' => $this->isLocked('transcode_runtime_state', 'job_id', $theirJob),
                'the user\'s session' => $this->isLocked('transcode_sessions', 'id', $session),
                'the user\'s session on another job' => $this->isLocked('transcode_sessions', 'id', $onTheirJobAdmitted),
                'another user\'s session on the user\'s job' => $this->isLocked('transcode_sessions', 'id', $onTheirJob),
                'the user\'s job' => $this->isLocked('transcode_jobs', 'id', $job),
                'the user\'s disc menu' => $this->isLocked('disc_menu_sessions', 'id', $menu),
                'the other job the user\'s session holds' => $this->isLocked('transcode_jobs', 'id', $theirJob),
                'an unrelated runtime row' => $this->isLocked('transcode_runtime_state', 'job_id', $unrelatedJob),
                'an unrelated session' => $this->isLocked('transcode_sessions', 'id', $unrelated),
                'an unrelated job' => $this->isLocked('transcode_jobs', 'id', $unrelatedJob),
                'an unrelated disc menu' => $this->isLocked('disc_menu_sessions', 'id', $unrelatedMenu),
            ],
        );
    }

    public function testTheUsersDeletionCascadesIntoTheTranscodeTablesOnlyAlongThePathsTheLockTakes(): void
    {
        // The tables a DELETE from users reaches by cascade, and every foreign key into one of them
        // from a Transcode table, or from any table into a Transcode table, whatever its action. A
        // key from another context into a job or session would make the deletion write that
        // context's rows, which its lock order does not cover.
        $paths = $this->observer->fetchFirstColumn(
            <<<'SQL'
                WITH RECURSIVE reached (relation) AS (
                    SELECT CAST('public.users' AS regclass)::oid
                    UNION
                    SELECT constraint_row.conrelid
                    FROM pg_constraint constraint_row
                    JOIN reached ON constraint_row.confrelid = reached.relation
                    JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                    WHERE constraint_row.contype = 'f' AND constraint_row.confdeltype = 'c'
                      AND owner.relnamespace = 'public'::regnamespace
                )
                SELECT owner.relname || '.' || attribute.attname || ' ' || CAST(constraint_row.confdeltype AS text) || ' ' || referenced.relname
                FROM pg_constraint constraint_row
                JOIN reached ON reached.relation = constraint_row.confrelid
                JOIN pg_class owner ON owner.oid = constraint_row.conrelid
                JOIN pg_class referenced ON referenced.oid = constraint_row.confrelid
                JOIN pg_attribute attribute ON attribute.attrelid = constraint_row.conrelid AND attribute.attnum = constraint_row.conkey[1]
                WHERE constraint_row.contype = 'f'
                  AND owner.relnamespace = 'public'::regnamespace
                  AND (owner.relname LIKE 'transcode\_%' OR owner.relname LIKE 'disc\_menu\_%'
                       OR referenced.relname LIKE 'transcode\_%' OR referenced.relname LIKE 'disc\_menu\_%')
                ORDER BY 1
                SQL,
        );

        // A control receipt is inserted only under its runtime row's lock, which the deletion
        // takes first, so the receipts need no lock of their own.
        self::assertSame([
            'disc_menu_sessions.owner_user_id c users',
            'transcode_control_receipts.session_id c transcode_sessions',
            'transcode_jobs.owner_user_id c users',
            'transcode_runtime_state.job_id c transcode_jobs',
            'transcode_runtime_state.session_id c transcode_sessions',
            'transcode_sessions.job_id c transcode_jobs',
            'transcode_sessions.user_id c users',
        ], $paths, 'A path from a user into a transcode table needs a place in TranscodeAccountDeletionLock.');
    }

    /**
     * A committed, enabled account.
     *
     * @return array{id: Uuid, email: string}
     */
    private function user(string $name): array
    {
        $id = Uuid::v4();
        $email = bin2hex(random_bytes(8)) . '@baander.app';
        $this->worker->executeStatement(
            'INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
            [$id->toString(), new PublicId()->toString(), $name, $email, 'test-only'],
        );

        return ['id' => $id, 'email' => $email];
    }

    /** The owner's committed job; the schema holds no videos, so it names a made-up one. */
    private function job(Uuid $owner): Uuid
    {
        $job = Uuid::v4();
        $this->worker->executeStatement(
            'INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, owner_user_id, request_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, now(), now())',
            [$job->toString(), new PublicId()->toString(), Uuid::v4()->toString(), 'p720', $owner->toString(), 'start-' . $job->toString()],
        );

        return $job;
    }

    /** The user's committed session on the job. */
    private function session(Uuid $user, Uuid $job, ?Uuid $session = null): Uuid
    {
        $session ??= Uuid::v4();
        $this->worker->executeStatement(
            'INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, created_at, updated_at) SELECT ?, ?, ?, id, video_id, now(), now() FROM transcode_jobs WHERE id = ?',
            [$session->toString(), new PublicId()->toString(), $user->toString(), $job->toString()],
        );

        return $session;
    }

    /**
     * Admits the job for execution through the session, as a start admits them.
     *
     * @return Uuid the session
     */
    private function admitted(Uuid $job, Uuid $session): Uuid
    {
        $this->worker->transactional(fn (): mixed => $this->runtime->admit($job, $session, 'start-' . $job->toString(), new DesiredTranscodeState(AudioProfile::streamingStereo()), deadlineSeconds: 60));

        return $session;
    }

    private function claim(Uuid $job, Uuid $session): TranscodeExecutionClaim
    {
        $claim = $this->runtime->claim($job, new MediaWorkerIdentity('baander.app:test', str_repeat('a', 32), 'media', 1), 60);
        self::assertNotNull($claim);
        self::assertTrue($claim->runtime->sessionId->equals($session));

        return $claim;
    }

    /** The player's committed open disc menu; the schema holds no videos, so it names a made-up one. */
    private function menu(Uuid $owner, Uuid $client, ?Uuid $menu = null): Uuid
    {
        $menu ??= Uuid::v4();
        $this->worker->executeStatement(
            <<<'SQL'
                INSERT INTO disc_menu_sessions (
                    id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs,
                    last_input_sequence, forwarded_input_sequence, client_read_at, idle_since, created_at, updated_at
                )
                VALUES (?, ?, ?, ?, ?, 'menu', 1, '{}', '[]', 0, 0, now(), now(), now(), now())
                SQL,
            [$menu->toString(), $owner->toString(), $client->toString(), Uuid::v4()->toString(), new PublicId()->toString()],
        );

        return $menu;
    }

    /** Inserts the player's new menu as DiscMenuSessionStore::open does, with a made-up video. */
    private function openMenu(Uuid $owner, Uuid $client): void
    {
        $this->worker->executeStatement(
            <<<'SQL'
                INSERT INTO disc_menu_sessions (
                    id, owner_user_id, client_id, video_id, video_public_id, status, revision, state, inputs,
                    last_input_sequence, forwarded_input_sequence, client_read_at, idle_since, created_at, updated_at
                )
                VALUES (?, ?, ?, ?, ?, 'preparing', 0, '{}', '[]', 0, 0,
                    CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                SQL,
            [Uuid::v4()->toString(), $owner->toString(), $client->toString(), Uuid::v4()->toString(), new PublicId()->toString()],
        );
    }

    /** @return list<Uuid> random IDs in the order PostgreSQL sorts uuid, as their strings sort */
    private static function ascending(int $count): array
    {
        $ids = array_map(static fn (): Uuid => Uuid::v4(), range(1, $count));
        usort($ids, static fn (Uuid $one, Uuid $other): int => strcmp($one->toString(), $other->toString()));

        return $ids;
    }

    /** Whether another transaction holds the row FOR UPDATE, the one mode FOR KEY SHARE waits for. */
    private function isLocked(string $table, string $key, Uuid $id): bool
    {
        try {
            $this->observer->fetchOne('SELECT 1 FROM ' . $table . ' WHERE ' . $key . ' = ? FOR KEY SHARE NOWAIT', [$id->toString()]);
        } catch (DriverException $refused) {
            if ($refused->getSQLState() === '55P03') {
                return true;
            }
            throw $refused;
        }

        return false;
    }

    /** @return list<string> the named parameters of the statement */
    private static function parameters(string $statement): array
    {
        preg_match_all('/:(\w+)/', $statement, $names);

        return $names[1];
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(string $command, string ...$arguments): array
    {
        $child = PartyDeletionRace::start($this->schema, $command, ...$arguments);
        $this->children[] = $child;

        return $child;
    }

    /**
     * Waits until the child waits on a lock, and answers the table and key of the row it waits on,
     * or the type of the lock when it holds no tuple lock while it waits.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    private function awaitWait(array $child): string
    {
        $deadline = microtime(true) + 5;
        while (true) {
            $this->observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            // A row lock's waiter holds the tuple lock on the row version it waits for. Each
            // reference to pg_locks reads the lock table anew, so one materialized read shows the
            // wait and its tuple lock together.
            $wait = $this->observer->fetchAssociative(
                <<<'SQL'
                    WITH locks AS MATERIALIZED (SELECT * FROM pg_locks)
                    SELECT waiting.locktype, relation.relname AS row_table, format('(%s,%s)', tuple.page, tuple.tuple) AS row_version
                    FROM pg_stat_activity activity
                    JOIN locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted
                    LEFT JOIN locks tuple ON tuple.pid = activity.pid AND tuple.locktype = 'tuple'
                    LEFT JOIN pg_class relation ON relation.oid = tuple.relation
                    WHERE activity.application_name = ?
                    LIMIT 1
                    SQL,
                [$child['application']],
            );
            if ($wait !== false && $wait['locktype'] !== 'advisory') {
                return $wait['row_table'] === null ? (string) $wait['locktype'] : $wait['row_table'] . ' ' . $this->observer->fetchOne(
                    'SELECT ' . ($wait['row_table'] === 'transcode_runtime_state' ? 'job_id' : 'id') . ' FROM ' . $wait['row_table'] . ' WHERE ctid = CAST(? AS tid)',
                    [$wait['row_version']],
                );
            }
            if (!proc_get_status($child['process'])['running']) {
                self::fail('The child finished without waiting on a lock: ' . $this->childOutput($child));
            }
            if (microtime(true) > $deadline) {
                self::fail('The child neither waited on a lock nor finished: ' . $this->childOutput($child));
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
        $deadline = microtime(true) + 15;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The child did not finish after the worker committed.');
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

    /** @return array{jobs: int, sessions: int, runtimes: int} the user's committed transcode rows */
    private function transcodesOf(Uuid $user, Uuid $job): array
    {
        return [
            'jobs' => (int) $this->observer->fetchOne('SELECT count(*) FROM transcode_jobs WHERE owner_user_id = ?', [$user->toString()]),
            'sessions' => (int) $this->observer->fetchOne('SELECT count(*) FROM transcode_sessions WHERE user_id = ?', [$user->toString()]),
            'runtimes' => (int) $this->observer->fetchOne('SELECT count(*) FROM transcode_runtime_state WHERE job_id = ?', [$job->toString()]),
        ];
    }
}
