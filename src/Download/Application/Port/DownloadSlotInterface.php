<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

/** A download child's side of its slot: whether the media worker takes the slot back or holds the child's work. */
interface DownloadSlotInterface
{
    /**
     * Why the media worker takes the slot back, or null while the child keeps it. It never blocks,
     * and once it names a reason it keeps naming it.
     */
    public function yieldReason(): ?DownloadYieldReason;

    /**
     * Whether the media worker holds the child's work while a live start waits for its first
     * picture: the child keeps its slot, and its commands and its own work wait. It never blocks.
     */
    public function held(): bool;
}
