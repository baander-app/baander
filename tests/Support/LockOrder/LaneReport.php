<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

/**
 * Turns the statements a lane recorded into lock orders.
 *
 * @phpstan-type Step array{source: string, locks: array<string, string>, waits: bool, without: list<string>, after: array<string, list<string>>, statement: string}
 * @phpstan-type Order array{opener: string, steps: list<Step>}
 */
final class LaneReport
{
    /** @var array<string, list<TableAccess>> by statement text */
    private array $read = [];

    /** @var array<string, string> the reason by statement text */
    private array $unread = [];

    public function __construct(private readonly SchemaLocks $schema)
    {
    }

    /** @return list<string> the files with records */
    public static function records(string $directory): array
    {
        $files = glob($directory . '/*.jsonl');

        return $files === false ? [] : $files;
    }

    /**
     * @param list<string> $files
     * @return array{orders: list<Order>, owned: array<string, list<string>>, unread: array<string, string>}
     */
    public function build(array $files): array
    {
        $orders = [];
        $lines = [];
        foreach ($files as $file) {
            foreach (new \SplFileObject($file) as $line) {
                if (!is_string($line) || trim($line) === '' || isset($lines[$key = hash('xxh128', $line)])) {
                    continue;
                }
                $lines[$key] = true;
                $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $order = ['opener' => $record['opener'], 'steps' => $this->steps($record['statements'])];
                // Rows of one table have no order between tables.
                if (count(self::tables($order['steps'])) > 1) {
                    $orders[json_encode([$order['opener'], array_map(static fn (array $step): array => array_diff_key($step, ['statement' => true]), $order['steps'])], JSON_THROW_ON_ERROR)] ??= $order;
                }
            }
        }
        ksort($orders);
        $tables = [];
        foreach ($orders as $order) {
            $tables += self::tables($order['steps']);
        }
        ksort($tables);
        $owned = array_keys($tables)
            |> (static fn (array $names): array => array_combine($names, $names))
            |> (fn (array $names): array => array_map($this->schema->owned(...), $names))
            |> array_filter(...);
        ksort($this->unread);

        return ['orders' => array_values($orders), 'owned' => $owned, 'unread' => $this->unread];
    }

    /**
     * The locks of a transaction in the order it first took them, or took them in a stronger mode.
     *
     * @param list<array{string, list<string>}> $statements each with what NewRows::named() says about it
     * @return list<Step>
     */
    public function steps(array $statements): array
    {
        $held = [];
        $written = [];
        $steps = [];
        foreach ($statements as [$sql, $new]) {
            $accesses = $this->read($sql);
            // The condition and the assignments are those of the outer statement, which comes last.
            $outer = array_column($accesses, 'verb') === ['UPDATE', 'INSERT'] ? 0 : count($accesses) - 1;
            $before = $held;
            foreach ($accesses as $index => $access) {
                $named = $index >= $outer ? $new : [];
                $own = in_array('where', $named, true);
                // A row that is written holds no stored one, and a stored one has its foreign keys.
                $without = $access->instead ? array_keys(array_diff_key($held, $before)) : [];
                $again = $access->verb === 'UPDATE' && isset($written[$access->table]);
                $written += $access->verb === 'UPDATE' && !$own ? [$access->table => true] : [];
                foreach ($this->schema->steps($access, $named, $own, $again) as $step) {
                    $locks = array_filter($step->locks, static fn (LockMode $mode, string $table): bool => $mode->value > ($held[$table] ?? 0), ARRAY_FILTER_USE_BOTH);
                    if ($locks === []) {
                        continue;
                    }
                    foreach ($locks as $table => $mode) {
                        $held[$table] = $mode->value;
                    }
                    $steps[] = [
                        'source' => $step->source,
                        'locks' => array_map(static fn (LockMode $mode): string => $mode->sql(), $locks),
                        'waits' => $step->waits,
                        'without' => $without,
                        'after' => array_intersect_key($step->after, $locks),
                        'statement' => self::shortened($sql),
                    ];
                }
            }
        }

        return $steps;
    }

    /**
     * @param list<Step> $steps
     * @return array<string, string>
     */
    private static function tables(array $steps): array
    {
        return array_merge(...array_column($steps, 'locks'));
    }

    /** @return list<TableAccess> */
    private function read(string $sql): array
    {
        if (isset($this->read[$sql])) {
            return $this->read[$sql];
        }
        try {
            $accesses = StatementReader::read($sql);
            foreach ($accesses as $access) {
                if (!$access->isNamed() && !$this->schema->knows($access->table)) {
                    throw new UnreadableStatement('no table of the migrated schema: ' . $access->table);
                }
            }
        } catch (UnreadableStatement $error) {
            $this->unread[self::shortened($sql)] = $error->getMessage();
            $accesses = [];
        }

        return $this->read[$sql] = $accesses;
    }

    /** An ORM query names every column before its first table. */
    private static function shortened(string $sql): string
    {
        return trim($sql)
            |> (static fn (string $sql): string => (string) preg_replace(['/\s+/', '/^SELECT (?:(?! FROM ).){60,} FROM /'], [' ', 'SELECT … FROM '], $sql))
            |> (static fn (string $sql): string => mb_strimwidth($sql, 0, 200, '…'));
    }
}
