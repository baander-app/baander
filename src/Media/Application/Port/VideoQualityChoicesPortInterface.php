<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

interface VideoQualityChoicesPortInterface
{
    /**
     * The source quality first, then the encode tiers that fit the source; none for a source whose
     * frame is unknown. A tier's frame stands upright for a source that shows taller than wide.
     *
     * @param float $sampleAspectRatio the width of a source pixel as it shows, in units of its height
     * @return list<array{id: string, label: string, width: int, height: int}>
     */
    public function choices(?int $sourceWidth, ?int $sourceHeight, float $sampleAspectRatio = 1.0): array;

    /**
     * Whether a source of this frame can be encoded at its own size: the quality policy admits it, and
     * the worker's encoder takes the frame.
     */
    public function encodesSource(int $sourceWidth, int $sourceHeight): bool;
}
