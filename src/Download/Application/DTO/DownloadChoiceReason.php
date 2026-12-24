<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

/** Why a download choice is not offered, as a stable code. */
enum DownloadChoiceReason: string
{
    /** The resolution is larger than the source, or the source has no HDR to keep. */
    case AboveSource = 'above_source';
    /** No download encoder the media workers qualified covers the codec, bit depth or rate mode, or FFmpeg reads only a part of the disc title. */
    case ServerCannotEncode = 'server_cannot_encode';
    case DeviceCannotDecode = 'device_cannot_decode';
    /** The quality policy does not qualify the resolution's tier. */
    case QualityPolicy = 'quality_policy';
    /** The resolution is above the member's highest download resolution. */
    case UserCap = 'user_cap';
    /** A disc title is never downloaded as its disc image, only converted. */
    case DiscTitle = 'disc_title';
    /** A Dolby Vision profile 5 source has no base layer: the device does not play the profile, or no media worker reshapes it. */
    case DolbyVisionProfile = 'dolby_vision_profile';
    case DownloadsDisabled = 'downloads_disabled';
    /** The server prepares no downloads: the download slot limit is 0. */
    case NoDownloadSlots = 'no_download_slots';
    /** An image subtitle cannot travel as a track the app's player shows, so it is only burned in. */
    case ImageSubtitle = 'image_subtitle';
    /** An average bitrate says nothing about the size of a source whose duration is unknown. */
    case DurationUnknown = 'duration_unknown';
    /** The audio tracks alone take the average bitrate or the target size. */
    case RateTooLow = 'rate_too_low';
}
