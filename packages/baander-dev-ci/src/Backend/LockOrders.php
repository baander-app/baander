<?php

declare(strict_types=1);

namespace Baander\DevCi\Backend;

use RuntimeException;

/**
 * Finds pairs of recorded transactions that can wait for each other: one holds rows of table A and wants rows
 * of table B while the other holds B and wants A, in modes that conflict on both tables.
 *
 * The comparison knows tables, not rows, so it takes rows of one table for the same row. A table that both
 * transactions locked before keeps them apart only when A and B belong to its rows, which `owned` lists. An advisory
 * lock of a fixed name is such a table, and every row belongs to it.
 *
 * @phpstan-type Step array{source: string, locks: array<string, string>, waits: bool, without: list<string>, after: array<string, list<string>>, statement: string}
 * @phpstan-type Order array{opener: string, steps: list<Step>}
 * @phpstan-type Report array{orders: list<Order>, owned: array<string, list<string>>, unread: array<string, string>}
 * @phpstan-type Side array{opener: string, holds: string, held: int, wants: string, wanted: int, before: int, guards: array<string, int>, source: string|null, statements: list<string>}
 * @phpstan-type Conflict array{Side, Side}
 * @phpstan-type Accepted array{openers: array{string, string}, tables: list<array{string, string}>, reason: string}
 */
final class LockOrders
{
    /**
     * The transactions whose conflicts fail a run: the first one of an account deletion, which takes the member out of
     * their party and voids what signs them in, and the later ones, whose cascades reach the rows of nearly every member
     * feature. Any writer can meet them; the conflicts of other transactions are counted only.
     */
    public const array ACCOUNT_DELETION = ['App\Auth\Application\Service\AccountDeletion::begin', 'App\Auth\Application\Service\AccountDeletion::finish'];

    /** PostgreSQL's row lock modes; two of them conflict when their numbers add up to more than four. */
    private const array MODES = ['FOR KEY SHARE' => 1, 'FOR SHARE' => 2, 'FOR NO KEY UPDATE' => 3, 'FOR UPDATE' => 4];

    /**
     * @param list<Report> $reports one per lane
     * @return list<Conflict> with an account deletion on the second side, otherwise in the order of the tables' names
     */
    public static function conflicts(array $reports): array
    {
        $owned = $reports
            |> (static fn(array $reports): array => array_merge(...array_column($reports, 'owned')))
            |> (static fn(array $owned): array => array_map(array_flip(...), $owned));
        $sides = [];
        foreach ($reports as $report) {
            foreach ($report['orders'] as $order) {
                foreach (self::sides($order, $owned) as $side) {
                    $sides[$side['holds']][$side['wants']][json_encode(array_diff_key($side, ['statements' => true]), JSON_THROW_ON_ERROR)] ??= $side;
                }
            }
        }
        $conflicts = [];
        foreach ($sides as $table => $wanted) {
            foreach ($wanted as $other => $first) {
                if (strcmp($table, $other) >= 0) {
                    continue;
                }
                foreach ($first as $x) {
                    foreach ($sides[$other][$table] ?? [] as $y) {
                        if (self::block($x, $y)) {
                            $conflict = self::isDeletion($x) ? [$y, $x] : [$x, $y];
                            $conflicts[self::keyOf($conflict)] ??= $conflict;
                        }
                    }
                }
            }
        }
        ksort($conflicts, SORT_STRING);

        return array_values($conflicts);
    }

    /**
     * The conflicts with an account deletion that the list does not accept, one text for all the tables of the same
     * two transactions.
     *
     * @param list<Conflict> $conflicts
     * @param list<Accepted> $accepted the first opener locks the first table of each pair before the second
     * @return list<string>
     */
    public static function problems(array $conflicts, array $accepted): array
    {
        $entries = self::entries($accepted);
        $open = [];
        foreach ($conflicts as $conflict) {
            if (self::isDeletion($conflict[1]) && !isset($entries[self::keyOf($conflict)])) {
                $open[$conflict[0]['opener']][] = $conflict;
            }
        }
        return array_map(static function (array $found): string {
            $pairs = array_map(static fn(array $conflict): array => [$conflict[0]['holds'], $conflict[0]['wants']], $found);
            return "Two transactions can deadlock:\n" . self::describe($found[0][0]) . "\n" . self::describe($found[0][1])
                . "\n  Table pairs of these two: " . json_encode($pairs, JSON_THROW_ON_ERROR);
        }, array_values($open));
    }

    /**
     * @param list<Report> $reports
     * @return list<string> the transactions of an account deletion that no lane recorded
     */
    public static function unrecordedDeletions(array $reports): array
    {
        $openers = array_merge(...array_column($reports, 'orders')) |> (static fn(array $orders): array => array_column($orders, 'opener'));

        return array_diff(self::ACCOUNT_DELETION, $openers) |> array_values(...);
    }

    /**
     * @param list<Conflict> $conflicts of a run of every test
     * @param list<Accepted> $accepted
     * @return list<string> the accepted orders without a conflict
     */
    public static function unneeded(array $conflicts, array $accepted): array
    {
        return array_keys(self::entries($accepted))
            |> (static fn(array $entries): array => array_diff($entries, array_map(self::keyOf(...), $conflicts)))
            |> (static fn(array $entries): array => array_map(static fn(string $key): string => 'No transaction needs this accepted lock order any more: ' . $key, $entries))
            |> array_values(...);
    }

    /**
     * How often each pair of tables conflicts without an account deletion, the most frequent first.
     *
     * @param list<Conflict> $conflicts
     * @return array{conflicts: int, tables: array<string, int>}
     */
    public static function others(array $conflicts): array
    {
        $tables = $conflicts
            |> (static fn(array $conflicts): array => array_filter($conflicts, static fn(array $conflict): bool => !self::isDeletion($conflict[1])))
            |> (static fn(array $conflicts): array => array_map(static fn(array $conflict): string => $conflict[0]['holds'] . ' / ' . $conflict[1]['holds'], $conflicts))
            |> array_count_values(...);
        arsort($tables);
        return ['conflicts' => array_sum($tables), 'tables' => array_slice($tables, 0, 25)];
    }

    /**
     * @param list<Accepted> $accepted
     * @return array<string, true>
     */
    private static function entries(array $accepted): array
    {
        $entries = [];
        foreach ($accepted as $entry) {
            foreach ($entry['tables'] as $tables) {
                $key = self::key($entry['openers'], $tables);
                if (trim($entry['reason']) === '' || isset($entries[$key])) {
                    throw new RuntimeException('An accepted lock order needs a reason and no second entry: ' . $key);
                }
                $entries[$key] = true;
            }
        }
        return $entries;
    }

    /**
     * What each lock of a transaction waits for while it holds another table.
     *
     * @param Order $order
     * @param array<string, array<string, int>> $owned the tables whose rows belong to a row of the first
     * @return iterable<Side>
     */
    private static function sides(array $order, array $owned): iterable
    {
        /** @var array<string, array{int, string}> $held the strongest mode and its statement by table */
        $held = [];
        foreach ($order['steps'] as $step) {
            $locks = array_map(static fn(string $mode): array => [self::MODES[$mode], $step['statement']], $step['locks']);
            foreach ($step['waits'] ? $locks : [] as $wants => [$wanted]) {
                // A statement that locks several tables can have locked any of them first, except a row below another.
                foreach ([[$held, null], [$locks, $step['source']]] as [$first, $source]) {
                    foreach ($first as $holds => [$mode, $statement]) {
                        // An upsert of one row either locks a stored row or, writing its own, the parents.
                        if ($holds === $wants || in_array($holds, $step['without'], true) || ($source !== null && in_array($wants, $step['after'][$holds] ?? [], true))) {
                            continue;
                        }
                        // The rows above a row are locked by the time the statement reaches it.
                        $above = array_flip([...$step['after'][$wants] ?? [], ...$source === null ? [] : $step['after'][$holds] ?? []]);
                        $guards = [];
                        foreach (array_intersect_key($locks, $above) + $held as $guard => [$guarding]) {
                            if (isset($owned[$guard][$holds], $owned[$guard][$wants])) {
                                $guards[$guard] = $guarding;
                            }
                        }
                        yield [
                            'opener' => $order['opener'],
                            'holds' => $holds,
                            'held' => $mode,
                            'wants' => $wants,
                            'wanted' => $wanted,
                            'before' => $held[$wants][0] ?? 0,
                            'guards' => $guards,
                            'source' => $source,
                            'statements' => [$statement, $step['statement']],
                        ];
                    }
                }
            }
            foreach ($locks as $table => $lock) {
                if ($lock[0] > ($held[$table][0] ?? 0)) {
                    $held[$table] = $lock;
                }
            }
        }
    }

    /**
     * @param Side $x
     * @param Side $y holds what $x wants and wants what $x holds
     */
    private static function block(array $x, array $y): bool
    {
        return self::conflict($x['held'], $y['wanted'])
            && self::conflict($y['held'], $x['wanted'])
            // One had the other's row before, so the other cannot hold it now.
            && !self::conflict($x['before'], $y['held'])
            && !self::conflict($y['before'], $x['held'])
            // The same write takes its locks in the same order everywhere in one installation.
            && ($x['source'] === null || $x['source'] !== $y['source'])
            && !array_any($x['guards'], static fn(int $mode, string $guard): bool => self::conflict($mode, $y['guards'][$guard] ?? 0));
    }

    /** @param Side $side */
    private static function isDeletion(array $side): bool
    {
        return in_array($side['opener'], self::ACCOUNT_DELETION, true);
    }

    private static function conflict(int $a, int $b): bool
    {
        return $a > 0 && $b > 0 && $a + $b > 4;
    }

    /** @param Conflict $conflict */
    private static function keyOf(array $conflict): string
    {
        return self::key([$conflict[0]['opener'], $conflict[1]['opener']], [$conflict[0]['holds'], $conflict[0]['wants']]);
    }

    /**
     * @param array{string, string} $openers
     * @param array{string, string} $tables in the order of the first opener
     */
    private static function key(array $openers, array $tables): string
    {
        // Two runs of one method have no first one.
        if ($openers[0] === $openers[1]) {
            sort($tables);
        }
        return $openers[0] . ' locks ' . $tables[0] . ' and then ' . $tables[1] . ', ' . $openers[1] . ' the other way round';
    }

    /** @param Side $side */
    private static function describe(array $side): string
    {
        $modes = array_flip(self::MODES);

        return sprintf(
            "  %s\n    holds %s %s: %s\n    wants %s %s: %s",
            $side['opener'],
            $side['holds'],
            $modes[$side['held']],
            $side['statements'][0],
            $side['wants'],
            $modes[$side['wanted']],
            $side['statements'][1],
        );
    }
}
