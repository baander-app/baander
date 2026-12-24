<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure;

use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Domain\Service\QualityLadder;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;

final readonly class VideoQualityChoices implements VideoQualityChoicesPortInterface
{
    public function __construct(
        private AllowedQualityTiersPortInterface $qualityPolicy,
        private WorkerEncoderCapabilitiesSnapshotStore $snapshots,
    ) {
    }

    public function choices(?int $sourceWidth, ?int $sourceHeight, float $sampleAspectRatio = 1.0): array
    {
        if ($sourceWidth === null || $sourceHeight === null || !self::framed($sourceWidth, $sourceHeight)) {
            return [];
        }

        // The source quality needs no qualification here: the original file and a copy encode nothing,
        // and delivery checks the policy when only an encode can serve it.
        $choices = [[
            'id' => QualityTier::SOURCE,
            'label' => sprintf('Source (%dp)', $sourceWidth * $sampleAspectRatio < $sourceHeight ? $sourceWidth : $sourceHeight),
            'width' => $sourceWidth,
            'height' => $sourceHeight,
        ]];
        $qualified = $this->qualityPolicy->qualifiedTierNames();
        $profile = $this->snapshots->read()?->profile;
        foreach (QualityLadder::defaultTiers() as $ladderTier) {
            $tier = $ladderTier->framing($sourceWidth, $sourceHeight, $sampleAspectRatio);
            // The policy qualifies the ladder's own frame, which a hardware encoder may take only lying down.
            $encodes = $tier === $ladderTier || EncoderProfile::workerEncodes($profile, $tier->width, $tier->height);
            if (!$encodes || !$tier->fitsSource($sourceWidth, $sourceHeight) || !in_array($tier->name, $qualified, true)) {
                continue;
            }
            $choices[] = [
                'id' => $tier->name,
                'label' => $tier->label(),
                'width' => $tier->width,
                'height' => $tier->height,
            ];
        }

        return $choices;
    }

    /** The policy qualifies the source's reference tier, which its pixel count chooses, not its height. */
    public function encodesSource(int $sourceWidth, int $sourceHeight): bool
    {
        if (!self::framed($sourceWidth, $sourceHeight)) {
            return false;
        }
        $frame = QualityTier::source($sourceWidth, $sourceHeight);

        return in_array($frame->qualifyingTier()->name, $this->qualityPolicy->qualifiedTierNames(), true)
            && EncoderProfile::workerEncodes($this->snapshots->read()?->profile, $frame->width, $frame->height);
    }

    private static function framed(int $width, int $height): bool
    {
        return RequestedQuality::fromString(RequestedQuality::SOURCE)->fitsSource($width, $height);
    }
}
