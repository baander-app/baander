<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Scanner;

use App\Library\Application\DTO\DiscCandidateKind;
use FilesystemIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * The files a disc library opens for a folder backup. FFmpeg opens them by name outside any
 * sandbox, so a member whose real path leaves the backup would stream a file the library does
 * not hold. libdvdread reads the VIDEO_TS directory; libbluray reads the BDMV directory and the
 * CERTIFICATE directory beside it.
 */
final class DiscFolderMembers
{
    /**
     * Symlinked directories are not descended: a link that stays inside is walked at its real
     * location. A dangling link or a directory that cannot be listed counts as an escape,
     * because nothing shows that what it leads to stays inside.
     *
     * @param string $folder the real path of the VIDEO_TS or BDMV directory
     * @param string $libraryRoot the real library root; beside a folder at the root nothing is read
     * @return string|null the first member path whose real path leaves the backup
     */
    public static function firstEscape(string $folder, DiscCandidateKind $kind, string $libraryRoot): ?string
    {
        // A long-running worker must not judge a retargeted link by PHP's cached real path.
        clearstatcache(true);

        return match ($kind) {
            DiscCandidateKind::DvdFolder => self::walk([$folder]),
            DiscCandidateKind::BlurayFolder => self::blurayEscape($folder, $folder === $libraryRoot ? null : dirname($folder)),
            DiscCandidateKind::IsoImage => null,
        };
    }

    private static function blurayEscape(string $folder, ?string $parent): ?string
    {
        $trees = [$folder];
        $certificate = $parent === null ? null : $parent . '/CERTIFICATE';
        if ($certificate !== null && is_link($certificate)) {
            return $certificate;
        }
        if ($certificate !== null && is_dir($certificate)) {
            $trees[] = $certificate;
        }

        return self::walk($trees);
    }

    /** @param non-empty-list<string> $trees real directory paths */
    private static function walk(array $trees): ?string
    {
        $pending = $trees;
        while (($directory = array_pop($pending)) !== null) {
            $entries = self::entries($directory);
            if ($entries === null) {
                return $directory;
            }
            foreach ($entries as $entry) {
                if (!self::inside($entry->getRealPath(), $trees)) {
                    return $entry->getPathname();
                }
                if ($entry->isDir() && !$entry->isLink()) {
                    $pending[] = $entry->getPathname();
                }
            }
        }

        return null;
    }

    /** @return list<SplFileInfo>|null null when the directory cannot be listed */
    private static function entries(string $directory): ?array
    {
        try {
            return iterator_to_array(new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS), false);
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
