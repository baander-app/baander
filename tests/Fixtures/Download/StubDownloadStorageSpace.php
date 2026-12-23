<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Download;

use App\Download\Application\Port\DownloadStorageSpaceInterface;

/** A file system with as much free space as the test says. */
final class StubDownloadStorageSpace implements DownloadStorageSpaceInterface
{
    public function __construct(
        public ?int $free = PHP_INT_MAX,
    ) {
    }

    public function freeBytes(): ?int
    {
        return $this->free;
    }
}
