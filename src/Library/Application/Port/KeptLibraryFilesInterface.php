<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\Message\DiscoveredFile;
use App\Shared\Domain\Model\Uuid;

/** The files of a library that the server keeps. No scan walks its folder, so whoever files one there tells the file index. */
interface KeptLibraryFilesInterface
{
    /** @return ?string the folder of the library; null when no kept one has the ID */
    public function folder(Uuid $libraryId): ?string;

    /** Takes a file into the index as imported, in the transaction that files it. */
    public function record(Uuid $libraryId, DiscoveredFile $file): void;

    /**
     * Takes files out of the index, in the transaction after which they go.
     *
     * @param list<string> $paths
     */
    public function forget(Uuid $libraryId, array $paths): void;
}
