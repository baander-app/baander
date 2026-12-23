<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/** Why a download's chunks did not join into a verified file. */
enum DownloadJoinError: string
{
    /** A chunk's file is missing or unreadable. */
    case ChunkMissing = 'chunk_missing';
    /** A chunk lacks more of its planned frames than a damaged source explains, or changed after it closed. */
    case ChunkFrames = 'chunk_frames';
    /** A chunk's global header differs from the first chunk's, so its frames would decode with the wrong parameters. */
    case ChunkHeader = 'chunk_header';
    /** FFmpeg failed to join the chunks and tracks. */
    case JoinFailed = 'join_failed';
    /** The joined file's video holds another number of frames than its chunks. */
    case OutputFrames = 'output_frames';
    /** An audio track of the joined file ends before its own file does, or later than the allowed gap after the video. */
    case OutputDurations = 'output_durations';
    /** Reading the joined file's packets reported errors. */
    case OutputUnreadable = 'output_unreadable';
    /** The joined file stays more than its tolerance over its target size after its last chunk's retries. */
    case TargetExceeded = 'target_exceeded';
}
