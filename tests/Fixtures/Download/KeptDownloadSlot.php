<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Download;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Port\DownloadYieldReason;

/** A video slot no live playback takes back or holds. */
final class KeptDownloadSlot implements DownloadSlotInterface
{
    public function yieldReason(): ?DownloadYieldReason
    {
        return null;
    }

    public function held(): bool
    {
        return false;
    }
}
