<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** Where an offline download stands on the server. The values are stable API codes. */
enum DownloadState: string
{
    /** Waiting for a slot or for storage. */
    case Queued = 'queued';
    case Preparing = 'preparing';
    /** Its slot was taken back for live playback or an estimate; it resumes where it stopped. */
    case Paused = 'paused';
    /** The file is on the server for the device to fetch. */
    case Ready = 'ready';
    /** The device confirmed the file's checksum; the server keeps it until the grace period ends. */
    case Fetched = 'fetched';
    /** The grace period ended and the server removed the file. */
    case Expired = 'expired';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    /** A ready or fetched download whose owner can no longer fetch it; the server removes the file. */
    case Released = 'released';

    /** Not yet prepared: it waits for, holds or gave back a slot. */
    public function isActive(): bool
    {
        return match ($this) {
            self::Queued, self::Preparing, self::Paused => true,
            default => false,
        };
    }

    /** The server keeps a prepared file for the device. */
    public function holdsFile(): bool
    {
        return $this === self::Ready || $this === self::Fetched;
    }
}
