<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Exception\UnsupportedMediaContainerException;
use App\Transcode\Domain\ValueObject\VideoProbeResult;

interface VideoProbePortInterface
{
    /** Refuses content that is not a video container the library supports with an UnsupportedMediaContainerException. */
    public function probeVideo(string $sourcePath): VideoProbeResult;

    /**
     * Probes one title of a disc backup through FFmpeg's disc input. The path is the confined input
     * VideoSourceMetadata describes for a disc title. Throws when the title cannot be opened.
     */
    public function probeDiscTitle(string $sourcePath, DiscTitle $title): VideoProbeResult;
}
