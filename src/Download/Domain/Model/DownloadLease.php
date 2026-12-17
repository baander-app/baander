<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\Uuid;

/**
 * A work child's hold on a preparing download. Every claim raises the download's generation, so a
 * write that names an earlier generation is refused once another holder claimed the download.
 */
final readonly class DownloadLease
{
    public function __construct(
        public Uuid $downloadId,
        public int $generation,
        public string $holder,
    ) {
    }
}
