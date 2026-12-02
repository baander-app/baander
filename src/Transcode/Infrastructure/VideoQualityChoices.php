<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure;

use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Domain\Service\QualityLadder;
use App\Transcode\Domain\ValueObject\QualityTier;

final readonly class VideoQualityChoices implements VideoQualityChoicesPortInterface
{
    public function __construct(
        private AllowedQualityTiersPortInterface $qualityPolicy,
    ) {
    }

    public function choices(?int $sourceWidth, ?int $sourceHeight): array
    {
        if ($sourceWidth === null || $sourceHeight === null || !self::framed($sourceWidth, $sourceHeight)) {
            return [];
        }

        // The source quality needs no qualification here: the original file and a copy encode nothing,
        // and delivery checks the policy when only an encode can serve it.
        $choices = [[
            'id' => QualityTier::SOURCE,
            'label' => sprintf('Source (%dp)', $sourceHeight),
            'width' => $sourceWidth,
            'height' => $sourceHeight,
        ]];
        $qualified = $this->qualityPolicy->qualifiedTierNames();
        foreach (QualityLadder::defaultTiers() as $tier) {
            if (!$tier->fitsSource($sourceWidth, $sourceHeight) || !in_array($tier->name, $qualified, true)) {
                continue;
            }
            $choices[] = [
                'id' => $tier->name,
                'label' => $tier->name === '4K' ? '2160p / 4K' : $tier->name,
                'width' => $tier->width,
                'height' => $tier->height,
            ];
        }

        return $choices;
    }

    public function encodesSource(int $sourceWidth, int $sourceHeight): bool
    {
        return self::framed($sourceWidth, $sourceHeight)
            && in_array(QualityTier::source($sourceWidth, $sourceHeight)->qualifyingTier()->name, $this->qualityPolicy->qualifiedTierNames(), true);
    }

    private static function framed(int $width, int $height): bool
    {
        return RequestedQuality::fromString(RequestedQuality::SOURCE)->fitsSource($width, $height);
    }
}
