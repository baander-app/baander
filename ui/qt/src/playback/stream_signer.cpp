#include "playback/stream_signer.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include "baander/client/media/signed_url.h"
#include "baander/client/media/stream_signing.h"

#include <utility>

namespace baander::playback {

namespace {

client::StreamSignRequest requestToCore(const EncodedSignRequest &request)
{
    return {
        .videoId = core::toCore(request.videoId),
        .requestId = core::toCore(request.requestId),
        .transport = core::toCore(request.transport),
        .audioStreamIndex = request.audioStreamIndex,
        .audioOffsetMs = request.audioOffsetMs,
        .selectedSubtitleKey = core::toCore(request.selectedSubtitleKey),
        .selectedSubtitleRevision = core::toCore(request.selectedSubtitleRevision),
        .subtitleOffsetMs = request.subtitleOffsetMs,
        .qualityTier = request.qualityTier.transform(core::toCore),
        .party = core::toCore(request.party),
        .position = request.position,
        .paused = request.paused,
        .refresh = request.refresh,
        .jobIds = core::listToCore(request.jobIds),
        .attachedSet = core::toCore(request.attachedSet),
    };
}

qint64 expiryToQt(std::optional<client::WallTime> expiry)
{
    return expiry ? expiry->time_since_epoch().count() : 0;
}

EncodedSignResult streamToQt(const client::SignedStream &stream)
{
    return {
        .ok = true,
        .status = 200,
        .error = {},
        .refusalReason = {},
        .url = core::toQt(stream.url),
        .sessionId = core::toQt(stream.sessionId),
        .jobIds = core::listToQt(stream.jobIds),
        .duration = stream.duration,
        .startTime = stream.startTime.value_or(0),
        .hasStartTime = stream.startTime.has_value(),
        .ready = stream.ready,
        .statusName = core::toQt(stream.status),
        .renditionSet = core::toQt(stream.renditionSet),
        .preparationStage = core::toQt(stream.preparationStage),
        .expiresAtMs = expiryToQt(stream.expiresAt),
    };
}

EncodedSignResult refusalToQt(const client::SignRefusal &refusal)
{
    EncodedSignResult result;
    result.status = refusal.failure.status;
    result.error = core::toQt(refusal.failure.message);
    result.refusalReason = core::toQt(refusal.failure.reason);
    result.preparationStage = core::toQt(refusal.preparationStage);
    return result;
}

} // namespace

qint64 signedUrlExpiresAtMs(const QString &url)
{
    return expiryToQt(client::signedUrlExpiry(core::toCore(url)));
}

void EncodedStreamSigner::sign(const EncodedSignRequest &request, Callback callback) const
{
    if (api_ == nullptr) {
        EncodedSignResult result;
        result.error = QStringLiteral("No authenticated API client is available.");
        callback(result);
        return;
    }
    client::signStream(core::appLoop(), api_->coreClient(), requestToCore(request),
                       [callback = std::move(callback)](const std::expected<client::SignedStream, client::SignRefusal> &stream) {
        callback(stream ? streamToQt(*stream) : refusalToQt(stream.error()));
    });
}

} // namespace baander::playback
