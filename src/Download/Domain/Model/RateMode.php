<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** How a converted download's video rate is set: exactly one per download. */
enum RateMode: string
{
    /** A constant-quality level, by its number. */
    case Quality = 'quality';
    /** An average bitrate over the whole file, in bits per second. */
    case Bitrate = 'bitrate';
    /** A cap on the whole file's size, in bytes. */
    case Size = 'size';
}
