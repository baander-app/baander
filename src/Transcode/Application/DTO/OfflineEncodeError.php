<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/** Why a download's encode failed. The values are the download's stable failure codes. */
enum OfflineEncodeError: string
{
    case SourceUnavailable = 'source_unavailable';
    case SourceChanged = 'source_changed';
    /** No qualified encoder covers the codec, bit depth and rate mode any more. */
    case EncoderUnavailable = 'encoder_unavailable';
    case EncodeFailed = 'encode_failed';
    /** A command reached the native daemon's run time limit. */
    case RunTimeExceeded = 'run_time_exceeded';
    /** A size-mode file stays over its target after its last chunk was encoded again, or the target leaves no room for video. */
    case TargetExceeded = 'target_exceeded';
    /** The disk that holds the work directory or the file is full. The work directory keeps what closed, so the encode can go on once there is room. */
    case ServerStorageFull = 'server_storage_full';
}
