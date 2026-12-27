<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Port\SongPortInterface;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;

/** Tells which files of an import a title plays from: a song is found by its path, a video by its content. */
final readonly class TitledFiles
{
    public function __construct(
        private SongPortInterface $songs,
        private VideoFileIngest $videos,
    ) {
    }

    /**
     * @param list<DiscoveredFile> $files files of the message
     *
     * @return array<string, DiscoveredFile> by path
     */
    public function among(FilesDiscovered $message, array $files): array
    {
        if ($files === []) {
            return [];
        }
        $byPath = array_combine(
            array_map(static fn (DiscoveredFile $file): string => $file->absolutePath, $files),
            $files,
        );

        if ($message->libraryType !== 'music') {
            return array_filter($byPath, $this->videos->isImported(...));
        }
        $songs = $this->songs->findByPathsInLibrary($message->libraryId, array_keys($byPath));

        return array_intersect_key($byPath, $songs);
    }
}
