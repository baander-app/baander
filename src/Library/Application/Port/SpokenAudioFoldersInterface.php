<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

/** Says which folders of an audiobook or podcast library one import has to see together. The context that owns the titles implements it. */
interface SpokenAudioFoldersInterface
{
    /**
     * The folder with whose files those of the given one are imported: itself, or one above it when it
     * may hold a disc or a part of a book there, or a season of a show.
     *
     * @param string $libraryType a LibraryType value
     * @param string $folder      below the library's folder, empty for that folder itself
     */
    public function importFolder(string $libraryType, string $folder): string;
}
