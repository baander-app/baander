<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/** How a download's video rate is chosen: a quality level, an average bitrate or a target file size. */
enum DownloadRateMode: string
{
    case Quality = 'quality';
    case Bitrate = 'bitrate';
    case Size = 'size';
}
