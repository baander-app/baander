<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use Generator;

/**
 * A directory tree that the worker's user owns but an untrusted process filled, such as a disc
 * menu runtime's scratch. That process can create a directory without read or search permission,
 * which no listing could enter; the owner can always restore its mode, so a walk sets u+rwx on
 * each directory before it lists it. It can also nest directories until a full path passes PHP's
 * path limit, and put any number of entries in one directory. A walk therefore reads each
 * directory as a stream and keeps only the open directories above the current entry, and
 * removal runs coreutils, which walk by directory handle. A walk never follows a link.
 */
final class WorkerOwnedTree
{
    /** The least an entry occupies: one block, so a flood of empty files and directories counts too. */
    public const int ENTRY_BYTES = 4096;

    /** The unit of lstat's block count. */
    private const int BLOCK_BYTES = 512;

    /** PHP refuses a path of this many bytes or more. */
    private const int PATH_LIMIT = PHP_MAXPATHLEN - 1;

    private const int TYPE_MASK = 0o170000;
    private const int DIRECTORY = 0o040000;
    private const int REGULAR_FILE = 0o100000;
    private const int OWNER_ACCESS = 0o700;
    private const int OWNER_SEARCH = 0o100;

    /** The only environment the removal tools get. */
    private const string TOOL_PATH = '/usr/bin:/bin';

    /**
     * The bytes the entries below the root occupy, each at the largest of its size, its allocated
     * blocks and one block. The count stops once it passes the limit. An entry the walk lists but
     * cannot reach, such as one past PHP's path limit, makes the tree PHP_INT_MAX bytes.
     */
    public static function bytes(string $root, int $limit = PHP_INT_MAX): int
    {
        $bytes = 0;
        foreach (self::entries($root) as $stat) {
            if ($stat === null) {
                return PHP_INT_MAX;
            }
            $bytes += max($stat['size'], $stat['blocks'] * self::BLOCK_BYTES, self::ENTRY_BYTES);
            if ($bytes > $limit) {
                break;
            }
        }

        return $bytes;
    }

    /** The sizes of the regular files below the root that the walk can reach. */
    public static function fileBytes(string $root): int
    {
        $bytes = 0;
        foreach (self::entries($root) as $stat) {
            if ($stat !== null && ($stat['mode'] & self::TYPE_MASK) === self::REGULAR_FILE) {
                $bytes += $stat['size'];
            }
        }

        return $bytes;
    }

    /**
     * Removes the root and everything below it. A missing root is already removed; a root that is
     * not a directory, a link included, is left alone.
     *
     * @throws WorkerOwnedTreeRemovalException when the root still exists afterwards
     */
    public static function remove(string $root): void
    {
        $stat = @lstat($root);
        if ($stat === false || !self::isDirectory($stat)) {
            return;
        }
        // chmod visits a directory before it reads it, so the removal finds every directory open.
        self::run(['chmod', '-R', '-P', 'u+rwx', '--', $root]);
        self::run(['rm', '-rf', '--', $root]);
        clearstatcache(true, $root);
        if (@lstat($root) !== false) {
            throw new WorkerOwnedTreeRemovalException($root);
        }
    }

    /**
     * Every entry below the root with its lstat, each directory before its contents, depth first.
     * An entry that was listed and vanished before its lstat is skipped; one that is still there
     * and cannot be reached yields null.
     *
     * @return Generator<string, array{mode: int, size: int, blocks: int}|null>
     */
    private static function entries(string $root): Generator
    {
        $stat = @lstat($root);
        if ($stat === false || !self::isDirectory($stat)) {
            return;
        }
        $handle = self::open($root, $stat['mode']);
        if ($handle === false) {
            return;
        }
        if ($handle === null) {
            yield $root => null;

            return;
        }
        /** @var list<array{string, resource}> $open the directories above the current entry */
        $open = [[$root, $handle]];
        try {
            while ($open !== []) {
                [$directory, $handle] = $open[array_key_last($open)];
                $name = readdir($handle);
                if ($name === false) {
                    closedir($handle);
                    array_pop($open);
                    continue;
                }
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $directory . '/' . $name;
                $entry = self::inspect($path, $directory);
                if ($entry === false) {
                    continue;
                }
                yield $path => $entry;
                if ($entry === null || !self::isDirectory($entry)) {
                    continue;
                }
                $child = self::open($path, $entry['mode']);
                if ($child === null) {
                    yield $path => null;
                } elseif ($child !== false) {
                    $open[] = [$path, $child];
                }
            }
        } finally {
            foreach ($open as [, $handle]) {
                closedir($handle);
            }
        }
    }

    /**
     * The entry's lstat; false when it is gone, null when it is there and out of reach. The
     * process that fills the tree may close the parent again after the walk opened it, so a
     * failed lstat opens the parent once more before it reads the entry as gone.
     *
     * @return array{mode: int, size: int, blocks: int}|false|null
     */
    private static function inspect(string $path, string $parent): array|false|null
    {
        if (strlen($path) >= self::PATH_LIMIT) {
            return null;
        }
        $entry = self::fresh($path);
        if ($entry === false) {
            $parentStat = self::fresh($parent);
            if ($parentStat === false || ($parentStat['mode'] & self::OWNER_SEARCH) !== 0) {
                return false;
            }
            self::restoreAccess($parent, $parentStat['mode']);
            $entry = self::fresh($path);
            if ($entry === false) {
                $parentStat = self::fresh($parent);

                return $parentStat !== false && ($parentStat['mode'] & self::OWNER_SEARCH) === 0 ? null : false;
            }
        }

        return ['mode' => $entry['mode'], 'size' => $entry['size'], 'blocks' => $entry['blocks']];
    }

    /**
     * lstat past PHP's stat cache: the process that fills the tree changes it while it is walked.
     *
     * @return array{mode: int, size: int, blocks: int, ...}|false
     */
    private static function fresh(string $path): array|false
    {
        clearstatcache(true, $path);

        return @lstat($path);
    }

    /** @param array{mode: int, ...} $stat */
    private static function isDirectory(array $stat): bool
    {
        return ($stat['mode'] & self::TYPE_MASK) === self::DIRECTORY;
    }

    private static function restoreAccess(string $directory, int $mode): void
    {
        if (($mode & self::OWNER_ACCESS) !== self::OWNER_ACCESS) {
            @chmod($directory, ($mode & 0o7777) | self::OWNER_ACCESS);
        }
    }

    /**
     * Restores the owner's access and opens the directory: false when it is gone, null when it
     * is there and cannot be opened.
     *
     * @return resource|false|null
     */
    private static function open(string $directory, int $mode)
    {
        self::restoreAccess($directory, $mode);
        $handle = @opendir($directory);
        if ($handle !== false) {
            return $handle;
        }

        return @lstat($directory) === false ? false : null;
    }

    /** @param non-empty-list<string> $command */
    private static function run(array $command): void
    {
        $quiet = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $process = proc_open($command, $quiet, $pipes, null, ['PATH' => self::TOOL_PATH]);
        if ($process !== false) {
            proc_close($process);
        }
    }
}
