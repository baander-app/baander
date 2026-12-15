<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Scanner;

use App\Library\Application\DTO\DiscCandidateKind;
use FilesystemIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * The files a disc library opens for a folder backup. libdvdread reads the VIDEO_TS directory;
 * libbluray reads the BDMV directory and the CERTIFICATE directory beside it. FFmpeg opens the
 * members by name and follows symbolic links, so the scan and the play-time lookup refuse a
 * backup with a member whose real path leaves it. FFmpeg then runs in a Landlock domain that
 * reads only beneath the backup's folder, so a member replaced by such a link after the walk
 * fails to open. A tree with more entries than a disc holds is refused too, because a source
 * lookup of the backup walks it.
 */
final class DiscFolderMembers
{
    /** Entries a folder backup may hold: far more than a real disc's tree. */
    public const int ENTRY_LIMIT = 100_000;

    /**
     * Symlinked directories are not descended: a link that stays inside is walked at its real
     * location. A dangling link or a directory that cannot be listed counts as an escape,
     * because nothing shows that what it leads to stays inside. Every file, directory and link
     * below the walked directories counts as an entry, and the walk stops at the first entry
     * past the limit.
     *
     * @param string $folder the real path of the VIDEO_TS or BDMV directory
     * @param string $libraryRoot the real library root; beside a folder at the root nothing is read
     * @return DiscFolderRefusal|null the first member whose real path leaves the backup, or the
     *     directory where the walk passed the entry limit
     */
    public static function refusal(string $folder, DiscCandidateKind $kind, string $libraryRoot, int $entryLimit = self::ENTRY_LIMIT): ?DiscFolderRefusal
    {
        // A long-running worker must not judge a retargeted link by PHP's cached real path.
        clearstatcache(true);

        return match ($kind) {
            DiscCandidateKind::DvdFolder => self::walk([$folder], $entryLimit),
            DiscCandidateKind::BlurayFolder => self::blurayRefusal($folder, $folder === $libraryRoot ? null : dirname($folder), $entryLimit),
            DiscCandidateKind::IsoImage => null,
        };
    }

    private static function blurayRefusal(string $folder, ?string $parent, int $entryLimit): ?DiscFolderRefusal
    {
        $trees = [$folder];
        $certificate = $parent === null ? null : $parent . '/CERTIFICATE';
        if ($certificate !== null && is_link($certificate)) {
            return DiscFolderRefusal::escape($certificate);
        }
        if ($certificate !== null && is_dir($certificate)) {
            $trees[] = $certificate;
        }

        return self::walk($trees, $entryLimit);
    }

    /** @param non-empty-list<string> $trees real directory paths */
    private static function walk(array $trees, int $entryLimit): ?DiscFolderRefusal
    {
        $pending = $trees;
        $counted = 0;
        while (($directory = array_pop($pending)) !== null) {
            $entries = self::entries($directory);
            if ($entries === null) {
                return DiscFolderRefusal::escape($directory);
            }
            foreach ($entries as $entry) {
                if (++$counted > $entryLimit) {
                    return DiscFolderRefusal::tooManyEntries($directory, $entryLimit);
                }
                if (!self::inside($entry->getRealPath(), $trees)) {
                    return DiscFolderRefusal::escape($entry->getPathname());
                }
                if ($entry->isDir() && !$entry->isLink()) {
                    $pending[] = $entry->getPathname();
                }
            }
        }

        return null;
    }

    /**
     * Lazy, so a directory of a million entries is not held in memory before the count stops
     * the walk.
     *
     * @return FilesystemIterator<string, SplFileInfo>|null null when the directory cannot be listed
     */
    private static function entries(string $directory): ?FilesystemIterator
    {
        try {
            return new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /** @param list<string> $trees */
    private static function inside(string|false $target, array $trees): bool
    {
        return $target !== false
            && array_any($trees, static fn (string $tree): bool => $target === $tree || str_starts_with($target, $tree . '/'));
    }
}
