<?php

declare(strict_types=1);

namespace App\Transcode\Application\Exception;

use App\Transcode\Domain\ValueObject\PreparationStage;

/** The authorized asset has a preparation in progress. */
final class SubtitleAssetPending extends \RuntimeException
{
    public function preparationStage(): PreparationStage
    {
        return PreparationStage::PreparingSubtitles;
    }
}
