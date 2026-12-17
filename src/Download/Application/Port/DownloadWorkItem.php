<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

/** One piece of download work a child claims by its key: preparing a download, or measuring an estimate. */
final readonly class DownloadWorkItem
{
    public function __construct(
        public string $key,
        public bool $estimate = false,
    ) {
    }
}
