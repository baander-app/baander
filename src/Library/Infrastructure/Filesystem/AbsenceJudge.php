<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Filesystem;

use App\Library\Application\DTO\FolderState;

/**
 * Tells a file that is gone from one whose drive is not connected or fails. A file is gone when the
 * system answers that nothing is at its path and the closest existing folder above it, within the
 * library, is in the state Listed. A file whose real path left the library counts as gone too.
 */
final class AbsenceJudge
{
    /**
     * Judges the paths, and leaves out those at which a file or a listed folder is.
     *
     * @param list<string> $paths absolute paths, as the scanner stored them
     *
     * @return array<string, string|null> missing path => the folder that leaves it in doubt, or null when it is gone
     */
    public static function judge(string $libraryPath, array $paths): array
    {
        // A long-running worker must not judge by PHP's cached status or real path.
        clearstatcache(true);
        $root = realpath($libraryPath);
        if ($root === false || !is_dir($root)) {
            return array_fill_keys($paths, $libraryPath);
        }

        // Every path is looked up before the first folder is listed: a drive that is disconnected in
        // between then shows an empty folder. The other order would show a full folder without its files.
        $findings = [];
        $listings = [];
        foreach ($paths as $path) {
            $finding = self::find($root, $path, $listings);
            if ($finding !== null) {
                $findings[$path] = $finding;
            }
        }

        $missing = [];
        $states = [];
        foreach ($findings as $path => ['folder' => $folder, 'absent' => $absent]) {
            $states[$folder] ??= self::state($folder);
            if ($absent === null || $states[$folder] !== FolderState::Listed) {
                $missing[$path] = $folder === $root ? $libraryPath : $folder;
            } elseif ($absent) {
                $missing[$path] = null;
            }
        }

        return $missing;
    }

    public static function state(string $folder): FolderState
    {
        $listing = @opendir($folder);
        if ($listing === false) {
            return FolderState::Unreadable;
        }
        $state = FolderState::Empty;
        while (($name = readdir($listing)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $entry = $folder . '/' . $name;
            if (@filetype($entry) !== false) {
                $state = FolderState::Listed;
            } elseif (self::exists($entry) === null) {
                $state = FolderState::Unreadable;
                break;
            }
        }
        closedir($listing);

        return $state;
    }

    /** Whether something is at the path; null when the system fails to read its status instead of answering. */
    public static function exists(string $path): ?bool
    {
        return match (true) {
            posix_access($path, POSIX_F_OK) => true,
            in_array(posix_get_last_error(), [PCNTL_ENOENT, PCNTL_ENOTDIR], true) => false,
            default => null,
        };
    }

    /**
     * The folder whose state decides about the path, and what a listed one proves: that the path is
     * absent (true), that the path is this folder itself (false), or nothing (null). No finding for
     * a path with a file inside the library.
     *
     * @param array<string, array<string, true>|null> $listings the names in each folder that was read
     *
     * @return array{folder: string, absent: bool|null}|null
     */
    private static function find(string $root, string $path, array &$listings): ?array
    {
        $real = realpath($path);
        if ($real !== false) {
            return match (true) {
                !self::isInside($root, $real) => ['folder' => $root, 'absent' => true],
                is_dir($real) => ['folder' => $real, 'absent' => false],
                default => self::findRenamed($root, $path, $listings),
            };
        }
        $exists = self::exists($path);
        if ($exists === true) {
            return null;
        }
        // A link that leads nowhere is as absent as its target, whose drive may be another one.
        $folder = self::closestFolder(is_link($path) ? self::target($path) : $path);

        return self::isInside($root, $folder)
            ? ['folder' => $folder, 'absent' => $exists === false ? true : null]
            : ['folder' => $root, 'absent' => true];
    }

    /**
     * A renamed file can still answer to its old name: on a drive that ignores letter case, and
     * through a link that stands where its folder was. A scan sees the file under its new name only,
     * and does not follow links to folders, so the old path is absent.
     *
     * @param array<string, array<string, true>|null> $listings
     *
     * @return array{folder: string, absent: true}|null null when each name on the path is spelled as its folder lists it
     */
    private static function findRenamed(string $root, string $path, array &$listings): ?array
    {
        $prefix = rtrim($root, '/') . '/';
        if (!str_starts_with($path, $prefix)) {
            return null;
        }
        $folder = $root;
        $relativePath = substr($path, strlen($prefix));
        $names = explode('/', $relativePath);
        $file = array_key_last($names);
        foreach ($names as $index => $name) {
            if (!array_key_exists($folder, $listings)) {
                $entries = @scandir($folder);
                $listings[$folder] = $entries === false ? null : array_fill_keys($entries, true);
            }
            $entry = rtrim($folder, '/') . '/' . $name;
            if ($listings[$folder] === null) {
                return null;
            }
            if (!isset($listings[$folder][$name]) || ($index !== $file && is_link($entry))) {
                return ['folder' => $folder, 'absent' => true];
            }
            $folder = $entry;
        }

        return null;
    }

    private static function closestFolder(string $path): string
    {
        do {
            $path = dirname($path);
            $real = realpath($path);
        } while ($real === false || !is_dir($real));

        return $real;
    }

    private static function target(string $link): string
    {
        $target = (string) readlink($link);

        return str_starts_with($target, '/') ? $target : dirname($link) . '/' . $target;
    }

    private static function isInside(string $root, string $path): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }
}
