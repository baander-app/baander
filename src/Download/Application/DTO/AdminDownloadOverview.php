<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A page of the administrator's download list with the storage all downloads use against the server limit. */
#[Exclude]
final readonly class AdminDownloadOverview
{
    /** @param list<AdminDownloadView> $downloads */
    public function __construct(
        public array $downloads,
        /** The page's last download, after which the next page begins; null on the last page. */
        public ?PublicId $nextCursor,
        public int $storageInUseBytes,
        public int $storageLimitBytes,
    ) {
    }
}
