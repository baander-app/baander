<?php

declare(strict_types=1);

namespace App\Download\Application\Message;

use App\Shared\Domain\Model\Uuid;

/** Prepares an Original by its checksum: the SHA-256 of the library file the download is pinned to. */
final readonly class ComputeOriginalChecksum
{
    public function __construct(
        public Uuid $download,
    ) {
    }
}
