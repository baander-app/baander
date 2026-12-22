#include "playback/media_delivery.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include "baander/client/media/signed_url.h"

#include <utility>

namespace baander::playback {

namespace {

client::DeliveryRequest requestToCore(const MediaDeliveryRequest &request)
{
    return {
        .kind = core::toCore(request.kind),
        .id = core::toCore(request.id),
        .requestId = core::toCore(request.requestId),
        .discTitle = request.discTitle,
        .audioStreamIndex = request.audioStreamIndex,
        .audioOffsetMs = request.audioOffsetMs,
        .qualityTier = request.qualityTier.transform(core::toCore),
        .selectedSubtitleKey = core::toCore(request.selectedSubtitleKey),
        .selectedSubtitleRevision = core::toCore(request.selectedSubtitleRevision),
        .subtitleOffsetMs = request.subtitleOffsetMs,
        .subtitleRendererSupported = request.subtitleRendererSupported,
        .subtitleBurnIn = request.subtitleBurnIn,
        .sourcePlaybackFailed = request.sourcePlaybackFailed,
        .party = core::toCore(request.party),
    };
}

MediaDelivery deliveryToQt(const client::Delivery &delivery)
{
    MediaDelivery converted{
        .valid = true,
        .kind = delivery.kind,
        .reason = core::toQt(delivery.reason),
        .url = core::toQt(delivery.url),
        .selectedSubtitleKey = core::toQt(delivery.selectedSubtitleKey),
        .subtitleDelivery = core::toQt(delivery.subtitleDelivery),
        .sourceQualityAvailable = delivery.sourceQualityAvailable,
        .selection = {},
    };
    if (delivery.selection) {
        converted.selection = MediaDeliverySelection{
            .container = core::toQt(delivery.selection->container),
            .transport = core::toQt(delivery.selection->transport),
            .videoStreamIndex = delivery.selection->videoStreamIndex,
            .audioStreamIndex = delivery.selection->audioStreamIndex,
        };
    }
    return converted;
}

} // namespace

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

std::optional<qint64> MediaDelivery::urlExpiresAtMs() const
{
    return client::signedUrlExpiry(core::toCore(url)).transform([](client::WallTime time) { return qint64(time.time_since_epoch().count()); });
}

QString refusalReason(const QJsonObject &body)
{
    client::ApiAnswer answer;
    answer.body = core::jsonToCore(body).dump();
    return core::toQt(client::failureOf(answer, {}).reason);
}

QString incompatibilityText(const QString &reason)
{
    return core::toQt(client::incompatibilityText(core::toCore(reason)));
}

void DeliveryNegotiator::negotiate(const MediaDeliveryRequest &request, const DestinationCapabilities &capabilities,
                                   Callback callback) const
{
    if (api_ == nullptr) {
        callback({.error = QStringLiteral("No authenticated API client is available.")});
        return;
    }
    client::negotiateDelivery(core::appLoop(), api_->coreClient(), requestToCore(request), capabilities,
                              [callback = std::move(callback)](const std::expected<client::Delivery, client::Failure> &delivery) {
        if (delivery) return callback({.ok = true, .status = 200, .delivery = deliveryToQt(*delivery)});
        const client::Failure &failure = delivery.error();
        callback({.status = failure.status, .error = core::toQt(failure.message), .refusalReason = core::toQt(failure.reason)});
    });
}

} // namespace baander::playback
