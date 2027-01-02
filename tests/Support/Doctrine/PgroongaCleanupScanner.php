<?php

declare(strict_types=1);

namespace App\Tests\Support\Doctrine;

/**
 * Finds SQL in PHP string literals that runs PGroonga's cleanup of leftover Groonga objects:
 * `ANALYZE`, `VACUUM` with or without `ANALYZE`, and `pgroonga_vacuum()`. `ANALYZE` or `VACUUM` of
 * a table with a PGroonga index runs the cleanup, which removes the leftover objects of every
 * dropped PGroonga index in the database.
 *
 * `ANALYZE` and `VACUUM` count where a statement starts: at the start of a literal that does not
 * continue a concatenation, after `;`, or after PL/pgSQL's `BEGIN`, `THEN`, `ELSE` and `LOOP`, so
 * `EXPLAIN ANALYZE` and `EXPLAIN (ANALYZE, …)` do not. They count in upper or lower case, as SQL
 * writes them, so a sentence such as "Analyze registry and verify …" does not. A call of
 * `pgroonga_vacuum` counts anywhere.
 *
 * A cleanup passes when a `PgroongaLeftovers::clear()` call precedes it in the same function body:
 * that of a function, method, closure or arrow function, or the file's code outside any function.
 * A call in an enclosing or neighbouring function covers nothing, so a data provider's cleanups
 * that a clearing test runs are reviewed instead. The scan works on tokens, so comments and
 * docblocks never count, and neither does a mention of the helper in them.
 */
final class PgroongaCleanupScanner
{
    private const string HELPER_CLASS = 'PgroongaLeftovers';

    private const string HELPER_METHOD = 'clear';

    private const string STATEMENT_START = '(?:^|;|\b(?:BEGIN|THEN|ELSE|LOOP)\b)\s*\K';

    /** What the statement does => the pattern matched against each literal. */
    private const array CLEANUPS = [
        'runs ANALYZE' => '/' . self::STATEMENT_START . '(?-i:ANALYZE|analyze)\b/i',
        'runs VACUUM' => '/' . self::STATEMENT_START . '(?-i:VACUUM|vacuum)\b/i',
        'calls pgroonga_vacuum' => '/\bpgroonga_vacuum\s*\(/i',
    ];

    /**
     * @param array<string, int> $reviewed reviewed cleanups per path: the exact count the file may contain
     * @param string             $helper   the helper's own file, whose cleanup runs under its locks
     *
     * @return list<string> one line per violation
     */
    public static function scan(string $root, string $directory, array $reviewed, string $helper): array
    {
        $violations = [];
        $seen = [];
        foreach (self::phpFiles($root . '/' . $directory) as $file) {
            $path = substr($file, strlen($root) + 1);
            $seen[$path] = true;
            if ($path === $helper) {
                continue;
            }
            $source = file_get_contents($file);
            if ($source === false) {
                throw new \RuntimeException(sprintf('Cannot read %s.', $path));
            }
            array_push($violations, ...self::scanSource($path, $source, $reviewed[$path] ?? 0));
        }
        foreach (array_keys(array_diff_key($reviewed, $seen)) as $path) {
            $violations[] = sprintf('%s: reviewed cleanups listed for a file that no longer exists; remove the entry.', $path);
        }

        return $violations;
    }

    /** @return list<string> */
    public static function scanSource(string $path, string $source, int $reviewed = 0): array
    {
        $tokens = preg_match('/analyze|vacuum/i', $source) === 1 ? self::tokens($source) : [];
        $found = self::cleanups($tokens);
        if (count($found) === $reviewed) {
            return [];
        }
        if ($found === []) {
            return [sprintf('%s: %d reviewed cleanup(s) listed but none found; lower the count.', $path, $reviewed)];
        }

        return array_map(
            static fn (array $cleanup): string => sprintf(
                '%s:%d: %s without PgroongaLeftovers::clear() before it in the same function%s.',
                $path,
                $cleanup[0],
                $cleanup[1],
                $reviewed > 0 ? sprintf(' (%d reviewed cleanup(s) listed, %d found)', $reviewed, count($found)) : '',
            ),
            $found,
        );
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $entry): bool => !$entry->isDir() || $entry->getFilename() !== 'node_modules',
        ));
        $files = [];
        foreach ($entries as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }

    /** @return list<\PhpToken> */
    private static function tokens(string $source): array
    {
        return array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
    }

    /**
     * The first helper call in each function body.
     *
     * @param list<\PhpToken> $tokens
     * @param list<int>        $bodies
     *
     * @return array<int, int> function body => index of the token that starts the call
     */
    private static function helperCalls(array $tokens, array $bodies): array
    {
        $calls = [];
        foreach ($tokens as $i => $token) {
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && array_last(explode('\\', $token->text)) === self::HELPER_CLASS
                && ($tokens[$i + 1] ?? null)?->is(T_DOUBLE_COLON) === true
                && ($tokens[$i + 2] ?? null)?->text === self::HELPER_METHOD
                && ($tokens[$i + 3] ?? null)?->text === '(') {
                $calls[$bodies[$i]] ??= $i;
            }
        }

        return $calls;
    }

    /**
     * The function body of each token: 0 outside any function, and an id of its own for the body of
     * each function, method, closure and arrow function. A body is the innermost one the token is in.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return list<int>
     */
    private static function functionBodies(array $tokens): array
    {
        $bodies = [];
        // Innermost last; `depth` is the bracket depth at which the body ends.
        $open = [];
        $depth = 0;
        $lastId = 0;
        $pendingFunctionDepth = null;
        $pendingArrowDepths = [];
        foreach ($tokens as $i => $token) {
            // The text between two variables in a string can be a single bracket, comma or semicolon.
            $text = $token->is(T_ENCAPSED_AND_WHITESPACE) ? '' : $token->text;
            $closes = in_array($text, [')', ']', '}'], true);
            // An arrow function's expression ends at a `,` or `;` at its own depth, or with the bracket around it.
            if ($closes || $text === ',' || $text === ';') {
                while ($open !== [] && array_last($open)['arrow'] && array_last($open)['depth'] === $depth) {
                    array_pop($open);
                }
            }
            if ($closes) {
                --$depth;
                if ($open !== [] && !array_last($open)['arrow'] && array_last($open)['depth'] === $depth) {
                    array_pop($open);
                }
            }
            $bodies[$i] = $open === [] ? 0 : array_last($open)['id'];
            if ($token->is(T_FUNCTION)) {
                $pendingFunctionDepth = $depth;
            } elseif ($token->is(T_FN)) {
                $pendingArrowDepths[] = $depth;
            } elseif ($text === ';' && $pendingFunctionDepth === $depth) {
                // An abstract or interface method, or `use function`.
                $pendingFunctionDepth = null;
            } elseif ($token->is(T_DOUBLE_ARROW) && $pendingArrowDepths !== [] && array_last($pendingArrowDepths) === $depth) {
                array_pop($pendingArrowDepths);
                $open[] = ['id' => ++$lastId, 'depth' => $depth, 'arrow' => true];
            } elseif ($text === '{' && $pendingFunctionDepth === $depth) {
                $pendingFunctionDepth = null;
                $open[] = ['id' => ++$lastId, 'depth' => $depth, 'arrow' => false];
            }
            if (in_array($text, ['(', '[', '{', '${', '#['], true)) {
                ++$depth;
            }
        }

        return $bodies;
    }

    /**
     * @param list<\PhpToken> $tokens
     *
     * @return list<array{int, string}> the line of each cleanup no helper call precedes in its function body, and what it does, in source order
     */
    private static function cleanups(array $tokens): array
    {
        $bodies = self::functionBodies($tokens);
        $calls = self::helperCalls($tokens, $bodies);
        $found = [];
        foreach (self::literals($tokens) as [$index, $line, $text, $atStart]) {
            if (($calls[$bodies[$index]] ?? PHP_INT_MAX) < $index) {
                continue;
            }
            // A literal that continues a string cannot start a statement at its first character.
            $offset = $atStart ? 0 : 1;
            $subject = $atStart ? $text : "\x01" . $text;
            foreach (self::CLEANUPS as $cleanup => $pattern) {
                preg_match_all($pattern, $subject, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [, $at]) {
                    $found[] = [self::lineAt($line, $text, $at - $offset), $cleanup];
                }
            }
        }
        usort($found, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $found;
    }

    /**
     * String literal contents with their token index, their line and whether a statement can start at their first character.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return list<array{int, int, string, bool}>
     */
    private static function literals(array $tokens): array
    {
        $literals = [];
        foreach ($tokens as $i => $token) {
            $previous = $tokens[$i - 1] ?? null;
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $literals[] = [$i, $token->line, substr($token->text, 1, -1), $previous?->text !== '.'];
            } elseif ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                // Only the first part of an interpolated string or heredoc starts the literal.
                $literals[] = [$i, $token->line, $token->text, $previous !== null && ($previous->text === '"' || $previous->is(T_START_HEREDOC))];
            }
        }

        return $literals;
    }

    private static function lineAt(int $line, string $text, int $offset): int
    {
        $boundedOffset = min($offset, strlen($text));

        return $line + substr_count($text, "\n", 0, max(0, $boundedOffset));
    }
}
