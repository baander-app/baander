<?php

declare(strict_types=1);

namespace Baander\Images\Build;

use Baander\Filesystem\Paths;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\CommandFailure;
use RuntimeException;
use Baander\Images\Inventory\SafeTar;

final class Source
{
    private const string PROSE_AUDIT = '.agents/skills/prose-fix/scripts/audit_rewrite.php';

    private const array EXCLUDED = [
        '.git',
        '.agents',
        '.codex',
        '.claude',
        '.idea',
        'vendor',
        'node_modules',
        'var',
        '__pycache__',
        '.phpunit.cache',
    ];

    public static function snapshotWorktree(CommandExecutor $runner, string $source, ?string $destination): string
    {
        $source = Paths::resolvedPath($source);
        if ($destination !== null && (file_exists($destination) || !mkdir($destination, 0700, true))) {
            throw new RuntimeException('Source snapshot destination must not exist.');
        }
        $names = $runner->run(new ProcessSpec(['git', 'ls-files', '--cached', '--others', '--exclude-standard', '-z'], cwd: $source, processGroup: true))->stdout
            |> (static fn(string $output): array => explode("\0", $output))
            |> array_unique(...);
        sort($names, SORT_STRING);
        $digest = hash_init('xxh128');
        foreach ($names as $name) {
            $base = basename($name);
            $excluded = array_intersect(self::EXCLUDED, explode('/', $name));
            if (str_starts_with($name, 'relay/third_party/inventory/go/licenses/')) {
                $excluded = array_diff($excluded, ['vendor']);
            }
            if ($name === '' || str_starts_with($name, '/') || in_array('..', explode('/', $name), true)
                || ($name !== self::PROSE_AUDIT && $excluded !== [])
                || str_starts_with($name, 'config/secrets/') || in_array($name, ['.env', 'auth.json', 'dev.local.json'], true)
                || (str_starts_with($base, '.env') && str_contains($base, '.local'))
                || (str_starts_with($name, 'docker/dev/') && str_ends_with($name, '.key'))) {
                continue;
            }
            $original = $source . '/' . $name;
            if (!file_exists($original) && !is_link($original)) {
                continue;
            }
            if ($name === self::PROSE_AUDIT && self::resolveLinks($original) !== $original) {
                throw new RuntimeException('The prose audit helper must be a regular worktree file without symlink components.');
            }
            $target = $destination === null ? null : $destination . '/' . $name;
            if ($target !== null) {
                $target |> dirname(...) |> self::createSnapshotDirectory(...);
            }
            if (is_link($original)) {
                $resolved = self::resolveLinks($original);
                if ($resolved !== $source && !str_starts_with($resolved, $source . '/')) {
                    throw new RuntimeException('Source contains a symlink outside the worktree: ' . $name);
                }
                $content = readlink($original);
                if ($content === false || str_starts_with($content, '/')) {
                    throw new RuntimeException('Source contains an absolute symlink: ' . $name);
                }
                if ($target !== null && !symlink($content, $target)) {
                    throw new RuntimeException('Cannot copy source symlink: ' . $name);
                }
            } elseif (is_file($original)) {
                if ($base === '.env' || (str_starts_with($base, '.env.') && !str_ends_with($base, '.example'))) {
                    $template = $runner->run(new ProcessSpec(['git', 'show', 'HEAD:' . $name], cwd: $source, processGroup: true), new CompletionPolicy(null));
                    if ($template->exitCode !== 0) {
                        continue;
                    }
                    $content = $template->stdout;
                } else {
                    $content = file_get_contents($original);
                    if ($content === false) {
                        throw new RuntimeException('Cannot read source snapshot entry: ' . $name);
                    }
                }
                if ($target !== null) {
                    $permissions = (fileperms($original) & 0111) === 0 ? 0644 : 0755;
                    if (file_put_contents($target, $content) === false || !chmod($target, $permissions)) {
                        throw new RuntimeException('Cannot copy source snapshot entry: ' . $name);
                    }
                }
            } else {
                throw new RuntimeException('Source snapshot contains an unsupported entry: ' . $name);
            }
            $mode = lstat($original);
            if ($mode === false) {
                throw new RuntimeException('Source snapshot entry disappeared: ' . $name);
            }
            hash_update($digest, $name . "\0" . ($mode['mode'] & 0777) . "\0" . $content . "\0");
        }
        return hash_final($digest);
    }

    private static function createSnapshotDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }
        $directory |> dirname(...) |> self::createSnapshotDirectory(...);
        if (!mkdir($directory, 0755) || !chmod($directory, 0755)) {
            throw new RuntimeException('Cannot create source snapshot directory.');
        }
    }

    private static function resolveLinks(string $path): string
    {
        $pending = explode('/', $path);
        $resolved = [];
        $links = 0;
        while ($pending !== []) {
            $part = array_shift($pending);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($resolved);
                continue;
            }
            $candidate = '/' . implode('/', [...$resolved, $part]);
            if (is_link($candidate)) {
                $link = readlink($candidate);
                if ($link === false || ++$links > 40) {
                    throw new RuntimeException('Source contains an unresolvable symlink: ' . $path);
                }
                if (str_starts_with($link, '/')) {
                    $resolved = [];
                }
                $pending = [...explode('/', $link), ...$pending];
            } else {
                $resolved[] = $part;
            }
        }
        return '/' . implode('/', $resolved);
    }

    /** @return array{string,string} */
    public static function checkoutRevision(CommandExecutor $runner, string $remote, string $managed, string $destination): array
    {
        if (!file_exists($managed)) {
            if (!is_dir(dirname($managed))) {
                mkdir(dirname($managed), 0700, true);
            }
            $temporary = dirname($managed) . '/.clone-' . bin2hex(random_bytes(12));
            mkdir($temporary, 0700);
            try {
                try {
                    $runner->run(new ProcessSpec(['git', 'clone', '--no-checkout', '--no-hardlinks', '--', $remote, $temporary . '/checkout'], timeout: 300, processGroup: true));
                } catch (CommandFailure $error) {
                    if ($error->getCode() === 124 || $error->result?->cancelled || $error->result?->signal !== null) {
                        throw $error;
                    }
                    throw new SourceUnavailable('Source clone is unavailable; retry source acquisition later.', $error->getCode(), $error);
                }
                if (!rename($temporary . '/checkout', $managed)) {
                    throw new RuntimeException('Cannot publish the managed checkout.');
                }
            } finally {
                self::remove($temporary);
            }
        }
        if (trim($runner->run(new ProcessSpec(['git', 'remote', 'get-url', 'origin'], cwd: $managed, processGroup: true))->stdout) !== $remote) {
            throw new RuntimeException('Managed checkout belongs to a different remote.');
        }
        try {
            $runner->run(new ProcessSpec(['git', 'fetch', '--no-tags', 'origin', '+refs/heads/master:refs/remotes/origin/master'], cwd: $managed, timeout: 300, processGroup: true));
        } catch (CommandFailure $error) {
            if ($error->getCode() === 124 || $error->result?->cancelled || $error->result?->signal !== null) {
                throw $error;
            }
            throw new SourceUnavailable('Source fetch is unavailable; retry source acquisition later.', $error->getCode(), $error);
        }
        $revision = trim($runner->run(new ProcessSpec(['git', 'rev-parse', '--verify', 'refs/remotes/origin/master^{commit}'], cwd: $managed, processGroup: true))->stdout);
        if (file_exists($destination) || !mkdir($destination, 0700, true)) {
            throw new RuntimeException('Source release destination must not exist.');
        }
        $archive = dirname($destination) . '/.source-' . bin2hex(random_bytes(12)) . '.tar';
        try {
            $runner->run(new ProcessSpec(['git', 'archive', '--format=tar', '--output=' . $archive, $revision], cwd: $managed, processGroup: true));
            SafeTar::extract($archive, $destination, allowAbsoluteLinks: false);
        } catch (\Throwable $error) {
            self::remove($destination);
            throw $error;
        } finally {
            if (is_file($archive)) {
                unlink($archive);
            }
        }
        return [$destination, $revision];
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    self::remove($path . '/' . $name);
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
