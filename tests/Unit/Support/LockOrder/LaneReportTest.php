<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support\LockOrder;

use App\Tests\Support\LockOrder\LaneReport;
use App\Tests\Support\LockOrder\LockMode;
use App\Tests\Support\LockOrder\SchemaLocks;
use PHPUnit\Framework\TestCase;

/** The schema of these tests: marks and grants belong to users, grants also to sessions, and rooms lose their host. */
final class LaneReportTest extends TestCase
{
    public function testAnUpdateLocksTheParentsOfTheColumnsItSets(): void
    {
        self::assertSame(
            [['marks' => 'FOR NO KEY UPDATE'], ['marks' => 'FOR NO KEY UPDATE'], ['users' => 'FOR KEY SHARE'], ['marks' => 'FOR NO KEY UPDATE'], ['episodes' => 'FOR KEY SHARE']],
            [...self::locks('UPDATE marks SET note = 1'), ...self::locks('UPDATE marks SET user_id = ?'), ...self::locks('UPDATE marks SET episode_id = ?')],
        );
    }

    public function testASecondUpdateChecksEveryForeignKeyOfTheRowAgain(): void
    {
        self::assertSame(
            [['marks' => 'FOR NO KEY UPDATE'], ['users' => 'FOR KEY SHARE', 'episodes' => 'FOR KEY SHARE']],
            self::locks('UPDATE marks SET note = 1', 'UPDATE marks SET note = 2'),
        );
    }

    public function testASecondUpdateThatClearsAReferenceDoesNotLockItsParent(): void
    {
        $steps = self::report()->steps([['UPDATE marks SET note = 1', []], ['UPDATE marks SET user_id = NULL', ['user_id']]]);

        self::assertSame([['marks' => 'FOR NO KEY UPDATE'], ['episodes' => 'FOR KEY SHARE']], array_column($steps, 'locks'));
    }

    public function testAnUpdateOfAUniqueColumnTakesTheStrongerMode(): void
    {
        self::assertSame([['users' => 'FOR NO KEY UPDATE'], ['users' => 'FOR UPDATE']], self::locks('UPDATE users SET name = ?', 'UPDATE users SET email = ?', 'UPDATE users SET email = ?'));
    }

    public function testAnInsertLocksItsParentsAndNotItsOwnRow(): void
    {
        self::assertSame([['users' => 'FOR KEY SHARE', 'episodes' => 'FOR KEY SHARE']], self::locks('INSERT INTO marks (id, user_id, episode_id) VALUES (1, 2, 3)'));
        self::assertSame([['users' => 'FOR KEY SHARE']], self::locks('INSERT INTO marks (id, user_id) VALUES (1, 2)'));
    }

    public function testRowsTheTransactionInsertedAreNotLocked(): void
    {
        $insert = 'INSERT INTO marks (id, user_id, episode_id) VALUES (?, ?, ?)';

        self::assertSame([['episodes' => 'FOR KEY SHARE']], array_column(self::report()->steps([[$insert, ['user_id']]]), 'locks'));
        self::assertSame([], self::report()->steps([['SELECT id FROM users WHERE id = ? FOR UPDATE', ['where']], ['DELETE FROM users WHERE id = ?', ['where']]]));
        self::assertSame([['users' => 'FOR KEY SHARE']], array_column(self::report()->steps([['UPDATE marks SET user_id = ? WHERE id = ?', ['where']]]), 'locks'));
    }

    public function testAnUpsertOfOneRowDoesNotHoldTheStoredRowWithItsParents(): void
    {
        $steps = self::report()->steps([['INSERT INTO marks (id, user_id) VALUES (?, ?) ON CONFLICT (id) DO UPDATE SET note = 1', []]]);

        self::assertSame([['marks' => 'FOR NO KEY UPDATE'], ['users' => 'FOR KEY SHARE']], array_column($steps, 'locks'));
        self::assertSame([[], ['marks']], array_column($steps, 'without'));
    }

    public function testADeleteLocksWhatItsCascadesReachAtOnce(): void
    {
        $steps = self::report()->steps([['DELETE FROM users WHERE id = ?', []]]);

        self::assertSame(['users' => 'FOR UPDATE'], $steps[0]['locks']);
        ksort($steps[1]['locks']);
        self::assertSame(
            ['counts' => 'FOR NO KEY UPDATE', 'grants' => 'FOR UPDATE', 'marks' => 'FOR UPDATE', 'rooms' => 'FOR NO KEY UPDATE', 'sessions' => 'FOR UPDATE'],
            $steps[1]['locks'],
        );
        self::assertCount(2, $steps);
        self::assertSame('DELETE users', $steps[1]['source']);
        self::assertSame(['grants' => ['sessions']], $steps[1]['after'], 'Only the deletion of a session reaches its grants, while a trigger can lock the counts at any time.');
    }

    public function testATriggerLocksOnItsEventAndColumns(): void
    {
        self::assertSame([['episodes' => 'FOR NO KEY UPDATE']], self::locks('UPDATE episodes SET title = ?'));
        self::assertSame([['episodes' => 'FOR NO KEY UPDATE'], ['counts' => 'FOR NO KEY UPDATE']], self::locks('UPDATE episodes SET retired = ?'));
    }

    public function testATriggerFunctionWithoutAnEntryIsRefused(): void
    {
        $this->expectExceptionMessage('The trigger function count_marks of marks is missing');
        new SchemaLocks(['marks' => []], [], [['table' => 'marks', 'function' => 'count_marks', 'events' => ['INSERT'], 'columns' => []]], []);
    }

    public function testAReportedStatementLeavesOutALongSelectList(): void
    {
        $columns = implode(', ', array_fill(0, 9, 't0.column'));
        $statements = array_map(static fn (string $sql): array => [$sql, []], [
            'SELECT ' . $columns . ' FROM users t0 WHERE t0.id IN (SELECT user_id FROM marks) FOR UPDATE',
            "SELECT id\n  FROM marks WHERE user_id = ? OR episode_id IN (SELECT id FROM episodes) FOR UPDATE",
        ]);

        self::assertSame([
            'SELECT … FROM users t0 WHERE t0.id IN (SELECT user_id FROM marks) FOR UPDATE',
            'SELECT id FROM marks WHERE user_id = ? OR episode_id IN (SELECT id FROM episodes) FOR UPDATE',
        ], array_column(self::report()->steps($statements), 'statement'));
    }

    public function testALockHeldInTheSameOrAStrongerModeIsNotTakenAgain(): void
    {
        self::assertSame(
            [['marks' => 'FOR SHARE'], ['users' => 'FOR UPDATE'], ['marks' => 'FOR UPDATE']],
            self::locks('SELECT 1 FROM marks FOR SHARE', 'SELECT 1 FROM users FOR UPDATE', 'SELECT 1 FROM marks FOR KEY SHARE', 'SELECT 1 FROM marks FOR UPDATE'),
        );
    }

    public function testALockOfANameKeepsTheRowsOfEveryTableApart(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lock-orders');
        self::assertIsString($file);
        $statements = ["SELECT pg_advisory_xact_lock(hashtextextended('deletions', 1))", 'DELETE FROM notes WHERE id = 1'];
        file_put_contents($file, json_encode(['opener' => 'App\A::run', 'statements' => array_map(static fn (string $sql): array => [$sql, []], $statements)], JSON_THROW_ON_ERROR) . "\n");

        try {
            $report = self::report()->build([$file]);
        } finally {
            unlink($file);
        }

        self::assertSame([["'deletions'" => 'FOR UPDATE'], ['notes' => 'FOR UPDATE']], array_column($report['orders'][0]['steps'], 'locks'));
        self::assertSame(["'deletions'" => ['users', 'marks', 'grants', 'sessions', 'rooms', 'episodes', 'counts', 'notes']], $report['owned']);
    }

    public function testAReportHoldsEachOrderOnceAndNamesWhatItCouldNotRead(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lock-orders');
        self::assertIsString($file);
        $line = static fn (string $opener, string ...$statements): string => json_encode(['opener' => $opener, 'statements' => array_map(static fn (string $sql): array => [$sql, []], $statements)], JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($file, implode('', [
            $line('App\A::run', 'DELETE FROM marks WHERE id = 1', 'UPDATE users SET name = 1'),
            $line('App\A::run', 'DELETE FROM marks WHERE id = 2', 'UPDATE users SET name = 2'),
            $line('App\B::run', 'DELETE FROM marks WHERE id = 1', 'UPDATE users SET name = 1'),
            $line('App\C::run', 'UPDATE users SET name = 1', 'DELETE FROM scratch', 'EXPLAIN DELETE FROM users'),
        ]));

        try {
            $report = self::report()->build([$file]);
        } finally {
            unlink($file);
        }

        self::assertSame(['App\A::run', 'App\B::run'], array_column($report['orders'], 'opener'));
        self::assertSame(['users' => ['grants', 'marks', 'sessions']], $report['owned']);
        self::assertSame(['DELETE FROM scratch' => 'no table of the migrated schema: scratch', 'EXPLAIN DELETE FROM users' => 'no statement this reader knows'], $report['unread']);
    }

    /** @return list<array<string, string>> */
    private static function locks(string ...$statements): array
    {
        $read = array_map(static fn (string $sql): array => [$sql, []], array_values($statements));

        return array_column(self::report()->steps($read), 'locks');
    }

    private static function report(): LaneReport
    {
        $key = static fn (string $child, string $column, string $parent, string $action = 'c'): array => ['child' => $child, 'columns' => [$column], 'parent' => $parent, 'action' => $action];

        return new LaneReport(new SchemaLocks(
            ['users' => ['email', 'id'], 'marks' => ['id'], 'grants' => ['id'], 'sessions' => ['id'], 'rooms' => ['id'], 'episodes' => ['id'], 'counts' => ['id'], 'notes' => ['id']],
            [
                $key('marks', 'user_id', 'users'),
                $key('marks', 'episode_id', 'episodes', 'n'),
                $key('sessions', 'user_id', 'users'),
                $key('grants', 'session_id', 'sessions'),
                $key('rooms', 'host_id', 'users', 'n'),
                $key('notes', 'room_id', 'rooms'),
                $key('notes', 'user_id', 'users', 'a'),
            ],
            [
                ['table' => 'episodes', 'function' => 'count_episodes', 'events' => ['UPDATE'], 'columns' => ['retired']],
                ['table' => 'marks', 'function' => 'count_episodes', 'events' => ['DELETE'], 'columns' => []],
            ],
            ['count_episodes' => ['counts' => LockMode::NoKeyUpdate]],
        ));
    }
}
