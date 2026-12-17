<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** Why a download or an estimate failed. The values are stable API codes. */
enum FailureReason: string
{
    case SourceUnavailable = 'source_unavailable';
    case SourceChanged = 'source_changed';
    case EncoderUnavailable = 'encoder_unavailable';
    case ServerStorageFull = 'server_storage_full';
    case EncodeFailed = 'encode_failed';
    case RunTimeExceeded = 'run_time_exceeded';
    case TargetExceeded = 'target_exceeded';
}
