<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

use Doctrine\DBAL\Connection;

/**
 * What a write locks beyond the rows it names, from the foreign keys, unique indexes and triggers of the schema.
 *
 * @phpstan-type ForeignKey array{child: string, columns: list<string>, parent: string, action: string}
 * @phpstan-type Trigger array{table: string, function: string, events: list<string>, columns: list<string>}
 */
final class SchemaLocks
{
    /** @var array<string, list<ForeignKey>> */
    private array $parents = [];
    /** @var array<string, list<ForeignKey>> */
    private array $children = [];
    /** @var array<string, list<Trigger>> */
    private array $triggers = [];
    /** @var array<string, array<string, list<string>>> by the table a DELETE names */
    private array $after = [];

    /**
     * @param array<string, list<string>> $tables the columns of plain unique indexes by table
     * @param list<ForeignKey> $foreignKeys with pg_constraint's letter for the delete action
     * @param list<Trigger> $triggers in the order of their names, with the columns of UPDATE OF, or none for every column
     * @param array<string, array<string, LockMode>> $functions
     */
    public function __construct(
        private readonly array $tables,
        array $foreignKeys,
        array $triggers,
        private readonly array $functions = TriggerLocks::BY_FUNCTION,
    ) {
        foreach ($foreignKeys as $key) {
            $this->parents[$key['child']][] = $key;
            $this->children[$key['parent']][] = $key;
        }
        foreach ($triggers as $trigger) {
            if (!isset($functions[$trigger['function']])) {
                throw new \LogicException(sprintf(
                    'The trigger function %s of %s is missing from %s. Name the tables whose rows it locks there.',
                    $trigger['function'],
                    $trigger['table'],
                    TriggerLocks::class,
                ));
            }
            $this->triggers[$trigger['table']][] = $trigger;
        }
    }

    public static function fromDatabase(Connection $connection): self
    {
        $unique = [];
        foreach ($connection->fetchAllAssociative(<<<'SQL'
            SELECT c.relname AS table, a.attname AS column
              FROM pg_class c
              LEFT JOIN pg_index i ON i.indrelid = c.oid AND i.indisunique AND i.indpred IS NULL AND i.indexprs IS NULL
              LEFT JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = ANY (i.indkey)
             WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p')
             GROUP BY 1, 2
             ORDER BY 1, 2
            SQL) as $row) {
            $unique[$row['table']] = [...$unique[$row['table']] ?? [], ...array_filter([$row['column']], is_string(...))];
        }
        $names = static fn (string $list): array => $list === '' ? [] : explode(',', $list);
        $foreignKeys = array_map(static fn (array $row): array => [
            'child' => $row['child'],
            'columns' => $names($row['columns']),
            'parent' => $row['parent'],
            'action' => $row['action'],
        ], $connection->fetchAllAssociative(<<<'SQL'
            SELECT child.relname AS child, parent.relname AS parent, k.confdeltype::text AS action,
                   (SELECT string_agg(a.attname, ',' ORDER BY a.attnum) FROM pg_attribute a WHERE a.attrelid = k.conrelid AND a.attnum = ANY (k.conkey)) AS columns
              FROM pg_constraint k
              JOIN pg_class child ON child.oid = k.conrelid
              JOIN pg_class parent ON parent.oid = k.confrelid
             WHERE k.contype = 'f' AND k.connamespace = 'public'::regnamespace
             ORDER BY k.conname
            SQL));
        // tgtype holds the events as bits: 4 for INSERT, 8 for DELETE and 16 for UPDATE.
        $triggers = array_map(static fn (array $row): array => [
            'table' => $row['table'],
            'function' => $row['function'],
            'events' => array_keys(array_filter(['INSERT' => 4, 'DELETE' => 8, 'UPDATE' => 16], static fn (int $bit): bool => ($row['type'] & $bit) !== 0)),
            'columns' => $names($row['columns']),
        ], $connection->fetchAllAssociative(<<<'SQL'
            SELECT c.relname AS table, p.proname AS function, t.tgtype AS type,
                   coalesce((SELECT string_agg(a.attname, ',' ORDER BY a.attnum) FROM pg_attribute a WHERE a.attrelid = t.tgrelid AND a.attnum = ANY (t.tgattr)), '') AS columns
              FROM pg_trigger t
              JOIN pg_class c ON c.oid = t.tgrelid
              JOIN pg_proc p ON p.oid = t.tgfoid
             WHERE NOT t.tgisinternal AND c.relnamespace = 'public'::regnamespace
             ORDER BY t.tgname, c.relname
            SQL));

        return new self($unique, $foreignKeys, $triggers);
    }

    public function knows(string $table): bool
    {
        return isset($this->tables[$table]);
    }

    /**
     * @param list<string> $new the columns that refer to rows this transaction inserted, or to none
     * @param bool $own whether this transaction inserted the rows the statement names
     * @param bool $again whether it updated rows of the table before; PostgreSQL then checks every foreign key of the row
     * @return list<LockStep>
     */
    public function steps(TableAccess $access, array $new = [], bool $own = false, bool $again = false): array
    {
        $table = $access->table;
        if ($access->mode !== null) {
            return $own ? [] : [new LockStep('SELECT ' . $table, [$table => $access->mode], $access->waits)];
        }
        $columns = $access->columns;
        $locks = match ($access->verb) {
            // No other transaction waits for a new row except through a unique key.
            'INSERT' => [$this->referenced($table, $columns, $new), ...$this->triggered($table, 'INSERT')],
            // The names of foreign key triggers sort before those of the schema's own triggers.
            'UPDATE' => [
                $own ? [] : [$table => $this->updateMode($table, $columns ?? [])],
                $this->referenced($table, $again && !$own ? null : $columns, $new),
                ...$this->triggered($table, 'UPDATE', $columns ?? []),
            ],
            default => $own ? [] : [[$table => LockMode::Update], $this->deleted($table), ...$this->triggered($table, 'DELETE')],
        };

        return $locks
            |> array_filter(...)
            |> (fn (array $locks): array => array_map(fn (array $step): LockStep => new LockStep(
                $access->verb . ' ' . $table,
                $step,
                after: count($step) > 1 && $access->verb === 'DELETE' ? $this->after($table) : [],
            ), $locks))
            |> array_values(...);
    }

    /**
     * The tables whose rows belong to a row of this table: those its ON DELETE CASCADE reaches. A lock of a name keeps
     * two transactions apart for the rows of every table.
     *
     * @return list<string>
     */
    public function owned(string $table): array
    {
        if (!$this->knows($table)) {
            return array_keys($this->tables);
        }
        $owned = [];
        $open = [$table];
        while (($parent = array_pop($open)) !== null) {
            foreach ($this->children[$parent] ?? [] as $key) {
                if ($key['action'] === 'c' && !isset($owned[$key['child']])) {
                    $owned[$key['child']] = true;
                    $open[] = $key['child'];
                }
            }
        }
        unset($owned[$table]);
        ksort($owned);

        return array_keys($owned);
    }

    /**
     * The tables a DELETE has to lock before each table its cascades reach: those on every path to it. A foreign key
     * acts on the rows below a row after that row is deleted.
     *
     * @return array<string, list<string>>
     */
    private function after(string $table): array
    {
        if (isset($this->after[$table])) {
            return $this->after[$table];
        }
        $reached = $this->reached($table);
        // A trigger can lock a row on another path.
        $triggered = array_merge(...array_values($this->functions));
        $after = [];
        foreach (array_keys($reached) as $before) {
            foreach (array_keys(array_diff_key($reached, $this->reached($table, $before), $triggered, [$before => true])) as $below) {
                $after[$below][] = $before;
            }
        }

        return $this->after[$table] = $after;
    }

    /**
     * The tables whose rows go or lose a reference with a row of this table, without the paths through another.
     *
     * @return array<string, true>
     */
    private function reached(string $table, ?string $without = null): array
    {
        $reached = [];
        $deleted = [];
        $open = [$table];
        while (($parent = array_pop($open)) !== null) {
            foreach ($this->children[$parent] ?? [] as $key) {
                $child = $key['child'];
                if ($child === $without || !in_array($key['action'], ['c', 'n', 'd'], true)) {
                    continue;
                }
                $reached[$child] = true;
                if ($key['action'] === 'c' && !isset($deleted[$child])) {
                    $deleted[$child] = true;
                    $open[] = $child;
                }
            }
        }

        return $reached;
    }

    /** @param list<string> $columns */
    private function updateMode(string $table, array $columns): LockMode
    {
        return array_intersect($columns, $this->tables[$table]) === [] ? LockMode::NoKeyUpdate : LockMode::Update;
    }

    /**
     * @param list<string>|null $columns null for every column
     * @param list<string> $new
     * @return array<string, LockMode>
     */
    private function referenced(string $table, ?array $columns, array $new): array
    {
        $locks = [];
        foreach ($this->parents[$table] ?? [] as $key) {
            if (($columns === null || array_intersect($columns, $key['columns']) !== []) && array_intersect($new, $key['columns']) === []) {
                $locks[$key['parent']] = LockMode::KeyShare;
            }
        }

        return $locks;
    }

    /**
     * One lock after the other, as each trigger function takes them.
     *
     * @param list<string> $columns
     * @return list<array<string, LockMode>>
     */
    private function triggered(string $table, string $event, array $columns = []): array
    {
        $locks = [];
        foreach ($this->triggers[$table] ?? [] as $trigger) {
            $changes = TriggerLocks::CHANGES[$trigger['function'] . ' ' . $table] ?? $trigger['columns'];
            if (in_array($event, $trigger['events'], true) && ($event !== 'UPDATE' || $changes === [] || array_intersect($columns, $changes) !== [])) {
                foreach ($this->functions[$trigger['function'] . ' ' . $table] ?? $this->functions[$trigger['function']] as $locked => $mode) {
                    $locks[] = [$locked => $mode];
                }
            }
        }

        return $locks;
    }

    /**
     * What the foreign keys to a deleted row and to the rows its cascades delete lock, with the triggers they fire.
     *
     * @return array<string, LockMode>
     */
    private function deleted(string $table): array
    {
        $locks = [];
        foreach ([$table, ...$this->owned($table)] as $parent) {
            foreach ($this->children[$parent] ?? [] as $key) {
                $child = $key['child'];
                array_push($locks, ...match ($key['action']) {
                    'c' => [[$child => LockMode::Update], ...$this->triggered($child, 'DELETE')],
                    'n', 'd' => [[$child => $this->updateMode($child, $key['columns'])], ...$this->triggered($child, 'UPDATE', $key['columns'])],
                    // NO ACTION and RESTRICT fail when they find a row, so a deletion that commits locked none.
                    default => [],
                });
            }
        }

        return array_diff_key(self::strongest(...$locks), [$table => true]);
    }

    /**
     * @param array<string, LockMode> ...$sets
     * @return array<string, LockMode>
     */
    private static function strongest(array ...$sets): array
    {
        $locks = [];
        foreach ($sets as $set) {
            foreach ($set as $table => $mode) {
                $locks[$table] = LockMode::stronger($locks[$table] ?? null, $mode);
            }
        }

        return $locks;
    }
}
