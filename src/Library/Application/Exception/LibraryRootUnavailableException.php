<?php

declare(strict_types=1);

namespace App\Library\Application\Exception;

use App\Library\Application\DTO\DirectoryScan;
use App\Shared\Application\Exception\ConflictException;

/**
 * The library's root cannot answer which files exist, such as unmounted storage. Every file would
 * read as missing: a delete would drop index rows that the next scan imports again, and a scan
 * would mark the whole library unavailable.
 */
final class LibraryRootUnavailableException extends ConflictException
{
    public static function forRoot(string $root): self
    {
        return new self(
            sprintf('The library folder %s is not available, so its files cannot be checked. Nothing was deleted.', $root),
            ['reason' => 'library_root_unavailable', 'root' => $root],
        );
    }

    public static function forScan(string $root): self
    {
        return new self(
            sprintf(
                'The folder %s is empty or cannot be read. If its drive is not connected, connect it. '
                . 'If you emptied it on purpose, put a file named %s into it and scan again.',
                $root,
                DirectoryScan::EMPTIED_MARKER,
            ),
            ['reason' => 'library_root_unavailable', 'root' => $root],
        );
    }

    /** The folder is not empty, but holds nothing that a scan found there before. */
    public static function forUnknownContent(string $root): self
    {
        return new self(
            sprintf(
                'None of the files that earlier scans found is in the folder %s. If its drive is not connected, connect it. '
                . 'If you removed or replaced all of them on purpose, put a file named %s into the folder and scan again.',
                $root,
                DirectoryScan::EMPTIED_MARKER,
            ),
            ['reason' => 'library_root_unavailable', 'root' => $root],
        );
    }
}
