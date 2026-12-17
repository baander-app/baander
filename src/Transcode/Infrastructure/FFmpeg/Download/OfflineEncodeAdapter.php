<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;

final readonly class OfflineEncodeAdapter implements OfflineEncodeInterface
{
    public function __construct(private WorkerEncoderCapabilitiesSnapshotStore $snapshots)
    {
    }

    public function qualifiedDownloadEncoders(): ?QualifiedDownloadEncoders
    {
        return $this->snapshots->read()?->download;
    }
}
