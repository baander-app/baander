<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Storage;

use Generator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A directory tree that the worker's user owns but an untrusted process filled, such as a disc
 * menu runtime's scratch. That process can create a directory without read or search permission,
 * which no listing could enter; the owner can always restore its mode, so a walk sets u+rwx on
 * each directory before it lists it. A walk never follows a link.
 */
final class WorkerOwnedTree
{
    /** The least an entry occupies: one block, so a flood of empty files and directories counts too. */
    public const int ENTRY_BYTES = 4096;

    private const int TYPE_MASK = 0o170000;
    private const int DIRECTORY = 0o040000;
    private const int REGULAR_FILE = 0o100000;

    /**
     * The bytes the entries below the root occupy, each at its size and at least one block. The
     * count stops once it passes the limit.
     */
    public static function bytes(string $root, int $limit = PHP_INT_MAX): int
    {
        $bytes = 0;
        foreach (self::entries($root) as $stat) {
            $bytes += max($stat['size'], self::ENTRY_BYTES);
            if ($bytes > $limit) {
                break;
            }
        }

        return $bytes;
    }

    /** The sizes of the regular files below the root. */
    public static function fileBytes(string $root): int
    {
        $bytes = 0;
        foreach (self::entries($root) as $stat) {
            if (($stat['mode'] & self::TYPE_MASK) === self::REGULAR_FILE) {
                $bytes += $stat['size'];
            }
        }

        return $bytes;
    }

    /** Removes the root and everything below it; a missing root is already removed. */
    public static function remove(string $root): void
    {
        // The walk opens every directory, which is all the removal needs.
        iterator_count(self::entries($root));
        new Filesystem()->remove($root);
    }

    /**
     * Every entry below the root with its lstat, each directory before its contents.
     *
     * @return Generator<string, array{mode: int, size: int}>
     */
    private static function entries(string $root): Generator
    {
        $stat = @lstat($root);
        if ($stat === false || !self::isDirectory($stat)) {
            return;
        }
        self::open($root, $stat['mode']);
        $pending = [$root];
        while (($directory = array_pop($pending)) !== null) {
            foreach (array_diff(@scandir($directory) ?: [], ['.', '..']) as $name) {
                $path = $directory . '/' . $name;
                $entry = @lstat($path);
                if ($entry === false) {
                    continue;
                }
                yield $path => ['mode' => $entry['mode'], 'size' => $entry['size']];
                if (self::isDirectory($entry)) {
                    self::open($path, $entry['mode']);
                    $pending[] = $path;
                }
            }
        }
    }

    /** @param array{mode: int, ...} $stat */
    private static function isDirectory(array $stat): bool
    {
        return ($stat['mode'] & self::TYPE_MASK) === self::DIRECTORY;
    }

    private static function open(string $directory, int $mode): void
    {
        if (($mode & 0o700) !== 0o700) {
            @chmod($directory, ($mode & 0o7777) | 0o700);
        }
    }
}
