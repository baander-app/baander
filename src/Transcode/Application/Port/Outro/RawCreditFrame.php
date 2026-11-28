<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Outro;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RawCreditFrame
{
    public function __construct(
        public int $positionMs,
        public string $pixels,
        public int $width = 320,
        public int $height = 180,
    ) {
        if ($positionMs < 0 || $width < 1 || $height < 1 || strlen($pixels) !== $width * $height) {
            throw new InvalidArgumentException('A credit frame requires a nonnegative position and one grayscale byte per pixel.');
        }
    }
}
