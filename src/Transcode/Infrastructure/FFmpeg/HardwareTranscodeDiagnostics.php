<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\DTO\HardwareTranscodeDiagnosticsReport;
use App\Transcode\Application\Port\HardwareTranscodeDiagnosticsInterface;
use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;

final readonly class HardwareTranscodeDiagnostics implements HardwareTranscodeDiagnosticsInterface
{
    public function __construct(
        private WorkerEncoderCapabilitiesSnapshotStore $snapshots,
        private AacImplementationProbe $aacProbe,
        private string $ffmpegPath,
    ) {
    }

    public function inspect(): HardwareTranscodeDiagnosticsReport
    {
        $snapshot = $this->snapshots->read() ?? throw new \RuntimeException('Worker encoder capabilities are unavailable');
        $profile = $snapshot->profile;
        $multiplier = $snapshot->bitrateMultiplier;

        $sourceDecoders = [];
        if ($profile->isHardware()) {
            foreach (['h264', 'hevc', 'av1', 'mpeg2video', 'vp9'] as $codec) {
                $sourceDecoders[$codec] = $profile->withDecoderForSource($codec)->decoder;
            }
        }

        $tiers = [QualityTier::p720(), QualityTier::p1080(), QualityTier::p4K()];

        $sampleCommands = [];
        foreach ($tiers as $tier) {
            $resolvedProfile = $profile->withDecoderForSource('h264');
            $encoderFlags = VideoProcessingRules::codecFlags($profile->encoder);
            $hwAccelFlags = $resolvedProfile->hwaccelInputFlags();
            $decoderFlags = $resolvedProfile->decoderFlags();

            $cmd = sprintf(
                '%s -y %s%s%s %s'
                . ' -b:v %d -maxrate %d -bufsize %d'
                . ' -movflags +frag_keyframe+separate_moof+default_base_moof'
                . ' -an -f mp4 %s',
                $this->ffmpegPath,
                $hwAccelFlags !== '' ? $hwAccelFlags . ' ' : '',
                $decoderFlags !== '' ? $decoderFlags . ' ' : '',
                implode(' ', FFmpegArguments::inputClause('source.mkv', FFmpegInputKind::LibraryVideo)),
                $encoderFlags,
                $tier->videoBitrate,
                $tier->maxBitrate,
                $tier->bufferSize,
                sprintf('/tmp/init_%s.mp4', $tier->name) |> escapeshellarg(...),
            );

            $sampleCommands[$tier->name] = $cmd;
        }

        $aacRows = [];
        foreach (AacImplementation::cases() as $implementation) {
            $aacRows[] = [
                $implementation->value,
                $implementation->encoderName(),
                $this->aacProbe->offersEncoder($implementation) ? 'Yes' : 'No',
                $this->aacProbe->offersDecoder($implementation) ? 'Yes' : 'No',
            ];
        }

        $refRows = [];
        foreach (HardwareAccelerator::cases() as $case) {
            $refRows[] = [
                $case->value,
                $case->hevcEncoder(),
                $case->h264Encoder(),
                $case->ffmpegHwaccelMethod() ?: '(none)',
                $case->supportsHardwareTonemap() ? 'Yes' : 'No',
                $case->requiresDevicePath() ? 'Yes' : 'No',
            ];
        }

        return new HardwareTranscodeDiagnosticsReport(
            workerIdentity: $snapshot->workerIdentity,
            observedAt: $snapshot->observedAt,
            accelerator: $profile->accelerator->value,
            encoder: $profile->encoder,
            decoder: $profile->decoder,
            hwaccelMethod: $profile->hwaccelMethod,
            hwaccelDevice: $profile->hwaccelDevice,
            hwaccelOutputFormat: $profile->hwaccelOutputFormat,
            isHardware: $profile->isHardware(),
            bitrateMultiplier: $multiplier,
            maxEncodeFrame: self::maxEncodeFrame($profile),
            largestTier: self::largestTier($profile),
            hwaccelFlags: $profile->hwaccelInputFlags(),
            decoderFlags: $profile->decoderFlags(),
            sourceDecoders: $sourceDecoders,
            sampleCommands: $sampleCommands,
            acceleratorReference: $refRows,
            aacImplementations: $aacRows,
        );
    }

    /** A hardware encoder whose worker reported no measurement keeps the common frame; software encoders are never measured. */
    private static function maxEncodeFrame(EncoderProfile $profile): string
    {
        return match (true) {
            $profile->maxFrame !== null => sprintf('%dx%d (measured at worker start)', ...$profile->maxFrame),
            $profile->isHardware() => sprintf('not measured (%dx%d applies)', ...EncoderProfile::COMMON_FRAME),
            default => 'not measured (software encoder)',
        };
    }

    /** The tallest ladder tier whose frame the encoder takes: the frame limit in the ladder's terms. */
    private static function largestTier(EncoderProfile $profile): string
    {
        $tallestFirst = array_reverse(QualityTier::ladder());

        return array_find($tallestFirst, static fn(QualityTier $tier): bool => $profile->encodesFrame($tier->width, $tier->height))->name
            ?? '(none)';
    }
}
