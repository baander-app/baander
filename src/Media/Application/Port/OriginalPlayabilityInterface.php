<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Media\Application\DTO\DeliveryDestination;

/** Whether a destination plays a video's source file exactly as it is stored. */
interface OriginalPlayabilityInterface
{
    /**
     * True when the destination plays the file's container, its video and its default audio track,
     * judged as delivery judges the original file. A disc title is never a file of its own.
     */
    public function playsOriginal(VideoSourceMetadata $source, DeliveryDestination $destination): bool;
}
