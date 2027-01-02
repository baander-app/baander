<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessSpec;
use RuntimeException;

/**
 * The checkout's history as selection reads it: commit ancestry and the paths changed since a
 * base. Diffs pass `--no-renames`, so a rename lists both of its paths.
 */
final readonly class GitHistory
{
    private const int TIMEOUT_SECONDS = 120;

    public function __construct(private CommandExecutor $executor, private string $root) {}

    /** The commit a revision names; fails when the checkout lacks it. */
    public function commit(string $revision): string
    {
        return trim($this->git(['rev-parse', '--verify', '--quiet', $revision . '^{commit}'], 'Unknown revision: ' . $revision));
    }

    /** Whether $ancestor is $head or one of its ancestors; false as well when the checkout lacks either. */
    public function contains(string $ancestor, string $head): bool
    {
        $result = $this->executor->run(
            new ProcessSpec(['git', '-C', $this->root, 'merge-base', '--is-ancestor', $ancestor, $head], timeout: self::TIMEOUT_SECONDS),
            new CompletionPolicy([0, 1, 128]),
        );
        return $result->exitCode === 0;
    }

    /**
     * The paths changed between $base and $head; with no $head, between $base and the working
     * tree, untracked files included.
     *
     * @return list<string>
     */
    public function changed(string $base, ?string $head = null): array
    {
        $diff = ['diff', '--no-renames', '-z', '--name-only', $base, ...($head === null ? [] : [$head]), '--'];
        $paths = self::paths($this->git($diff, 'Cannot diff against ' . $base));
        if ($head === null) {
            $paths = [...$paths, ...self::paths($this->git(['ls-files', '--others', '--exclude-standard', '-z'], 'Cannot list untracked files'))];
        }
        sort($paths, SORT_STRING);
        return array_values(array_unique($paths));
    }

    /**
     * The files below $directory in $revision.
     *
     * @return list<string>
     */
    public function files(string $revision, string $directory): array
    {
        return self::paths($this->git(['ls-tree', '-r', '-z', '--name-only', $revision, '--', $directory], 'Cannot read ' . $directory . ' in ' . $revision));
    }

    /** @return list<string> */
    private static function paths(string $output): array
    {
        return array_filter(explode("\0", $output), static fn(string $path): bool => $path !== '') |> array_values(...);
    }

    /** @param list<string> $arguments */
    private function git(array $arguments, string $failure): string
    {
        $result = $this->executor->run(
            new ProcessSpec(['git', '-C', $this->root, ...$arguments], timeout: self::TIMEOUT_SECONDS),
            new CompletionPolicy(null),
        );
        if ($result->exitCode !== 0) {
            throw new RuntimeException($failure . ($result->stderr === '' ? '' : ': ' . trim($result->stderr)) . '.');
        }
        return $result->stdout;
    }
}
