<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A member's downloads, or a page of them, with the number of those that never reached a device. */
#[Exclude]
final readonly class DownloadPage
{
    /** @param list<DownloadView> $downloads */
    public function __construct(
        public array $downloads,
        /** The page's last download, after which the next page begins; null on the last page and for a whole list. */
        public ?PublicId $nextCursor,
        public int $undelivered,
    ) {
    }
}
