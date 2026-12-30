<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support\LockOrder;

use App\Tests\Support\LockOrder\NewRows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NewRowsTest extends TestCase
{
    private NewRows $rows;

    protected function setUp(): void
    {
        $this->rows = new NewRows();
        self::assertSame([], $this->rows->named('INSERT INTO parties (id, host_id, state) VALUES (?, ?, CAST(? AS jsonb)), (?, ?, ?)', [1 => 'party', 2 => 'host', 3 => '{}', 4 => 'other', 5 => 'host', 6 => '{}']));
    }

    public function testAnInsertNamesTheColumnsThatReferToANewRow(): void
    {
        self::assertSame(['party_id'], $this->rows->named('INSERT INTO items (id, name, party_id, user_id) VALUES (:id, now(), CAST(:party AS uuid), :user)', ['id' => 'item', 'party' => 'other', ':user' => 'host']));
        self::assertSame(['item_id'], $this->rows->named('INSERT INTO votes (item_id) VALUES (?)', [1 => 'item']));
        self::assertSame(['item_id'], $this->rows->named('INSERT INTO votes (item_id, name, user_id) VALUES (?, ?, ?)', [1 => null, 2 => null, 3 => 'host']), 'NULL refers to no row.');
        self::assertSame([], $this->rows->named('INSERT INTO votes (item_id) VALUES (?), (?)', [1 => null, 2 => 'stored']), 'One of the rows refers to a stored one.');
    }

    public function testAnUpdateNamesItsOwnRowAndItsReferences(): void
    {
        self::assertSame(['item_id', 'where'], $this->rows->named('UPDATE x SET item_id = ?, n = n + 1 WHERE x.id = ?', [1 => 'party', 2 => 'other']));
        self::assertSame([], $this->rows->named('UPDATE x SET n = ? WHERE id = ?', [1 => 3, 2 => 'host']));
        self::assertSame(['where'], $this->rows->named('SELECT 1 FROM items t0 WHERE t0.party_id = ? FOR UPDATE', [1 => 'party']));
    }

    public function testAReferenceThatTheTextSetsToNullRefersToNoRow(): void
    {
        self::assertSame(['user_id'], $this->rows->named("UPDATE x SET state = 'done', user_id = NULL, note = NULL, n = n + 1 WHERE id = ?", [1 => 'host']));
        self::assertSame([], $this->rows->named('UPDATE x SET n = CASE WHEN user_id = NULL THEN 1 END WHERE id = ? AND user_id = NULL', [1 => 'host']));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function otherRows(): iterable
    {
        yield 'an inequality' => ['UPDATE devices SET n = 1 WHERE user_id = :old AND id != :new', []];
        yield 'a negated comparison' => ['UPDATE devices SET n = 1 WHERE user_id = :old AND NOT (id = :new)', []];
        yield 'a negation without parentheses' => ['UPDATE devices SET n = 1 WHERE user_id = :old AND NOT id = :new', []];
        yield 'an alternative' => ['DELETE FROM devices WHERE id = :new OR user_id = :old', []];
        yield 'a subquery' => ['DELETE FROM loves moved WHERE moved.song_id = :old AND EXISTS (SELECT 1 FROM loves kept WHERE kept.song_id = :new)', []];
        yield 'an assignment after a common table expression' => ['WITH plays AS (SELECT id FROM plays WHERE song_id = :old) UPDATE plays SET song_id = :new FROM plays p WHERE p.id = plays.id', []];
        yield 'another table' => ['UPDATE loves SET n = 1 FROM devices WHERE devices.id = :new AND devices.id = loves.device_id', []];
        yield 'a column that can be another table\'s' => ['SELECT 1 FROM loves l JOIN devices d ON d.id = l.device_id WHERE device_id = :new FOR UPDATE OF l', []];
        yield 'an assigned expression' => ['UPDATE loves SET n = CASE WHEN song_id = :new THEN 1 END WHERE user_id = :old', []];
        yield 'its own row in a join' => ['SELECT 1 FROM loves AS l JOIN devices d ON d.id = l.device_id WHERE l.id = CAST(:new AS uuid) FOR UPDATE OF l', ['where']];
        yield 'an assignment beside another condition' => ['UPDATE loves l SET song_id = :new WHERE l.song_id = :old', ['song_id']];
    }

    /** @param list<string> $named */
    #[DataProvider('otherRows')]
    public function testOnlyAConditionOnTheTablesOwnColumnsNamesNewRows(string $sql, array $named): void
    {
        self::assertSame($named, $this->rows->named($sql, ['old' => 'stored', 'new' => 'other']));
    }

    public function testAnUpsertUnderAKeyThatNamesANewRowFindsNoStoredRow(): void
    {
        $upsert = 'INSERT INTO states (party_id, item_id) VALUES (?, ?) ON CONFLICT (party_id) DO UPDATE SET item_id = EXCLUDED.item_id';

        self::assertSame(['party_id', 'where'], $this->rows->named($upsert, [1 => 'party', 2 => 'item']));
        self::assertSame(['item_id'], $this->rows->named($upsert, [1 => 'stored', 2 => 'other']));
    }

    public function testAnInsertThatCanFindARowCreatesNone(): void
    {
        $this->rows->named('INSERT INTO people (id) VALUES (?) ON CONFLICT DO NOTHING', [1 => 'person']);

        self::assertSame([], $this->rows->named('DELETE FROM people WHERE id = ?', [1 => 'person']));
    }
}
