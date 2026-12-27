<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * Where an import opens a file it was told about. Tag readers and probes take the real path of a
 * file and refuse one that leads elsewhere, so that a file swapped for a link after this look brings
 * nothing from outside its library into the catalog.
 */
final class FilePlace
{
    /** The scan reports files in real folders, so only the file itself can be a link. */
    public static function of(LibraryMediaFilesInterface $files, Uuid $libraryId, string $path): string
    {
        return is_link($path) ? $files->realPath($libraryId, $path) ?? $path : $path;
    }
}
