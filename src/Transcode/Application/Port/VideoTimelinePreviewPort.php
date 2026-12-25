<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Transcode\Application\Command\PrepareTimelinePreview;

interface VideoTimelinePreviewPort
{
    /** @return array<string, mixed> */
    public function describe(VideoSourceMetadata $source): array;

    public function image(VideoSourceMetadata $source): ?string;

    /** Works on the preview for a few seconds and queues the command again when more is left to do. */
    public function prepare(PrepareTimelinePreview $command): void;
}
