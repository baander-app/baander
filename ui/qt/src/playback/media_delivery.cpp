#include "playback/media_delivery.h"

#include <QHash>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonValue>
#include <QUrlQuery>

namespace baander::playback {

namespace {

QJsonArray toArray(const QStringList &values)
{
    QJsonArray array;
    for (const QString &value : values) array.append(value);
    return array;
}

std::optional<int> optionalInt(const QJsonValue &value)
{
    if (value.isDouble()) return value.toInt();
    return std::nullopt;
}

std::optional<int> streamIndexValue(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (value.isNull() || value.isUndefined()) return std::nullopt;
    if (!value.isDouble()) return std::nullopt;
    return value.toInt();
}

QString bodyError(const QJsonObject &object)
{
    const QJsonValue error = object.value(QStringLiteral("error"));
    if (error.isString()) return error.toString();
    if (error.isObject()) {
        const QJsonObject errorObject = error.toObject();
        const QJsonValue message = errorObject.value(QStringLiteral("message"));
        if (message.isString() && !message.toString().isEmpty()) return message.toString();
        const QJsonValue code = errorObject.value(QStringLiteral("code"));
        if (code.isString()) return code.toString();
    }
    return {};
}

MediaDeliveryOutcome failedResponse(const QJsonObject &json, int status, const QString &fallback)
{
    MediaDeliveryOutcome outcome;
    outcome.ok = false;
    outcome.status = status;
    outcome.error = bodyError(json);
    if (outcome.error.isEmpty()) outcome.error = fallback;
    outcome.refusalReason = refusalReason(json);
    return outcome;
}

} // namespace

QString refusalReason(const QJsonObject &object)
{
    const QJsonObject error = object.value(QStringLiteral("error")).toObject();
    const QJsonObject details = error.value(QStringLiteral("details")).toObject();
    const QJsonValue reason = details.value(QStringLiteral("reason"));
    if (reason.isString()) return reason.toString();
    const QJsonValue topReason = object.value(QStringLiteral("reason"));
    return topReason.isString() ? topReason.toString() : QString();
}

QString incompatibilityText(const QString &reason)
{
    static const QHash<QString, QString> texts{
        {QStringLiteral("requested_quality_unavailable"), QStringLiteral("The chosen quality is not available for this video.")},
        {QStringLiteral("destination_media_unsupported"), QStringLiteral("This device does not report support for a playable media format.")},
        {QStringLiteral("source_stream_metadata_unavailable"), QStringLiteral("Playback needs stream information that is missing. Scan this item again to update it.")},
        {QStringLiteral("source_color_metadata_unavailable"), QStringLiteral("Playback needs video color information that is missing. Scan this item again to update it.")},
        {QStringLiteral("video_pixel_format_unsupported"), QStringLiteral("This device cannot play the video's pixel format without re-encoding.")},
        {QStringLiteral("video_bit_depth_unsupported"), QStringLiteral("This device cannot play the video's color depth without re-encoding.")},
        {QStringLiteral("video_hdr_unsupported"), QStringLiteral("This device cannot play this HDR video without re-encoding.")},
        {QStringLiteral("subtitle_burn_in_required"), QStringLiteral("These subtitles need to be burned into the video, which requires re-encoding.")},
        {QStringLiteral("subtitle_delivery_unsupported"), QStringLiteral("This device cannot play the stream format needed to preserve this video's subtitles.")},
        {QStringLiteral("video_codec_unsupported"), QStringLiteral("This device cannot play the video codec without re-encoding.")},
        {QStringLiteral("video_dimensions_unsupported"), QStringLiteral("This device cannot play the video's resolution without re-encoding.")},
        {QStringLiteral("audio_codec_unsupported"), QStringLiteral("This device cannot play the audio codec without re-encoding.")},
        {QStringLiteral("audio_channels_unsupported"), QStringLiteral("This device cannot play this audio channel layout without re-encoding.")},
        {QStringLiteral("container_unsupported"), QStringLiteral("This item's container cannot be played or remuxed for this device.")},
        {QStringLiteral("audio_stream_selection_requires_remux"), QStringLiteral("The selected audio track needs remuxing into a format this device can play.")},
        {QStringLiteral("audio_stream_unavailable"), QStringLiteral("The selected audio track is no longer available. Choose another audio track.")},
        {QStringLiteral("audio_transcoding_disabled"), QStringLiteral("This audio needs re-encoding, which is disabled in the server's settings.")},
        {QStringLiteral("media_unavailable"), QStringLiteral("This item's file is no longer inside its library on the server, so it cannot play.")},
    };
    return texts.value(reason, QStringLiteral("This item cannot play on this device with the server's current playback settings."));
}

DestinationCapabilities DestinationCapabilities::tvBox()
{
    DestinationCapabilities capabilities;
    capabilities.containers = {
        QStringLiteral("matroska"), QStringLiteral("webm"), QStringLiteral("mp4"),
        QStringLiteral("mov"), QStringLiteral("avi"),
        QStringLiteral("mp3"), QStringLiteral("flac"), QStringLiteral("ogg"),
        QStringLiteral("wav"), QStringLiteral("aac"),
    };
    capabilities.videoCodecs = {
        QStringLiteral("h264"), QStringLiteral("hevc"), QStringLiteral("av1"), QStringLiteral("vvc"),
        QStringLiteral("vp8"), QStringLiteral("vp9"), QStringLiteral("mpeg2video"),
        QStringLiteral("mpeg4"), QStringLiteral("vc1"),
    };
    capabilities.audioCodecs = {
        QStringLiteral("aac"), QStringLiteral("ac3"), QStringLiteral("eac3"),
        QStringLiteral("dts"), QStringLiteral("truehd"), QStringLiteral("flac"),
        QStringLiteral("opus"), QStringLiteral("vorbis"), QStringLiteral("mp3"),
        QStringLiteral("pcm_s16le"), QStringLiteral("pcm_s24le"), QStringLiteral("pcm_bluray"),
    };
    capabilities.passthroughAudioCodecs = {
        QStringLiteral("ac3"), QStringLiteral("eac3"), QStringLiteral("dts"), QStringLiteral("truehd"),
    };
    capabilities.transports = {QStringLiteral("file")};
    capabilities.pixelFormats = {
        QStringLiteral("yuv420p"), QStringLiteral("yuvj420p"), QStringLiteral("nv12"),
        QStringLiteral("yuv420p10le"), QStringLiteral("yuvj420p10le"),
        QStringLiteral("yuv422p10le"), QStringLiteral("yuv444p10le"),
    };
    capabilities.maxBitDepth = 10;
    capabilities.supportsHdr = true;
    capabilities.selectsTracksInFile = true;
    return capabilities;
}

DestinationCapabilities DestinationCapabilities::music()
{
    DestinationCapabilities capabilities;
    capabilities.containers = {
        QStringLiteral("mp3"), QStringLiteral("flac"), QStringLiteral("ogg"), QStringLiteral("wav"),
        QStringLiteral("aac"), QStringLiteral("mp4"), QStringLiteral("mov"), QStringLiteral("asf"),
        QStringLiteral("aiff"), QStringLiteral("matroska"), QStringLiteral("webm"),
    };
    capabilities.audioCodecs = {
        QStringLiteral("mp3"), QStringLiteral("mp2"), QStringLiteral("aac"), QStringLiteral("alac"),
        QStringLiteral("flac"), QStringLiteral("opus"), QStringLiteral("vorbis"), QStringLiteral("wmav1"),
        QStringLiteral("wmav2"), QStringLiteral("wmapro"), QStringLiteral("wmalossless"),
        QStringLiteral("ac3"), QStringLiteral("eac3"), QStringLiteral("dts"), QStringLiteral("truehd"),
        QStringLiteral("pcm_u8"), QStringLiteral("pcm_s8"), QStringLiteral("pcm_s16le"),
        QStringLiteral("pcm_s16be"), QStringLiteral("pcm_s24le"), QStringLiteral("pcm_s24be"),
        QStringLiteral("pcm_s32le"), QStringLiteral("pcm_s32be"), QStringLiteral("pcm_f32le"),
        QStringLiteral("pcm_f32be"), QStringLiteral("pcm_f64le"), QStringLiteral("pcm_alaw"),
        QStringLiteral("pcm_mulaw"),
    };
    capabilities.transports = {QStringLiteral("file")};
    return capabilities;
}

QJsonObject DestinationCapabilities::toJson() const
{
    QJsonObject object;
    object.insert(QStringLiteral("containers"), toArray(containers));
    object.insert(QStringLiteral("videoCodecs"), toArray(videoCodecs));
    object.insert(QStringLiteral("audioCodecs"), toArray(audioCodecs));
    object.insert(QStringLiteral("passthroughAudioCodecs"), toArray(passthroughAudioCodecs));
    object.insert(QStringLiteral("transports"), toArray(transports));
    object.insert(QStringLiteral("pixelFormats"), toArray(pixelFormats));
    if (maxWidth) object.insert(QStringLiteral("maxWidth"), *maxWidth);
    if (maxHeight) object.insert(QStringLiteral("maxHeight"), *maxHeight);
    if (maxAudioChannels) object.insert(QStringLiteral("maxAudioChannels"), *maxAudioChannels);
    object.insert(QStringLiteral("maxBitDepth"), maxBitDepth);
    object.insert(QStringLiteral("supportsHdr"), supportsHdr);
    object.insert(QStringLiteral("selectsTracksInFile"), selectsTracksInFile);
    return object;
}

std::optional<QString> MediaDeliveryRequest::effectiveQualityTier() const
{
    if (discTitle) return QStringLiteral("source");
    return qualityTier;
}

QJsonObject MediaDeliveryRequest::toJson(const DestinationCapabilities &capabilities) const
{
    QJsonObject object = capabilities.toJson();
    object.insert(QStringLiteral("kind"), kind);
    object.insert(QStringLiteral("id"), id);
    if (!requestId.isEmpty() && kind == QStringLiteral("video")) {
        object.insert(QStringLiteral("requestId"), requestId);
    }
    if (audioStreamIndex) object.insert(QStringLiteral("audioStreamIndex"), *audioStreamIndex);
    if (audioOffsetMs != 0) object.insert(QStringLiteral("audioOffsetMs"), audioOffsetMs);
    const auto tier = effectiveQualityTier();
    if (tier) object.insert(QStringLiteral("qualityTier"), *tier);
    if (!selectedSubtitleKey.isEmpty()) object.insert(QStringLiteral("selectedSubtitleKey"), selectedSubtitleKey);
    if (!selectedSubtitleRevision.isEmpty()) {
        object.insert(QStringLiteral("selectedSubtitleRevision"), selectedSubtitleRevision);
    }
    if (subtitleOffsetMs != 0) object.insert(QStringLiteral("subtitleOffsetMs"), subtitleOffsetMs);
    if (!subtitleRendererSupported) object.insert(QStringLiteral("subtitleRendererSupported"), false);
    if (subtitleBurnIn) object.insert(QStringLiteral("subtitleBurnIn"), true);
    if (sourcePlaybackFailed) object.insert(QStringLiteral("sourcePlaybackFailed"), true);
    if (!party.isEmpty()) object.insert(QStringLiteral("party"), party);
    return object;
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

std::optional<DeliveryKind> deliveryKindFromName(const QString &name)
{
    if (name == QStringLiteral("original")) return DeliveryKind::Original;
    if (name == QStringLiteral("cached")) return DeliveryKind::Cached;
    if (name == QStringLiteral("copy")) return DeliveryKind::Copy;
    if (name == QStringLiteral("encoded")) return DeliveryKind::Encoded;
    if (name == QStringLiteral("incompatible")) return DeliveryKind::Incompatible;
    return std::nullopt;
}

bool MediaDelivery::hasPlayableUrl() const
{
    return (kind == DeliveryKind::Original || kind == DeliveryKind::Cached || kind == DeliveryKind::Copy)
        && !url.isEmpty();
}

std::optional<qint64> MediaDelivery::urlExpiresAtMs() const
{
    if (url.isEmpty()) return std::nullopt;
    const QUrl parsed(url, QUrl::StrictMode);
    if (!parsed.isValid()) return std::nullopt;
    const QUrlQuery query(parsed);
    const QString text = query.queryItemValue(QStringLiteral("exp"));
    if (text.isEmpty()) return std::nullopt;
    bool ok = false;
    const qint64 seconds = text.toLongLong(&ok);
    if (!ok || seconds <= 0) return std::nullopt;
    return (seconds + 1) * 1000;
}

MediaDeliveryOutcome parseMediaDeliveryResponse(const core::ApiResponse &response, const QString &expectedRequestId)
{
    if (!response.ok) {
        if (response.json.isObject()) {
            return failedResponse(response.json.object(), response.status,
                                  response.error.isEmpty()
                                      ? QStringLiteral("Delivery failed with status %1.").arg(response.status)
                                      : response.error);
        }
        MediaDeliveryOutcome outcome;
        outcome.status = response.status;
        outcome.error = response.error.isEmpty()
                    ? QStringLiteral("Delivery failed with status %1.").arg(response.status)
                    : response.error;
        return outcome;
    }
    if (!response.json.isObject()) {
        MediaDeliveryOutcome outcome;
        outcome.status = response.status;
        outcome.error = QStringLiteral("Invalid media delivery response.");
        return outcome;
    }
    return parseMediaDeliveryJson(response.json.object(), expectedRequestId, response.status);
}

MediaDeliveryOutcome parseMediaDeliveryJson(const QJsonObject &json, const QString &expectedRequestId, int status)
{
    MediaDeliveryOutcome outcome;
    outcome.status = status;
    if (!json.contains(QStringLiteral("kind")) || !json.value(QStringLiteral("kind")).isString()) {
        outcome.error = QStringLiteral("Invalid media delivery response.");
        return outcome;
    }
    const auto kind = deliveryKindFromName(json.value(QStringLiteral("kind")).toString());
    if (!kind) {
        outcome.error = QStringLiteral("Invalid media delivery response.");
        return outcome;
    }
    MediaDelivery delivery;
    delivery.valid = true;
    delivery.kind = *kind;
    const QJsonValue reason = json.value(QStringLiteral("reason"));
    delivery.reason = reason.isString() ? reason.toString() : QString();
    const QJsonValue url = json.value(QStringLiteral("url"));
    delivery.url = url.isString() ? url.toString() : QString();
    const QJsonValue requestId = json.value(QStringLiteral("requestId"));
    delivery.requestId = requestId.isString() ? requestId.toString() : QString();
    const QJsonValue jobId = json.value(QStringLiteral("jobId"));
    delivery.jobId = jobId.isString() ? jobId.toString() : QString();
    const QJsonValue sessionId = json.value(QStringLiteral("sessionId"));
    delivery.sessionId = sessionId.isString() ? sessionId.toString() : QString();
    const QJsonValue subtitleKey = json.value(QStringLiteral("selectedSubtitleKey"));
    delivery.selectedSubtitleKey = subtitleKey.isString() ? subtitleKey.toString() : QString();
    const QJsonValue subtitleDelivery = json.value(QStringLiteral("subtitleDelivery"));
    if (subtitleDelivery.isString()) delivery.subtitleDelivery = subtitleDelivery.toString();
    const QJsonValue sourceQuality = json.value(QStringLiteral("sourceQualityAvailable"));
    if (sourceQuality.isBool()) delivery.sourceQualityAvailable = sourceQuality.toBool();

    if (!expectedRequestId.isEmpty() && delivery.requestId != expectedRequestId) {
        outcome.error = QStringLiteral("Invalid media delivery response.");
        return outcome;
    }

    const QJsonValue selectionValue = json.value(QStringLiteral("selection"));
    if (selectionValue.isObject()) {
        const QJsonObject selectionObject = selectionValue.toObject();
        const QJsonValue container = selectionObject.value(QStringLiteral("container"));
        const QJsonValue transport = selectionObject.value(QStringLiteral("transport"));
        if (!container.isString() || container.toString().isEmpty() || !transport.isString()
            || (transport.toString() != QStringLiteral("file")
                && transport.toString() != QStringLiteral("hls")
                && transport.toString() != QStringLiteral("dash"))) {
            outcome.error = QStringLiteral("Invalid media delivery response.");
            return outcome;
        }
        MediaDeliverySelection selection;
        selection.container = container.toString();
        selection.transport = transport.toString();
        selection.videoStreamIndex = streamIndexValue(selectionObject, QStringLiteral("videoStreamIndex"));
        selection.audioStreamIndex = streamIndexValue(selectionObject, QStringLiteral("audioStreamIndex"));
        delivery.selection = selection;
    }

    switch (delivery.kind) {
    case DeliveryKind::Original:
    case DeliveryKind::Cached:
    case DeliveryKind::Copy:
        if (delivery.url.trimmed().isEmpty()
            || (delivery.kind == DeliveryKind::Copy && !delivery.selection)) {
            outcome.error = QStringLiteral("Invalid media delivery response.");
            return outcome;
        }
        break;
    case DeliveryKind::Encoded:
        break;
    case DeliveryKind::Incompatible:
        if (delivery.reason.isEmpty()) delivery.reason = QStringLiteral("unknown");
        break;
    }
    outcome.ok = true;
    outcome.delivery = delivery;
    return outcome;
}

DeliveryNegotiator::DeliveryNegotiator(core::ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void DeliveryNegotiator::negotiate(const MediaDeliveryRequest &request,
                                   const DestinationCapabilities &capabilities,
                                   Callback callback) const
{
    MediaDeliveryOutcome outcome;
    if (api_ == nullptr) {
        outcome.error = QStringLiteral("No authenticated API client is available.");
        if (callback) callback(outcome);
        return;
    }
    if (request.id.isEmpty()) {
        outcome.error = QStringLiteral("The delivery request needs a media identifier.");
        if (callback) callback(outcome);
        return;
    }
    if (request.kind == QStringLiteral("video") && request.requestId.isEmpty()) {
        outcome.error = QStringLiteral("Video delivery requires a client request identifier.");
        if (callback) callback(outcome);
        return;
    }
    const QJsonObject body = request.toJson(capabilities);
    api_->postJson(path(), body, [callback, expectedRequestId = request.requestId](const core::ApiResponse &response) {
        if (callback) callback(parseMediaDeliveryResponse(response, expectedRequestId));
    });
}

} // namespace baander::playback
