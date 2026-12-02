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

    /** Whether the quality policy admits encoding a source of this frame at its own size. */
    public function encodesSource(int $sourceWidth, int $sourceHeight): bool;
}
