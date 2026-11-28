<?php

declare(strict_types=1);

namespace App\Catalog\Application\Outro;

final readonly class OutroFrame
{
    public function __construct(
        public int $positionMs,
        public string $pixels,
        public int $width,
        public int $height,
    ) {
    }
}
