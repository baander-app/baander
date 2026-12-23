<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEstimate;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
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
     * What a quality-level sample estimate of the codec is measured with: the encoder a download
     * would choose, the FFmpeg build, the tone-mapping path, and the encoder's quality control with the
     * value it takes at the level. Two estimates of one selection with the same answer measure the same
     * thing. Null when no qualified encoder covers it.
     *
     * @param int $level the quality level's number
     */
    public function sampleIdentity(string $videoCodec, bool $keepHdr, int $level): ?string;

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

    /**
     * Measures a quality-level selection in a media worker's download child: sample encodes spread
     * across the title, scored with VMAF against the source. A stopped estimate keeps its finished
     * samples in the work directory, and the next run resumes from them.
     *
     * @return ?OfflineEstimate null when the monitor stopped the estimate
     *
     * @throws OfflineEncodeFailedException
     */
    public function estimate(OfflineEstimateRequest $request, OfflineEncodeMonitorInterface $monitor): ?OfflineEstimate;
}
