<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

/**
 * Reads which tables a PostgreSQL statement locks rows of, in the order the statement names them:
 * subqueries and common table expressions first, then the statement around them. A message can hold
 * several statements, which PostgreSQL runs in one transaction.
 *
 * The statement becomes a tree in which each pair of parentheses is a nested list. Unquoted words are
 * lower case, and a quoted identifier keeps its opening quote so that it never reads as a keyword.
 *
 * @phpstan-type Tokens list<string|list<mixed>>
 */
final class StatementReader
{
    /** A cheap test that lets no statement with a row lock or a lock of a name through. */
    private const string LOCKS = '/\b(?:INSERT|UPDATE|DELETE|MERGE|SHARE|pg_advisory_xact_lock(?:_shared)?)\b/i';

    /** An advisory lock whose key is the hash of a literal, so that every transaction that takes it takes the same one. */
    private const string NAMED_LOCK = '/\bpg_advisory_xact_lock(_shared)?\s*\(\s*hashtextextended\s*\(\s*\'([^\']++)\'\s*,/i';

    private const string TOKEN = <<<'REGEX'
        ~\G(?:
            (?<space>\s++|--[^\n]*+|/\*.*?\*/)
          | (?<literal>[eE]'(?:[^'\\]|\\.|'')*+'|'[^']*+(?:''[^']*+)*+'|\$(?<tag>[a-zA-Z_]\w*+)?+\$.*?\$\k<tag>?\$)
          | "(?<quoted>[^"]++)"
          | (?<word>[a-zA-Z_]\w*+)
          | (?<other>::|:\w++|\d[\w.]*+|.)
        )~xs
        REGEX;

    private const array STATEMENTS = ['select', 'with', 'insert', 'update', 'delete', 'merge', 'values'];

    /** Statements that hold no row lock, or hold it on a whole table. */
    private const array IGNORED = ['lock', 'create', 'drop', 'alter', 'set', 'comment', 'notify'];

    /** What ends a FROM clause. */
    private const array CLAUSES = ['where', 'group', 'having', 'window', 'order', 'limit', 'offset', 'fetch', 'for'];

    /** Words after a table that are not its alias. */
    private const array NO_ALIAS = [
        ...self::CLAUSES, 'returning', 'when', 'on', 'using', 'join', 'inner', 'left', 'right', 'full', 'cross', 'natural', 'tablesample', 'set', 'values', 'select', 'default', 'overriding',
    ];

    public static function locksRows(string $sql): bool
    {
        return preg_match(self::LOCKS, $sql) === 1;
    }

    /** @return list<TableAccess> */
    public static function read(string $sql): array
    {
        $named = preg_match(self::NAMED_LOCK, $sql, $lock) === 1
            ? [TableAccess::named($lock[2], $lock[1] === '' ? LockMode::Update : LockMode::Share)]
            : [];

        return array_reduce(
            self::trees($sql),
            static fn (array $accesses, array $statement): array => [...$accesses, ...self::statement($statement, [])],
            $named,
        );
    }

    /** Whether the message holds more than one statement and is therefore a transaction of its own. */
    public static function isTransaction(string $sql): bool
    {
        return count(self::trees($sql)) > 1;
    }

    /** @return list<Tokens> one tree for each statement */
    private static function trees(string $sql): array
    {
        $statements = [];
        $open = [[]];
        for ($offset = 0; $offset < strlen($sql); $offset += strlen($match[0])) {
            if (preg_match(self::TOKEN, $sql, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                throw new UnreadableStatement('no token at offset ' . $offset);
            }
            if ($match['space'] !== null) {
                continue;
            }
            $token = match (true) {
                $match['literal'] !== null => "'",
                $match['quoted'] !== null => '"' . $match['quoted'],
                $match['word'] !== null => strtolower($match['word']),
                default => $match['other'],
            };
            if ($token === '(') {
                $open[] = [];
            } elseif ($token === ')') {
                $group = array_pop($open);
                if ($open === []) {
                    throw new UnreadableStatement('unbalanced parentheses');
                }
                $open[count($open) - 1][] = $group;
            } elseif ($token !== ';') {
                $open[count($open) - 1][] = $token;
            } elseif (count($open) === 1) {
                $statements[] = $open[0];
                $open = [[]];
            }
        }
        if (count($open) !== 1) {
            throw new UnreadableStatement('unbalanced parentheses');
        }

        return array_filter([...$statements, $open[0]], static fn (array $statement): bool => $statement !== []) |> array_values(...);
    }

    /**
     * @param Tokens $tokens
     * @param array<string, true> $expressions the names of common table expressions in scope
     * @return list<TableAccess>
     */
    private static function statement(array $tokens, array $expressions): array
    {
        $accesses = [];
        $names = [];
        $at = 0;
        if (($tokens[0] ?? null) === 'with') {
            $at = 1;
            $recursive = $tokens[$at] === 'recursive';
            $at += $recursive ? 1 : 0;
            do {
                $name = self::name($tokens, $at);
                $inner = $recursive ? $expressions + [$name => true] : $expressions;
                $at = self::find($tokens, ['as'], $at) + 1;
                while (in_array($tokens[$at] ?? null, ['not', 'materialized'], true)) {
                    ++$at;
                }
                $locks = self::statement(self::group($tokens, $at), $inner);
                array_push($accesses, ...$locks);
                $expressions[$name] = true;
                if (array_any($locks, static fn (TableAccess $access): bool => $access->verb !== 'SELECT')) {
                    $names[] = $name;
                }
                ++$at;
            } while (($tokens[$at] ?? null) === ',' && ++$at);
        }
        $body = array_slice($tokens, $at);
        $counted = count($names) === 1 && self::counts($body, $names[0]);
        // PostgreSQL counts the rows of an expression, and so finishes it, before the statement around it locks its first row.
        $written = array_filter($counted ? [] : $accesses, static fn (TableAccess $access): bool => $access->verb !== 'SELECT');
        $all = [...$accesses, ...match (true) {
            is_array($body[0] ?? null), in_array($body[0] ?? null, ['select', 'values'], true) => self::select($body, $expressions),
            ($body[0] ?? null) === 'insert' => self::insert($body, $expressions),
            ($body[0] ?? null) === 'update' => self::update($body, $expressions),
            ($body[0] ?? null) === 'delete' => [...self::nested($body, $expressions), TableAccess::delete(self::target($body, 'from'))],
            ($body[0] ?? null) === 'merge' => self::merge($body, $expressions),
            in_array($body[0] ?? null, self::IGNORED, true) => [],
            default => throw new UnreadableStatement('no statement this reader knows'),
        }];
        if ($written !== [] && array_any($all, static fn (TableAccess $access): bool => $access->verb !== 'SELECT' && $access->table !== $written[array_key_first($written)]->table)) {
            throw new UnreadableStatement('PostgreSQL does not fix the order in which common table expressions write several tables');
        }

        return $all;
    }

    /** @param Tokens $tokens */
    private static function counts(array $tokens, string $expression): bool
    {
        return array_any($tokens, static fn (mixed $token): bool => is_array($token)
            && ($token === ['select', 'count', ['*'], 'from', $expression] || self::counts($token, $expression)));
    }

    /**
     * @param Tokens $tokens
     * @param array<string, true> $expressions
     * @return list<TableAccess>
     */
    private static function nested(array $tokens, array $expressions): array
    {
        $accesses = [];
        foreach ($tokens as $token) {
            if (is_array($token)) {
                array_push($accesses, ...in_array($token[0] ?? null, self::STATEMENTS, true)
                    ? self::statement($token, $expressions)
                    : self::nested($token, $expressions));
            }
        }

        return $accesses;
    }

    /**
     * @param Tokens $tokens
     * @param array<string, true> $expressions
     * @return list<TableAccess>
     */
    private static function select(array $tokens, array $expressions): array
    {
        $accesses = self::nested($tokens, $expressions);
        $tables = null;
        foreach (array_keys($tokens, 'for', true) as $at) {
            [$mode, $words] = self::mode(array_slice($tokens, $at + 1, 3));
            if ($mode === null) {
                continue;
            }
            $at += 1 + $words;
            $tables ??= self::sources($tokens, $expressions);
            $named = array_keys($tables);
            if (($tokens[$at] ?? null) === 'of') {
                $named = [];
                do {
                    ++$at;
                    $named[] = self::name($tokens, $at);
                } while (($tokens[$at] ?? null) === ',');
            }
            $waits = !in_array($tokens[$at] ?? null, ['skip', 'nowait'], true);
            foreach ($named as $alias) {
                $table = $tables[$alias] ?? throw new UnreadableStatement('the lock names a subquery or no table of the FROM clause: ' . $alias);
                $accesses[] = TableAccess::lock($table, $mode, $waits);
            }
        }

        return $accesses;
    }

    /**
     * The lock mode after FOR and the number of its words.
     *
     * @param Tokens $words
     * @return array{LockMode|null, int}
     */
    private static function mode(array $words): array
    {
        return match (true) {
            $words === ['no', 'key', 'update'] => [LockMode::NoKeyUpdate, 3],
            array_slice($words, 0, 2) === ['key', 'share'] => [LockMode::KeyShare, 2],
            ($words[0] ?? null) === 'update' => [LockMode::Update, 1],
            ($words[0] ?? null) === 'share' => [LockMode::Share, 1],
            default => [null, 0],
        };
    }

    /**
     * The tables of a SELECT's FROM clause by alias, with null for a subquery, whose tables a lock without OF
     * reaches. Functions and common table expressions are left out.
     *
     * @param Tokens $tokens
     * @param array<string, true> $expressions
     * @return array<string, string|null>
     */
    private static function sources(array $tokens, array $expressions): array
    {
        $from = null;
        foreach ($tokens as $at => $token) {
            // IS DISTINCT FROM is an operator.
            if ($token === 'from' && ($tokens[$at - 1] ?? null) !== 'distinct') {
                $from = $at + 1;
                break;
            }
        }
        if ($from === null) {
            return [];
        }

        return array_slice($tokens, $from, self::find($tokens, self::CLAUSES, $from) - $from)
            |> (static fn (array $items): array => self::items($items, $expressions));
    }

    /**
     * @param Tokens $tokens
     * @param array<string, true> $expressions
     * @return array<string, string|null>
     */
    private static function items(array $tokens, array $expressions): array
    {
        $tables = [];
        $starts = true;
        for ($at = 0; $at < count($tokens); ++$at) {
            $token = $tokens[$at];
            if ($token === ',' || $token === 'join') {
                $starts = true;
                continue;
            }
            if (!$starts || $token === 'only' || $token === 'lateral') {
                continue;
            }
            $starts = false;
            if (is_array($token)) {
                $tables += in_array($token[0] ?? null, self::STATEMENTS, true) ? ['(' . $at => null] : self::items($token, $expressions);
                continue;
            }
            $table = self::name($tokens, $at);
            if (!is_array($tokens[$at] ?? null) && !isset($expressions[$table])) {
                $tables[self::alias($tokens, $at) ?? $table] = $table;
            }
            --$at;
        }

        return $tables;
    }

    /**
     * @param Tokens $tokens
     * @param array<string, true> $expressions
     * @return list<TableAccess>
     */
    private static function insert(array $tokens, array $expressions): array
    {
        $at = 0;
        $table = self::target($tokens, 'into', $at);
        self::alias($tokens, $at);
        $columns = null;
        if (is_array($tokens[$at] ?? null) && !in_array($tokens[$at][0] ?? null, self::STATEMENTS, true)) {
            $columns = self::columns($tokens[$at]);
            ++$at;
        }
        $conflict = self::find($tokens, ['conflict'], $at);
        $source = array_slice($tokens, $at, max(0, $conflict - $at - 1));
        if ($conflict === count($tokens)) {
            $source = array_slice($tokens, $at, self::find($tokens, ['returning'], $at) - $at);
        }
        $accesses = in_array($source[0] ?? null, ['select', 'with'], true) ? self::statement($source, $expressions) : self::nested($source, $expressions);
        $set = self::find($tokens, ['set'], $conflict);
        if ($set < count($tokens)) {
            $assignments = array_slice($tokens, $set);
            array_push($accesses, ...self::nested($assignments, $expressions));
            $accesses[] = TableAccess::update($table, self::assigned($tokens, $set));
        }
        $rows = ($source[0] ?? null) === 'values' ? count(array_filter($source, is_array(...))) : self::find($source, ['from'], 0) - count($source) + 1;
        $accesses[] = TableAccess::insert($table, $columns, $set < count($tokens) && $rows === 1);

        return $accesses;
    }

    /**
     * @param Tokens $tokens
     * @param array<string, true> $expressions
     * @return list<TableAccess>
     */
    private static function update(array $tokens, array $expressions): array
    {
        $set = self::find($tokens, ['set'], 0);
        if ($set === count($tokens)) {
            throw new UnreadableStatement('an UPDATE without SET');
        }

        return [...self::nested($tokens, $expressions), TableAccess::update(self::target($tokens, 'update'), self::assigned($tokens, $set))];
    }

    /**
     * @param Tokens $tokens
     * @param array<string, true> $expressions
     * @return list<TableAccess>
     */
    private static function merge(array $tokens, array $expressions): array
    {
        $table = self::target($tokens, 'into');
        $accesses = self::nested($tokens, $expressions);
        foreach (array_keys($tokens, 'then', true) as $then) {
            $action = $tokens[$then + 1] ?? null;
            if ($action === 'update') {
                $accesses[] = TableAccess::update($table, self::assigned($tokens, $then + 2));
            } elseif ($action === 'delete') {
                $accesses[] = TableAccess::delete($table);
            } elseif ($action === 'insert') {
                $columns = $tokens[$then + 2] ?? null;
                $accesses[] = TableAccess::insert($table, is_array($columns) ? self::columns($columns) : null);
            }
        }

        return $accesses;
    }

    /**
     * The columns the assignments after SET write.
     *
     * @param Tokens $tokens
     * @return list<string>
     */
    private static function assigned(array $tokens, int $set): array
    {
        $columns = [];
        $starts = true;
        $cases = 0;
        for ($at = $set + 1; $at < count($tokens); ++$at) {
            $token = $tokens[$at];
            $cases += ['case' => 1, 'end' => -1][is_string($token) ? $token : ''] ?? 0;
            if ($cases === 0 && in_array($token, ['from', 'where', 'returning', 'when'], true) && $tokens[$at - 1] !== 'distinct') {
                break;
            }
            if ($starts) {
                array_push($columns, ...is_array($token) ? self::columns($token) : [ltrim($token, '"')]);
            }
            $starts = $token === ',';
        }

        return $columns;
    }

    /**
     * @param Tokens $tokens
     * @return list<string>
     */
    private static function columns(array $tokens): array
    {
        return $tokens
            |> (static fn(array $tokens): array => array_filter($tokens, static fn(mixed $token): bool => is_string($token) && $token !== ','))
            |> (static fn(array $names): array => array_map(static fn(string $name): string => ltrim($name, '"'), $names))
            |> array_values(...);
    }

    /**
     * The table after a keyword and an optional ONLY, with $at moved behind it.
     *
     * @param Tokens $tokens
     */
    private static function target(array $tokens, string $keyword, int &$at = 0): string
    {
        $at = self::find($tokens, [$keyword], $at) + 1;
        if (($tokens[$at] ?? null) === 'only') {
            ++$at;
        }

        return self::name($tokens, $at);
    }

    /**
     * An identifier without its schema, with $at moved behind it.
     *
     * @param Tokens $tokens
     */
    private static function name(array $tokens, int &$at): string
    {
        while (($tokens[$at + 1] ?? null) === '.') {
            $at += 2;
        }
        $name = $tokens[$at] ?? null;
        if (!is_string($name) || preg_match('/^"|^[a-z_]/', $name) !== 1) {
            throw new UnreadableStatement('a name is missing');
        }
        ++$at;

        return ltrim($name, '"');
    }

    /** @param Tokens $tokens */
    private static function alias(array $tokens, int &$at): ?string
    {
        if (($tokens[$at] ?? null) === 'as') {
            ++$at;
        }
        $token = $tokens[$at] ?? null;

        return is_string($token) && preg_match('/^"|^[a-z_]/', $token) === 1 && !in_array($token, self::NO_ALIAS, true)
            ? self::name($tokens, $at)
            : null;
    }

    /**
     * @param Tokens $tokens
     * @return Tokens
     */
    private static function group(array $tokens, int $at): array
    {
        $group = $tokens[$at] ?? null;

        return is_array($group) ? $group : throw new UnreadableStatement('parentheses are missing');
    }

    /**
     * The position of the first of these words at this level, or the number of tokens.
     *
     * @param Tokens $tokens
     * @param list<string> $words
     */
    private static function find(array $tokens, array $words, int $from): int
    {
        for ($at = $from; $at < count($tokens); ++$at) {
            if (in_array($tokens[$at], $words, true)) {
                return $at;
            }
        }

        return count($tokens);
    }
}
