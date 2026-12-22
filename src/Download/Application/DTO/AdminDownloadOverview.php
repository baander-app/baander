<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The administrator's download list with the storage it uses against the server limit. */
#[Exclude]
final readonly class AdminDownloadOverview
{
    /** @param list<AdminDownloadView> $downloads */
    public function __construct(
        public array $downloads,
        public int $storageInUseBytes,
        public int $storageLimitBytes,
    ) {
    }
}
