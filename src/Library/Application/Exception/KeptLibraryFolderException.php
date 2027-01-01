<?php

declare(strict_types=1);

namespace App\Library\Application\Exception;

use App\Shared\Application\Exception\ServiceUnavailableException;

/** The server's storage did not let it make or delete the folder of a library that it keeps. */
final class KeptLibraryFolderException extends ServiceUnavailableException
{
    public static function notMade(string $folder): self
    {
        return new self(
            sprintf('The server cannot make the folder %s. Check that its storage is writable and has room.', $folder),
            ['reason' => 'kept_folder_unavailable'],
        );
    }

    public static function notDeleted(string $path): self
    {
        return new self(
            sprintf('The server cannot delete %s. Check that its storage is writable.', $path),
            ['reason' => 'kept_folder_unavailable'],
        );
    }
}
