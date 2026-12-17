<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Download\Application\DTO\DownloadDevice;
use App\Download\Domain\Model\DownloadSelection;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A member asks for a download of a video to one of their devices, under the client's request ID. */
final readonly class RequestDownloadCommand
{
    /** @param DownloadDevice $capabilities what the device decodes and shows, which the choices are checked against */
    public function __construct(
        public Uuid $member,
        public PublicId $video,
        public PublicId $device,
        public DownloadDevice $capabilities,
        public DownloadSelection $selection,
        public string $requestId,
    ) {
    }
}
