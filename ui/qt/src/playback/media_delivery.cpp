#include "playback/media_delivery.h"

namespace baander::playback {

DestinationCapabilities DestinationCapabilities::tvBox()
{
    return {{
        .containers = {"matroska", "webm", "mp4", "mov", "avi", "mp3", "flac", "ogg", "wav", "aac"},
        .videoCodecs = {"h264", "hevc", "av1", "vvc", "vp8", "vp9", "mpeg2video", "mpeg4", "vc1"},
        .audioCodecs = {"aac", "ac3", "eac3", "dts", "truehd", "flac", "opus", "vorbis", "mp3", "pcm_s16le", "pcm_s24le", "pcm_bluray"},
        .passthroughAudioCodecs = {"ac3", "eac3", "dts", "truehd"},
        .transports = {"file"},
        .pixelFormats = {"yuv420p", "yuvj420p", "nv12", "yuv420p10le", "yuvj420p10le", "yuv422p10le", "yuv444p10le"},
        .maxWidth = {},
        .maxHeight = {},
        .maxAudioChannels = {},
        .maxBitDepth = 10,
        .supportsHdr = true,
        .selectsTracksInFile = true,
    }};
}

DestinationCapabilities DestinationCapabilities::music()
{
    return {{
        .containers = {"mp3", "flac", "ogg", "wav", "aac", "mp4", "mov", "asf", "aiff", "matroska", "webm"},
        .videoCodecs = {},
        .audioCodecs = {"mp3", "mp2", "aac", "alac", "flac", "opus", "vorbis", "wmav1", "wmav2", "wmapro", "wmalossless",
                        "ac3", "eac3", "dts", "truehd", "pcm_u8", "pcm_s8", "pcm_s16le", "pcm_s16be", "pcm_s24le", "pcm_s24be",
                        "pcm_s32le", "pcm_s32be", "pcm_f32le", "pcm_f32be", "pcm_f64le", "pcm_alaw", "pcm_mulaw"},
        .passthroughAudioCodecs = {},
        .transports = {"file"},
        .pixelFormats = {},
        .maxWidth = {},
        .maxHeight = {},
        .maxAudioChannels = {},
        .findsPlacesInMp3 = true,
    }};
}

QString deliveryKindName(DeliveryKind kind)
{
    switch (kind) {
    case DeliveryKind::Original: return QStringLiteral("original");
    case DeliveryKind::Cached: return QStringLiteral("cached");
    case DeliveryKind::Copy: return QStringLiteral("copy");
    case DeliveryKind::Encoded: return QStringLiteral("encoded");
    case DeliveryKind::Incompatible: return QStringLiteral("incompatible");
    }
    return QString();
}

} // namespace baander::playback
