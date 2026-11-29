<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Catalog\Application\Dto\VideoSubtitleAsset;

interface SubtitleAssetPreparationPort
{
    /**
     * Returns null while a bounded preparation is queued or running.
     * @phpstan-impure
     */
    public function prepare(VideoSubtitleAsset $asset, ?string $format = null): ?string;
}
