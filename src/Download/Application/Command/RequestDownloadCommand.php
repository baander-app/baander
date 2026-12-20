<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Download\Application\DTO\DownloadDevice;
use App\Download\Domain\Model\DownloadSelection;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * A member asks for a download of a video to one of their devices, under the client's request ID:
 * of a selection, or of one of the device's presets.
 */
final readonly class RequestDownloadCommand
{
    /**
     * @param DownloadDevice $capabilities what the device decodes and shows, which the choices are checked against
     * @param DownloadSelection|PublicId $selection the selection, or the public ID of the device's preset it is resolved from
     */
    public function __construct(
        public Uuid $member,
        public PublicId $video,
        public PublicId $device,
        public DownloadDevice $capabilities,
        public DownloadSelection|PublicId $selection,
        public string $requestId,
    ) {
    }
}
