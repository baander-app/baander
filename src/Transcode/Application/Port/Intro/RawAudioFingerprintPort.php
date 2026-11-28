<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Intro;

interface RawAudioFingerprintPort
{
    /** @param null|callable(): bool $continue */
    public function extract(
        string $path,
        int $streamIndex,
        int $startMs,
        int $durationMs,
        float $sourceTimestampOrigin = 0.0,
        ?callable $continue = null,
    ): RawAudioFingerprint;
}
