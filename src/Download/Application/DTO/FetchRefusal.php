<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

/** Why a fetch confirmation left the download as it was. */
enum FetchRefusal
{
    /** The device's file has another checksum. */
    case ChecksumMismatch;

    /** The file is not prepared: the download is queued, preparing, paused or failed. */
    case NotReady;

    /** The server no longer keeps the file: the download was cancelled, released or expired. */
    case Gone;
}
