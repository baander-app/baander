<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

final readonly class SubtitleBurnIn
{
    public function __construct(
        public string $path,
        public bool $bitmap = false,
        public ?int $streamIndex = null,
        public ?string $fontsDirectory = null,
        public int $offsetMs = 0,
    ) {
        if ($offsetMs < -10000 || $offsetMs > 10000 || $path === '' || ($bitmap && ($streamIndex === null || $streamIndex < 0))) {
            throw new \InvalidArgumentException('Invalid subtitle burn-in source.');
        }
    }
}
