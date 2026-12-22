<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\OfflineDownload;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** One download as administrators list it: who holds it, what it is and what it accounts for. */
#[Exclude]
final readonly class AdminDownloadView
{
    public function __construct(
        public OfflineDownload $download,
        public ?PublicId $video,
        public ?string $title,
        public ?PublicId $holderPublicId,
        public ?string $holderName,
        public int $sizeBytes,
        public int $ageSeconds,
    ) {
    }
}
