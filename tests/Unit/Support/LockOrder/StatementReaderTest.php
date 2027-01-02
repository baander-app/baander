<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support\LockOrder;

use App\Tests\Support\LockOrder\LockMode;
use App\Tests\Support\LockOrder\StatementReader;
use App\Tests\Support\LockOrder\TableAccess;
use App\Tests\Support\LockOrder\UnreadableStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementReaderTest extends TestCase
{
    /** @return iterable<string, array{string, list<TableAccess>}> */
    public static function statements(): iterable
    {
        yield 'an ORM lock with an alias' => [
            'SELECT t0.id AS id_1, t0.watched_at AS watched_at_2 FROM watched_marks t0 WHERE t0.id = ? FOR UPDATE',
            [TableAccess::lock('watched_marks', LockMode::Update)],
        ];
        yield 'an exclusive lock of a name' => [
            "SELECT pg_advisory_xact_lock(hashtextextended('deletions', 20270101180000))",
            [TableAccess::named('deletions', LockMode::Update)],
        ];
        yield 'a shared lock of a name' => [
            "SELECT pg_advisory_xact_lock_shared(hashtextextended('deletions', 20270101180000))",
            [TableAccess::named('deletions', LockMode::Share)],
        ];
        yield 'a lock of a key that is not always the same' => ['SELECT pg_advisory_xact_lock(hashtextextended(:library, 1))', []];
        yield 'each mode' => [
            'SELECT 1 FROM (SELECT id FROM a FOR KEY SHARE) x, (SELECT id FROM b FOR SHARE) y, (SELECT id FROM c FOR NO KEY UPDATE) z',
            [TableAccess::lock('a', LockMode::KeyShare), TableAccess::lock('b', LockMode::Share), TableAccess::lock('c', LockMode::NoKeyUpdate)],
        ];
        yield 'a join without OF locks every table, but no function or expression' => [
            'WITH named AS (SELECT 1 AS id) SELECT 1 FROM named JOIN public.songs s ON s.id = named.id, unnest(ARRAY[1]) i, "albums" FOR UPDATE',
            [TableAccess::lock('songs', LockMode::Update), TableAccess::lock('albums', LockMode::Update)],
        ];
        yield 'FOR UPDATE OF' => [
            'SELECT 1 FROM video_placements AS p JOIN videos v ON v.id = p.video_id JOIN libraries ON TRUE ORDER BY p.id FOR UPDATE OF p FOR SHARE OF v, libraries NOWAIT',
            [TableAccess::lock('video_placements', LockMode::Update), TableAccess::lock('videos', LockMode::Share, false), TableAccess::lock('libraries', LockMode::Share, false)],
        ];
        yield 'words in literals, comments and functions lock nothing' => [
            "SELECT substring(name FOR 3), 'it''s FOR UPDATE', \$x\$ DELETE FROM a \$x\$ /* FOR SHARE */ FROM users WHERE a IS DISTINCT FROM b -- FOR UPDATE",
            [],
        ];
        yield 'an expression that deletes, before the statement around it' => [
            'WITH gone AS MATERIALIZED (DELETE FROM a WHERE id IN (SELECT id FROM b ORDER BY id FOR UPDATE SKIP LOCKED) RETURNING id) INSERT INTO a (id) SELECT id FROM gone',
            [TableAccess::lock('b', LockMode::Update, false), TableAccess::delete('a'), TableAccess::insert('a', ['id'])],
        ];
        yield 'an expression whose rows are counted ends before the statement around it begins' => [
            'WITH added AS (INSERT INTO a (id) VALUES (1) RETURNING 1) DELETE FROM b WHERE id = 1 AND (SELECT count(*) FROM added) >= 0',
            [TableAccess::insert('a', ['id']), TableAccess::delete('b')],
        ];
        yield 'the statements of one message' => [
            "SET LOCAL lock_timeout = '1s'; SELECT 1 FROM a FOR SHARE; DELETE FROM b;",
            [TableAccess::lock('a', LockMode::Share), TableAccess::delete('b')],
        ];
        yield 'a lock of one table beside a subquery' => [
            'SELECT 1 FROM songs s JOIN LATERAL (SELECT 1 FROM artists) q ON TRUE FOR UPDATE OF s',
            [TableAccess::lock('songs', LockMode::Update)],
        ];
        yield 'an expression named like the table it reads' => [
            'WITH users AS (SELECT id FROM users FOR SHARE) SELECT id FROM users FOR UPDATE',
            [TableAccess::lock('users', LockMode::Share)],
        ];
        yield 'an update of several columns' => [
            'UPDATE ONLY users u SET "limit" = CASE WHEN a IS DISTINCT FROM b THEN 1 ELSE 2 END, (c, d) = (SELECT 1, 2), offset = ?::int FROM x WHERE x.id = u.id RETURNING u.id',
            [TableAccess::update('users', ['limit', 'c', 'd', 'offset'])],
        ];
        yield 'an insert' => [
            'INSERT INTO resume_positions (id, user_id) VALUES (?, ?), (?, ?)',
            [TableAccess::insert('resume_positions', ['id', 'user_id'])],
        ];
        yield 'an insert that ignores a conflict' => [
            'INSERT INTO watched_mark_moves (operation_id) VALUES (?) ON CONFLICT (operation_id) DO NOTHING',
            [TableAccess::insert('watched_mark_moves', ['operation_id'])],
        ];
        yield 'an insert that updates on a conflict' => [
            'INSERT INTO a AS held (id, b_id) SELECT id, b_id FROM b WHERE id = ? FOR KEY SHARE ON CONFLICT (id) DO UPDATE SET b_id = EXCLUDED.b_id WHERE held.x < 3 RETURNING id',
            [TableAccess::lock('b', LockMode::KeyShare), TableAccess::update('a', ['b_id']), TableAccess::insert('a', ['id', 'b_id'])],
        ];
        yield 'an upsert of one row either updates or inserts' => [
            'INSERT INTO a (id) VALUES (?) ON CONFLICT (id) DO UPDATE SET n = 1',
            [TableAccess::update('a', ['n']), TableAccess::insert('a', ['id'], true)],
        ];
        yield 'an upsert of one selected row' => [
            'INSERT INTO a (id) SELECT ? WHERE EXISTS (SELECT 1 FROM b) ON CONFLICT (id) DO UPDATE SET n = 1',
            [TableAccess::update('a', ['n']), TableAccess::insert('a', ['id'], true)],
        ];
        yield 'an upsert of several rows can do both' => [
            'INSERT INTO a (id) VALUES (?), (?) ON CONFLICT (id) DO UPDATE SET n = 1',
            [TableAccess::update('a', ['n']), TableAccess::insert('a', ['id'])],
        ];
        yield 'a merge' => [
            'MERGE INTO states AS held USING (VALUES (1)) AS claim (id) ON held.id = claim.id WHEN MATCHED AND held.x IS NULL THEN DELETE WHEN MATCHED THEN UPDATE SET due_at = NULL, claim_id = NULL WHEN NOT MATCHED THEN INSERT (id) VALUES (claim.id)',
            [TableAccess::delete('states'), TableAccess::update('states', ['due_at', 'claim_id']), TableAccess::insert('states', ['id'])],
        ];
        yield 'a lock on a whole table' => ['LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE', []];
    }

    /** @param list<TableAccess> $accesses */
    #[DataProvider('statements')]
    public function testReadsTheTablesOfAStatement(string $sql, array $accesses): void
    {
        self::assertEquals($accesses, StatementReader::read($sql));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'an unknown statement' => ['EXPLAIN DELETE FROM users'];
        yield 'an open parenthesis' => ['DELETE FROM users WHERE (id = 1'];
        yield 'OF without its table' => ['SELECT 1 FROM users FOR UPDATE OF u'];
        yield 'an UPDATE without SET' => ['UPDATE users'];
        yield 'a lock that reaches into a subquery' => ['SELECT * FROM (SELECT id FROM users) s FOR UPDATE'];
        yield 'a lock of a subquery by name' => ['SELECT * FROM users u, (SELECT id FROM songs) s FOR UPDATE OF s'];
        yield 'an expression that writes beside another written table' => ['WITH gone AS (DELETE FROM a RETURNING id) UPDATE c SET n = 1 FROM gone WHERE gone.id = c.id'];
    }

    #[DataProvider('unreadable')]
    public function testRefusesWhatItCannotRead(string $sql): void
    {
        $this->expectException(UnreadableStatement::class);
        StatementReader::read($sql);
    }

    public function testStatementsThatLockNoRowsAreLeftOut(): void
    {
        self::assertFalse(StatementReader::locksRows('SELECT updated_at FROM users WHERE deleted_at IS NULL'));
        self::assertTrue(StatementReader::locksRows("SELECT id FROM users\nfor share"));
        self::assertTrue(StatementReader::locksRows("SELECT pg_advisory_xact_lock_shared(hashtextextended('deletions', 1))"));
    }
}
