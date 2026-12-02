<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

interface VideoQualityChoicesPortInterface
{
    /**
     * The source quality first, then the encode tiers that fit the source; none for a source whose
     * frame is unknown.
     *
     * @return list<array{id: string, label: string, width: int, height: int}>
     */
    public function choices(?int $sourceWidth, ?int $sourceHeight): array;

    /**
     * Whether a source of this frame can be encoded at its own size: the quality policy admits it, and
     * the worker's encoder takes the frame.
     */
    public function encodesSource(int $sourceWidth, int $sourceHeight): bool;
}
