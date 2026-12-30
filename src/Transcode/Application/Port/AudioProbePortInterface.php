<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\AudioProbeResult;
use App\Transcode\Application\Exception\MediaProbeTimeoutException;
use App\Transcode\Application\Exception\UnsupportedMediaContainerException;
use RuntimeException;

interface AudioProbePortInterface
{
    /**
     * @throws UnsupportedMediaContainerException when the content is not an audio container that the library supports
     * @throws MediaProbeTimeoutException         when the file could not be read in time, so that nothing is known of it
     * @throws RuntimeException                   when the file cannot be read as audio, or FFprobe could not run
     */
    public function probeAudio(string $sourcePath): AudioProbeResult;
}
