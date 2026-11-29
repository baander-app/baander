<?php

declare(strict_types=1);

namespace App\Transcode\Application\Command;

final readonly class PrepareSubtitleAsset
{
    public function __construct(public string $payload) {}
}
