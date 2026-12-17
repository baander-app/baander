<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

/** The free space of the file system that holds the downloads' files. */
interface DownloadStorageSpaceInterface
{
    /** Null when the file system cannot be read. */
    public function freeBytes(): ?int;
}
