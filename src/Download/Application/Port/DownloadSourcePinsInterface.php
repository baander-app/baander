<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

use App\Download\Domain\Model\SourcePin;

/** Pins a download's source file as it stands now: its content hash, size and modification time. */
interface DownloadSourcePinsInterface
{
    /** Null when the file cannot be read. */
    public function pin(string $contentHash, string $path): ?SourcePin;
}
