<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** What a device's confirmation of its fetch did to the download. */
enum FetchConfirmation
{
    /** The download became fetched, and its grace period started. */
    case Confirmed;

    /** The download was already fetched; the grace period it started stays. */
    case Repeated;

    /** The device's file has another checksum; the download stays as it was. */
    case ChecksumMismatch;

    /** The file is not prepared: the download is queued, preparing, paused or failed. */
    case NotReady;

    /** The server no longer keeps the file: the download was cancelled, released or expired. */
    case Gone;
}
