<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;

/** The media work behind offline downloads. */
interface OfflineEncodeInterface
{
    /**
     * The encoders the media worker qualified for downloads when it last started, or null when no
     * worker with video slots has published them.
     */
    public function qualifiedDownloadEncoders(): ?QualifiedDownloadEncoders;

    /**
     * Encodes a download's file in a media worker's download child: its audio tracks once each,
     * then its video in chunks, then the join, resuming from the work directory's closed chunks and
     * tracks. A stopped encode keeps what it closed.
     *
     * @return ?int the file's bytes, or null when the monitor stopped the encode
     *
     * @throws OfflineEncodeFailedException
     */
    public function encode(OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): ?int;
}
