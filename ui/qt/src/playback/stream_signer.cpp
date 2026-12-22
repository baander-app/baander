#include "playback/stream_signer.h"

#include "playback/media_delivery.h"

#include <QJsonArray>
#include <QJsonValue>
#include <QUrl>
#include <QUrlQuery>

#include <cmath>

namespace baander::playback {

QString EncodedSignRequest::manifestPath() const
{
    const QString extension = transport == QStringLiteral("dash")
        ? QStringLiteral("manifest.mpd")
        : QStringLiteral("master.m3u8");
    return QStringLiteral("/api/transcode/%1/%2").arg(videoId, extension);
}

QJsonObject EncodedSignRequest::toJson() const
{
    QJsonObject object;
    object.insert(QStringLiteral("path"), manifestPath());
    object.insert(QStringLiteral("requestId"), requestId);
    if (audioStreamIndex) object.insert(QStringLiteral("audioStreamIndex"), *audioStreamIndex);
    if (audioOffsetMs != 0) object.insert(QStringLiteral("audioOffsetMs"), audioOffsetMs);
    if (!selectedSubtitleKey.isEmpty()) object.insert(QStringLiteral("selectedSubtitleKey"), selectedSubtitleKey);
    if (!selectedSubtitleRevision.isEmpty()) {
        object.insert(QStringLiteral("selectedSubtitleRevision"), selectedSubtitleRevision);
    }
    if (subtitleOffsetMs != 0) object.insert(QStringLiteral("subtitleOffsetMs"), subtitleOffsetMs);
    if (qualityTier) object.insert(QStringLiteral("qualityTier"), *qualityTier);
    if (!party.isEmpty()) object.insert(QStringLiteral("party"), party);
    if (refresh) {
        object.insert(QStringLiteral("refresh"), true);
        QJsonArray ids;
        for (const QString &jobId : jobIds) ids.append(jobId);
        object.insert(QStringLiteral("jobIds"), ids);
        if (!attachedSet.isEmpty()) object.insert(QStringLiteral("attachedSet"), attachedSet);
    } else {
        const double start = std::isfinite(position) && position > 0 ? position : 0.0;
        object.insert(QStringLiteral("position"), start);
        object.insert(QStringLiteral("status"), paused ? QStringLiteral("paused") : QStringLiteral("running"));
    }
    return object;
}

qint64 signedUrlExpiresAtMs(const QString &url)
{
    if (url.isEmpty()) return 0;
    const QUrl parsed(url, QUrl::StrictMode);
    if (!parsed.isValid()) return 0;
    const QString text = QUrlQuery(parsed).queryItemValue(QStringLiteral("exp"));
    if (text.isEmpty()) return 0;
    bool ok = false;
    const qint64 seconds = text.toLongLong(&ok);
    if (!ok || seconds <= 0) return 0;
    return (seconds + 1) * 1000;
}

EncodedSignResult parseEncodedSignResponse(const core::ApiResponse &response)
{
    EncodedSignResult result;
    result.status = response.status;
    if (!response.ok || !response.json.isObject()) {
        if (response.json.isObject()) {
            const QJsonObject root = response.json.object();
            result.refusalReason = refusalReason(root);
            const QJsonValue error = root.value(QStringLiteral("error"));
            if (error.isString()) result.error = error.toString();
            else if (error.isObject()) {
                const QJsonObject details = error.toObject();
                result.error = details.value(QStringLiteral("message")).toString();
                result.preparationStage = details.value(QStringLiteral("details")).toObject()
                                              .value(QStringLiteral("preparationStage")).toString();
            }
        }
        if (result.error.isEmpty()) {
            result.error = response.error.isEmpty()
                ? QStringLiteral("Stream signing failed with status %1.").arg(response.status)
                : response.error;
        }
        return result;
    }
    const QJsonObject root = response.json.object();
    result.ok = true;
    const QJsonValue url = root.value(QStringLiteral("url"));
    result.url = url.isString() ? url.toString() : QString();
    const QJsonValue requestId = root.value(QStringLiteral("requestId"));
    result.requestId = requestId.isString() ? requestId.toString() : QString();
    const QJsonValue jobId = root.value(QStringLiteral("jobId"));
    result.jobId = jobId.isString() ? jobId.toString() : QString();
    const QJsonValue sessionId = root.value(QStringLiteral("sessionId"));
    result.sessionId = sessionId.isString() ? sessionId.toString() : QString();
    const QJsonValue jobs = root.value(QStringLiteral("jobIds"));
    if (jobs.isArray()) {
        for (const QJsonValue &entry : jobs.toArray()) {
            if (entry.isString()) result.jobIds.append(entry.toString());
        }
    }
    if (result.jobId.isEmpty() && !result.jobIds.isEmpty()) result.jobId = result.jobIds.first();
    result.generation = root.value(QStringLiteral("generation")).toInt();
    result.revision = root.value(QStringLiteral("revision")).toInt();
    result.position = root.value(QStringLiteral("position")).toDouble();
    result.duration = root.value(QStringLiteral("duration")).toDouble();
    if (root.value(QStringLiteral("startTime")).isDouble()) {
        result.startTime = root.value(QStringLiteral("startTime")).toDouble();
        result.hasStartTime = true;
    }
    result.ready = root.value(QStringLiteral("ready")).toBool();
    result.statusName = root.value(QStringLiteral("status")).toString();
    result.renditionSet = root.value(QStringLiteral("renditionSet")).toString();
    result.preparationStage = root.value(QStringLiteral("preparationStage")).toString();
    const QJsonValue exp = root.value(QStringLiteral("exp"));
    if (exp.isDouble()) result.expiresAtMs = (static_cast<qint64>(exp.toDouble()) + 1) * 1000;
    if (result.expiresAtMs == 0) result.expiresAtMs = signedUrlExpiresAtMs(result.url);
    return result;
}

EncodedStreamSigner::EncodedStreamSigner(core::ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void EncodedStreamSigner::sign(const EncodedSignRequest &request, Callback callback) const
{
    EncodedSignResult failure;
    if (api_ == nullptr) {
        failure.error = QStringLiteral("No authenticated API client is available.");
        if (callback) callback(failure);
        return;
    }
    if (request.videoId.isEmpty() || request.requestId.isEmpty()) {
        failure.error = QStringLiteral("Signing an encoded stream needs a video and request identifier.");
        if (callback) callback(failure);
        return;
    }
    api_->postJson(path(), request.toJson(), [callback](const core::ApiResponse &response) {
        if (callback) callback(parseEncodedSignResponse(response));
    });
}

} // namespace baander::playback
