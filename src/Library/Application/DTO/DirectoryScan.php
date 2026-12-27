<?php

declare(strict_types=1);

namespace App\Library\Application\DTO;

/**
 * What one walk through a library's folder found.
 *
 * @template-covariant TSource of MediaFile|DiscCandidate
 */
final readonly class DirectoryScan
{
    /** A file of this name says that the known files in its folder were removed on purpose. */
    public const string EMPTIED_MARKER = 'empty.txt';

    /**
     * @param string        $root              the real path of the library's folder, or its given path when none exists
     * @param FolderState   $rootState         Listed as soon as the status of one entry could be read
     * @param list<TSource> $sources
     * @param list<string>  $unreadableFolders folders the walk skipped, or read in part because the status of an entry is hidden
     * @param list<string>  $discFolders       folders the walk recognized or refused as a disc backup; the files in them are no titles
     * @param list<string>  $emptiedFolders    folders that hold the marker
     */
    public function __construct(
        public string $root,
        public FolderState $rootState,
        public array $sources = [],
        public array $unreadableFolders = [],
        public array $discFolders = [],
        public array $emptiedFolders = [],
    ) {
    }

    /** Whether the path is, or lies in, a folder the walk recognized or refused as a disc backup. */
    public function belongsToDisc(string $path): bool
    {
        return self::liesIn($path, $this->discFolders);
    }

    /** Whether a marker says that what was at the path was removed on purpose. */
    public function wasEmptiedOnPurpose(string $path): bool
    {
        return self::liesIn($path, $this->emptiedFolders);
    }

    /** @param list<string> $folders */
    private static function liesIn(string $path, array $folders): bool
    {
        return array_any(
            $folders,
            static fn (string $folder): bool => $path === $folder || str_starts_with($path, $folder . '/'),
        );
    }
}
