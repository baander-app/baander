<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\OfflineDownload;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A member's download as the API answers it. */
#[Exclude]
final readonly class DownloadView
{
    /**
     * @param ?PublicId $video null once the source video is deleted
     * @param ?int $queuePosition how many downloads a media worker takes before this waiting one, itself included
     * @param ?string $transferUrl where the reading session fetches the prepared file, while the download holds it
     */
    public function __construct(
        public OfflineDownload $download,
        public ?PublicId $video,
        public ?int $queuePosition,
        public ?string $transferUrl = null,
    ) {
    }
}
