<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/** The step a download's encode is at. */
enum OfflineEncodeStage: string
{
    /** Sample encodes that measure a quality-level download's size and quality. */
    case Sampling = 'sampling';
    case Audio = 'audio';
    case Video = 'video';
    /** Joining the chunks with the tracks and verifying the file. */
    case Finishing = 'finishing';
}
