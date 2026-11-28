<?php

declare(strict_types=1);

namespace App\Catalog\Application\Intro;

interface IntroAudioExtractorInterface
{
    /** @param null|callable(): bool $continue */
    public function extract(
        string $path,
        int $streamIndex,
        int $startMs,
        int $durationMs,
        float $sourceTimestampOrigin = 0.0,
        ?callable $continue = null,
    ): AudioFingerprint;
}
