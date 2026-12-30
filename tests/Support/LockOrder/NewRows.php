<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

/**
 * The IDs a transaction has inserted. No other transaction can hold these rows or rows that refer to them, so
 * locking them waits for nobody, and a reference that is NULL locks no row at all. A statement text does not show
 * which rows it names; its parameters do.
 */
final class NewRows
{
    /** @var array<string, array{set: array<int|string, string>, where: array<int|string, string>, cleared: list<string>, creates: bool, key: list<string>}> by statement text */
    private static array $columns = [];

    /** @var array<string, true> */
    private array $ids = [];

    /**
     * The columns a statement gives the ID of a new row or, for a reference, NULL, with `where` for a statement
     * that selects its rows by the ID of a new one.
     *
     * @param array<int|string, mixed> $values by parameter
     * @return list<string>
     */
    public function named(string $sql, array $values): array
    {
        ['set' => $set, 'where' => $where, 'cleared' => $cleared, 'creates' => $creates, 'key' => $key] = self::$columns[$sql] ??= self::columns($sql);
        $free = array_fill_keys($cleared, true);
        $own = false;
        $created = [];
        foreach ($values as $parameter => $value) {
            $parameter = is_string($parameter) ? ltrim($parameter, ':') : $parameter;
            $known = is_string($value) && isset($this->ids[$value]);
            $own = $own || $known && isset($where[$parameter]);
            $column = $set[$parameter] ?? null;
            if ($creates && $column === 'id' && is_string($value)) {
                $created[$value] = true;
            } elseif ($column !== null) {
                // An insert of several rows writes a column more than once.
                $free[$column] = ($free[$column] ?? true) && ($known || $value === null && self::refers($column));
                // An upsert finds no stored row under a key that names a new one.
                $own = $own || $known && in_array($column, $key, true);
            }
        }
        $this->ids += $created;
        $named = array_keys($free, true, true);
        sort($named);

        return $own ? [...$named, 'where'] : $named;
    }

    /**
     * The column each parameter is written to or compared with.
     *
     * @return array{set: array<int|string, string>, where: array<int|string, string>, cleared: list<string>, creates: bool, key: list<string>}
     */
    private static function columns(string $sql): array
    {
        $split = static fn (string $list): array => array_map(static fn (string $name): string => trim($name, " \n\t\""), explode(',', $list));
        if (preg_match('/^\s*INSERT\s+INTO\s+[\w."]+\s*\(([^)]*)\)\s*VALUES\b/i', $sql, $head) !== 1) {
            return [...self::compared(self::tokens($sql)), 'creates' => false, 'key' => []];
        }
        $conflict = preg_match('/\bON\s+CONFLICT\b\s*(?:\(([^)]*)\))?/i', $sql, $target) === 1;

        return [
            'set' => self::inserted($split($head[1]), self::tokens(substr($sql, strlen($head[0])))),
            'where' => [],
            'cleared' => [],
            'creates' => !$conflict,
            'key' => $split($target[1] ?? ''),
        ];
    }

    /** @return list<string> */
    private static function tokens(string $sql): array
    {
        preg_match_all('/\'[^\']*\'|\?|(?<!:):\w+|[(),=]|[\w.]+|\S/', $sql, $tokens);

        return $tokens[0];
    }

    /**
     * The parameters of a list of VALUES.
     *
     * @param list<string> $columns
     * @param list<string> $tokens
     * @return array<int|string, string>
     */
    private static function inserted(array $columns, array $tokens): array
    {
        $found = [];
        $depth = $column = $position = 0;
        foreach ($tokens as $token) {
            $parameter = self::parameter($token, $position);
            if ($parameter !== null && isset($columns[$column])) {
                $found[$parameter] = $columns[$column];
            }
            match ($token) {
                '(' => ++$depth === 1 ? $column = 0 : null,
                ')' => --$depth,
                ',' => $column += $depth === 1 ? 1 : 0,
                default => null,
            };
        }

        return $found;
    }

    /**
     * The parameters an UPDATE assigns, and those the condition of an UPDATE, DELETE or SELECT compares a column of
     * its own table with. A comparison counts only when every row the statement names has to satisfy it, so not one
     * inside parentheses, after NOT, beside OR, or of a column that can be another table's. `cleared` are the
     * references that an UPDATE sets to a NULL in its text.
     *
     * @param list<string> $tokens
     * @return array{set: array<int|string, string>, where: array<int|string, string>, cleared: list<string>}
     */
    private static function compared(array $tokens): array
    {
        $found = ['set' => [], 'where' => [], 'cleared' => []];
        $words = array_map(strtolower(...), $tokens);
        $start = in_array($words[0] ?? '', ['update', 'delete', 'select'], true) ? self::target($words) : null;
        if ($start === null) {
            // Which statement of a common table expression names the rows is not worth telling apart.
            return $found;
        }
        [$names, $only] = $start;
        $depth = $position = 0;
        $clause = null;
        $either = false;
        foreach ($words as $at => $word) {
            $parameter = self::parameter($tokens[$at], $position);
            // CAST(:id AS uuid) compares like the parameter alone.
            $cast = ($words[$at - 1] ?? '') === '(' && ($words[$at - 2] ?? '') === 'cast' ? 2 : 0;
            if ($parameter !== null && $clause !== null && $depth === ($cast === 0 ? 0 : 1) && ($words[$at - $cast - 1] ?? '') === '=') {
                $name = $words[$at - $cast - 2] ?? '';
                $before = $words[$at - $cast - 3] ?? '';
                $dot = strrpos($name, '.');
                $own = $dot === false ? $only : in_array(substr($name, 0, $dot), $names, true);
                if (preg_match('/^[a-z_][\w.]*$/', $name) === 1 && ($clause === 'set' ? in_array($before, ['set', ','], true) : $own && in_array($before, ['where', 'and'], true))) {
                    $found[$clause][$parameter] = $dot === false ? $name : substr($name, $dot + 1);
                }
            }
            if ($clause === 'set' && $depth === 0 && $word === 'null' && $words[$at - 1] === '='
                && in_array($words[$at - 3], ['set', ','], true) && self::refers($words[$at - 2])) {
                $found['cleared'][] = $words[$at - 2];
            }
            $depth += ['(' => 1, ')' => -1][$word] ?? 0;
            if ($depth === 0) {
                $clause = match ($word) {
                    'set', 'where' => $word,
                    'from', 'returning' => null,
                    default => $clause,
                };
                $either = $either || $word === 'or';
            }
        }

        return $either ? [...$found, 'where' => []] : $found;
    }

    private static function refers(string $column): bool
    {
        return preg_match('/_(?:id|by)$/', $column) === 1;
    }

    /**
     * The names of the table whose rows a statement updates, deletes or locks, and whether it names no other.
     *
     * @param list<string> $words in lower case
     * @return array{list<string>, bool}|null
     */
    private static function target(array $words): ?array
    {
        $depth = 0;
        $level = [];
        foreach ($words as $word) {
            $depth += ['(' => 1, ')' => -1][$word] ?? 0;
            if ($depth === 0 && $word !== ')') {
                $level[] = $word;
            }
        }
        $at = $level[0] === 'update' ? 0 : array_search('from', $level, true);
        if ($at === false) {
            return null;
        }
        $at += ($level[$at + 1] ?? '') === 'only' ? 2 : 1;
        $table = $level[$at] ?? '';
        $alias = $level[$at + 1] ?? '';
        $alias = $alias === 'as' ? $level[$at + 2] ?? '' : $alias;
        $condition = array_search('where', $level, true);
        $sources = array_slice($level, $at + 1, $condition === false ? null : $condition - $at - 1);
        $only = array_intersect($sources, ['from', 'using', 'join']) === [] && ($level[0] === 'update' || !in_array(',', $sources, true));

        return [[$table, $alias], $only];
    }

    /** The key of a parameter in the bound values, or null for another token. */
    private static function parameter(string $token, int &$position): int|string|null
    {
        return match (true) {
            $token === '?' => ++$position,
            $token[0] === ':' && strlen($token) > 1 => substr($token, 1),
            default => null,
        };
    }
}
