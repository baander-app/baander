<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Outro;

interface RawCreditFramesPort
{
    /**
     * @param null|callable(): bool $continue
     * @return list<RawCreditFrame>
     */
    public function extract(
        string $path,
        int $startMs,
        int $durationMs,
        float $sourceTimestampOrigin = 0.0,
        ?callable $continue = null,
    ): array;
}
