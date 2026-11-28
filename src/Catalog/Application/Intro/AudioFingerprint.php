<?php

declare(strict_types=1);

namespace App\Catalog\Application\Intro;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AudioFingerprint
{
    /** @param list<int> $words */
    public function __construct(
        public array $words,
        public float $stepMs,
        public float $contextMs,
        public string $version,
    ) {}
}
