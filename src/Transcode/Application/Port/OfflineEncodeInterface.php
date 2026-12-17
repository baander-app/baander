<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\QualifiedDownloadEncoders;

/** The media work behind offline downloads. */
interface OfflineEncodeInterface
{
    /**
     * The encoders the media worker qualified for downloads when it last started, or null when no
     * worker with video slots has published them.
     */
    public function qualifiedDownloadEncoders(): ?QualifiedDownloadEncoders;
}
