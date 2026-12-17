<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

/** What a download child's slot is taken back for. The values travel on the slot channel. */
enum DownloadYieldReason: string
{
    /** A playback start, a seek that encodes again or a disc menu waits for a video slot. */
    case LivePlayback = 'live_playback';
    /** An estimate waits while download work fills the download slot limit. */
    case Estimate = 'estimate';
}
