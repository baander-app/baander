#pragma once

#include "core/api_client.h"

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
};

struct EncodedSignResult
{
    bool ok = false;
    /** 0 when no answer came. */
    int status = 0;
    QString error;
    QString refusalReason;
    QString url;
    QString sessionId;
    QStringList jobIds;
    double duration = 0;
    double startTime = 0;
    bool hasStartTime = false;
    bool ready = false;
    QString statusName;
    QString renditionSet;
    /** What the server still does before the stream is ready, also in a refusal; empty when it names none. */
    QString preparationStage;
    /** 0 when the address does not say. */
    qint64 expiresAtMs = 0;

    bool ended() const { return status == 410; }
};

/** The client core's signStream() for one member's client. */
class EncodedStreamSigner
{
public:
    using Callback = std::function<void(const EncodedSignResult &)>;

    explicit EncodedStreamSigner(core::ApiClient *api) : api_(api) {}

    /** The callback comes after this has returned, except without a client. */
    void sign(const EncodedSignRequest &request, Callback callback) const;

private:
    core::ApiClient *api_ = nullptr;
};

/** 0 for an address without an `exp`. */
qint64 signedUrlExpiresAtMs(const QString &url);

} // namespace baander::playback
