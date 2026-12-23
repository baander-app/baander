<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEstimate;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;

final readonly class OfflineEncodeAdapter implements OfflineEncodeInterface
{
    public function __construct(
        private WorkerEncoderCapabilitiesSnapshotStore $snapshots,
        private OfflineDownloadEncode $downloads,
    ) {
    }

    public function qualifiedDownloadEncoders(): ?QualifiedDownloadEncoders
    {
        return $this->snapshots->read()?->download;
    }

    public function sampleIdentity(string $videoCodec, bool $keepHdr, int $level): ?string
    {
        $qualified = $this->qualifiedDownloadEncoders();
        $bitDepth = DownloadEncoder::outputBitDepth($videoCodec, $keepHdr ? 10 : 8);
        $encoder = OfflineDownloadEncode::chooseEncoder($qualified, $videoCodec, $bitDepth, DownloadRateMode::Quality);
        if ($qualified === null || $encoder === null) {
            return null;
        }
        $quality = sprintf('%s=%s', $encoder->controls[$bitDepth][DownloadRateMode::Quality->value], QualityLevels::value($encoder->encoder, $level));

        return implode(' ', [$encoder->encoder, $qualified->ffmpegBuild, $qualified->toneMapPath(), $quality]);
    }

    public function encode(OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): ?int
    {
        return $this->downloads->encode($request, $monitor, $this->qualifiedDownloadEncoders());
    }

    public function estimate(OfflineEstimateRequest $request, OfflineEncodeMonitorInterface $monitor): ?OfflineEstimate
    {
        return $this->downloads->estimate($request, $monitor, $this->qualifiedDownloadEncoders());
    }
}
