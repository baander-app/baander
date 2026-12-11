<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

/** What a playback session's media waits for until its primary rendition covers the cursor. */
enum PreparationStage: string
{
    /** No media worker owns the execution: it waits for a free video slot. */
    case AwaitingVideoSlot = 'awaiting_video_slot';
    /** A media worker owns the execution and has published no segment of the current generation. */
    case Starting = 'starting';
    /** Segments of the current generation exist, but they do not cover the cursor yet. */
    case Producing = 'producing';
    /** The start waits for a subtitle asset to be prepared. */
    case PreparingSubtitles = 'preparing_subtitles';
}
