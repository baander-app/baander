<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Intro;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RawAudioFingerprint
{
    /** @param list<int> $words */
    public function __construct(
        public array $words,
        public float $stepMs,
        public float $contextMs,
        public string $version,
    ) {}
}
