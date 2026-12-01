<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

/** An authored button rectangle in coded frame pixels, inclusive. */
final readonly class DiscMenuButton
{
    public function __construct(
        public int $number,
        public int $x1,
        public int $y1,
        public int $x2,
        public int $y2,
    ) {
    }
}
