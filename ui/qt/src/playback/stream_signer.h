#pragma once

#include "core/api_client.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QStringList>

#include <functional>
#include <optional>

namespace baander::playback {

struct EncodedSignRequest
{
    QString videoId;
    QString requestId;
    QString transport = QStringLiteral("hls");
    std::optional<int> audioStreamIndex;
    int audioOffsetMs = 0;
    QString selectedSubtitleKey;
    QString selectedSubtitleRevision;
    int subtitleOffsetMs = 0;
    std::optional<QString> qualityTier;
    QString party;
    double position = 0;
    bool paused = false;
    bool refresh = false;
    QStringList jobIds;
    QString attachedSet;

    QString manifestPath() const;
    QJsonObject toJson() const;
};

struct EncodedSignResult
{
    bool ok = false;
    int status = 0;
    QString error;
    QString refusalReason;
    QString url;
    QString requestId;
    QString jobId;
    QString sessionId;
    QStringList jobIds;
    int generation = 0;
    int revision = 0;
    double position = 0;
    double duration = 0;
    double startTime = 0;
    bool hasStartTime = false;
    bool ready = false;
    QString statusName;
    QString renditionSet;
    /** What the server still does before the stream is ready, also in a refusal; empty when it names none. */
    QString preparationStage;
    qint64 expiresAtMs = 0;

    bool ended() const { return status == 410; }
};

class EncodedStreamSigner : public QObject
{
    Q_OBJECT

public:
    using Callback = std::function<void(const EncodedSignResult &)>;

    explicit EncodedStreamSigner(core::ApiClient *api, QObject *parent = nullptr);

    void sign(const EncodedSignRequest &request, Callback callback) const;

    static QString path() { return QStringLiteral("/api/stream/sign"); }

private:
    core::ApiClient *api_ = nullptr;
};

EncodedSignResult parseEncodedSignResponse(const core::ApiResponse &response);
qint64 signedUrlExpiresAtMs(const QString &url);

} // namespace baander::playback
