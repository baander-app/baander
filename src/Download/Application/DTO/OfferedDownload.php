<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\DownloadSelection;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A selection the choices offer, with the audio tracks they copy, and the source a download of it is made from. */
#[Exclude]
final readonly class OfferedDownload
{
    public function __construct(
        public DownloadSelection $selection,
        public DownloadSource $source,
    ) {
    }
}
