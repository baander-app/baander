<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Suites start only through `php scripts/test.php`: `scripts/` holds no `test-*` entry point, and
 * no file names one by its path, apart from the records of past work, which keep the names they
 * were written with. The files are the tracked ones on disk where git can list them, and otherwise
 * every file outside dependency and output directories, as in the CI image or a mounted worktree
 * whose git directory is out of reach.
 */
final class EntryPointsTest extends TestCase
{
    private const string OLD_ENTRY_POINT = 'scripts/test-';

    private const array RECORDS = [
        'ROADMAP.md',
        'docs/plans/',
        'docs/solutions/',
        'docs/model-behavior/',
        'docs/verification/worker-runtime-history.md',
    ];

    private const array SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules', 'var'];

    public function testScriptsHoldsNoTestEntryPoint(): void
    {
        $entryPoints = array_filter(self::files(), static fn(string $path): bool => str_starts_with($path, self::OLD_ENTRY_POINT));

        self::assertSame([], array_values($entryPoints));
    }

    public function testNoFileNamesAnOldEntryPoint(): void
    {
        $root = self::root();
        $self = substr(__FILE__, strlen($root) + 1);
        $naming = [];
        foreach (self::files() as $path) {
            if ($path === $self || self::isRecord($path)) {
                continue;
            }
            if (str_contains((string) file_get_contents($root . '/' . $path), self::OLD_ENTRY_POINT)) {
                $naming[] = $path;
            }
        }

        self::assertSame([], $naming, 'These files name a scripts/test-* path; start the suite with php scripts/test.php run <id>.');
    }

    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }

    private static function isRecord(string $path): bool
    {
        return array_any(self::RECORDS, static fn(string $record): bool => str_ends_with($record, '/') ? str_starts_with($path, $record) : $path === $record);
    }

    /** @return list<string> paths relative to the repository root */
    private static function files(): array
    {
        $root = self::root();
        return self::tracked($root) ?? self::present($root);
    }

    /** @return list<string>|null null when git cannot list the root's files */
    private static function tracked(string $root): ?array
    {
        if (!file_exists($root . '/.git')) {
            return null;
        }
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv(), $root));
        try {
            $listing = $executor->run(new ProcessSpec(['git', 'ls-files', '-z']), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
        if ($listing->exitCode !== 0) {
            return null;
        }
        return array_filter(explode("\0", $listing->stdout), static fn(string $path): bool => $path !== '' && is_file($root . '/' . $path))
            |> array_values(...);
    }

    /** @return list<string> */
    private static function present(string $root): array
    {
        $directories = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            static fn(SplFileInfo $file): bool => !$file->isLink() && !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, true),
        );
        $paths = [];
        foreach (new RecursiveIteratorIterator($directories) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $paths[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
        return $paths;
    }
}
