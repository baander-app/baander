<?php

declare(strict_types=1);

namespace App\Catalog\Application\Outro;

interface OutroVisualEvidenceInterface
{
    /**
     * @param null|callable():bool $continue
     * @return list<OutroFrame>
     */
    public function frames(string $path, int $startMs, int $durationMs, float $sourceTimestampOrigin = 0.0, ?callable $continue = null): array;
}
