<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\Exception\KeptLibraryFolderException;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Shared\Domain\Model\PublicId;

/** The folders of the libraries that the server keeps, in its own storage: one for each, named by the library's public ID. */
interface KeptLibraryFoldersInterface
{
    /** The folder that holds them all, which may not exist yet. */
    public function root(): LibraryPath;

    /** @throws KeptLibraryFolderException when the storage refuses the folder */
    public function make(PublicId $library): void;

    /** @return list<PublicId> the libraries that a folder is there for */
    public function all(): array;

    /**
     * Deletes the folder with everything in it, or does nothing when there is none.
     *
     * @throws KeptLibraryFolderException when something in it could not be deleted
     */
    public function remove(PublicId $library): void;
}
