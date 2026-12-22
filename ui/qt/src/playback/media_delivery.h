#pragma once

#include "core/api_client.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QUrl>

#include <functional>
#include <optional>

namespace baander::playback {

/** What a destination plays back, as the delivery endpoint accepts it. */
struct DestinationCapabilities
{
    QStringList containers;
    QStringList videoCodecs;
    QStringList audioCodecs;
    QStringList passthroughAudioCodecs;
    QStringList transports;
    QStringList pixelFormats;
    std::optional<int> maxWidth;
    std::optional<int> maxHeight;
    std::optional<int> maxAudioChannels;
    int maxBitDepth = 8;
    bool supportsHdr = false;
    bool selectsTracksInFile = false;

    /** The TV box capability profile: mpv decoders, passthrough codecs and ten-bit HDR. */
    static DestinationCapabilities tvBox();
    /** The track formats mpv decodes from the file as it is. */
    static DestinationCapabilities music();
    QJsonObject toJson() const;
};

struct MediaDeliveryRequest
{
    QString kind = QStringLiteral("video");
    QString id;
    QString requestId;
    bool discTitle = false;
    std::optional<int> audioStreamIndex;
    int audioOffsetMs = 0;
    std::optional<QString> qualityTier;
    QString selectedSubtitleKey;
    QString selectedSubtitleRevision;
    int subtitleOffsetMs = 0;
    bool subtitleRendererSupported = true;
    bool subtitleBurnIn = false;
    bool sourcePlaybackFailed = false;
    QString party;

    /** Disc titles are copied at the Source tier so passthrough audio stays in the file. */
    std::optional<QString> effectiveQualityTier() const;
    QJsonObject toJson(const DestinationCapabilities &capabilities) const;
};

struct MediaDeliverySelection
{
    QString container;
    QString transport;
    std::optional<int> videoStreamIndex;
    std::optional<int> audioStreamIndex;
};

enum class DeliveryKind {
    Original,
    Cached,
    Copy,
    Encoded,
    Incompatible,
};

QString deliveryKindName(DeliveryKind kind);
std::optional<DeliveryKind> deliveryKindFromName(const QString &name);

struct MediaDelivery
{
    bool valid = false;
    DeliveryKind kind = DeliveryKind::Incompatible;
    QString reason;
    QString url;
    QString requestId;
    QString jobId;
    QString sessionId;
    QString selectedSubtitleKey;
    QString subtitleDelivery;
    std::optional<bool> sourceQualityAvailable;
    std::optional<MediaDeliverySelection> selection;

    bool hasPlayableUrl() const;
    bool requiresSigning() const { return kind == DeliveryKind::Encoded || kind == DeliveryKind::Copy; }
    /** Unix epoch milliseconds at which the URL's `exp` signature stops being accepted. */
    std::optional<qint64> urlExpiresAtMs() const;
};

struct MediaDeliveryOutcome
{
    bool ok = false;
    int status = 0;
    MediaDelivery delivery;
    QString error;
    QString refusalReason;
};

/** The code a refusal's body gives for its reason, such as `party_no_stream_free`; empty without one. */
QString refusalReason(const QJsonObject &body);
/** What the listener reads about media that cannot play for the `reason` of a delivery. */
QString incompatibilityText(const QString &reason);

/** Parses a delivery response and validates the fields the player loads and selects with. */
MediaDeliveryOutcome parseMediaDeliveryResponse(const core::ApiResponse &response, const QString &expectedRequestId);
MediaDeliveryOutcome parseMediaDeliveryJson(const QJsonObject &json, const QString &expectedRequestId, int status = 200);

/** Negotiates delivery for one member through `POST /api/stream/delivery`. */
class DeliveryNegotiator : public QObject
{
    Q_OBJECT

public:
    using Callback = std::function<void(const MediaDeliveryOutcome &)>;

    explicit DeliveryNegotiator(core::ApiClient *api, QObject *parent = nullptr);

    void negotiate(const MediaDeliveryRequest &request, const DestinationCapabilities &capabilities,
                   Callback callback) const;

    static QString path() { return QStringLiteral("/api/stream/delivery"); }

private:
    core::ApiClient *api_ = nullptr;
};

} // namespace baander::playback
