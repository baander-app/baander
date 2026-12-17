<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A video's source as a member's libraries hold it now, and the pin a download of it keeps. */
#[Exclude]
final readonly class DownloadSource
{
    public function __construct(
        public VideoSourceMetadata $metadata,
        public SourcePin $pin,
    ) {
    }

    /**
     * The size a selection's file is computed to have: the source file's for the Original, the
     * average bitrate over the source's duration, or the target size; null for a quality level,
     * whose size its samples measure.
     */
    public function computedBytes(DownloadSelection $selection): ?int
    {
        return match ($selection->original ? null : $selection->rateMode) {
            null => $this->pin->sizeBytes,
            RateMode::Bitrate => (int) ceil((int) $selection->rateValue * max(0.0, $this->metadata->duration ?? 0.0) / 8),
            RateMode::Size => (int) $selection->rateValue,
            RateMode::Quality => null,
        };
    }
}
