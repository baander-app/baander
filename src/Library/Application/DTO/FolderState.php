<?php

declare(strict_types=1);

namespace App\Library\Application\DTO;

/**
 * What listing a folder shows. Only a folder in the state Listed proves that a file is not in it:
 * the mount point of a drive that is not connected is empty, and a failing drive cannot be read.
 */
enum FolderState
{
    /** The folder holds an entry, and the status of every entry can be read. */
    case Listed;

    case Empty;

    /** The folder is missing or cannot be listed, or the status of an entry cannot be read. */
    case Unreadable;
}
