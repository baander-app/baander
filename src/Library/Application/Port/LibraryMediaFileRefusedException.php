<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

/**
 * The catalog path, or a symlink on it, leads outside its library's root, or a member of a disc
 * folder backup leads outside the backup, so the file is not the library's to serve. A folder
 * backup with more entries than a disc holds is refused the same way. A missing library or file
 * is reported by the parent type instead.
 */
final class LibraryMediaFileRefusedException extends \InvalidArgumentException
{
}
