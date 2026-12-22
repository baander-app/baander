#pragma once

#include "core/api_client.h"

#include "baander/client/media/delivery.h"

#include <QJsonObject>
#include <QString>

#include <functional>
#include <optional>

namespace baander::playback {

struct DestinationCapabilities : client::DestinationCapabilities
{
    /** mpv's decoders on a TV box or a computer, with passthrough codecs and ten-bit HDR. */
    static DestinationCapabilities tvBox();
    /** The track formats mpv decodes from the file as it is. */
    static DestinationCapabilities music();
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
};

struct MediaDeliverySelection
{
    QString container;
    QString transport;
    std::optional<int> videoStreamIndex;
    std::optional<int> audioStreamIndex;
};

using DeliveryKind = client::DeliveryKind;

QString deliveryKindName(DeliveryKind kind);

struct MediaDelivery
{
    bool valid = false;
    DeliveryKind kind = DeliveryKind::Incompatible;
    QString reason;
    QString url;
    QString selectedSubtitleKey;
    QString subtitleDelivery;
    std::optional<bool> sourceQualityAvailable;
    std::optional<MediaDeliverySelection> selection;

    bool hasPlayableUrl() const { return !url.isEmpty(); }
    bool requiresSigning() const { return client::needsSigning(kind); }
    /** Unix epoch milliseconds at which the URL's `exp` signature stops being accepted. */
    std::optional<qint64> urlExpiresAtMs() const;
};

struct MediaDeliveryOutcome
{
    bool ok = false;
    /** 0 when no answer came. */
    int status = 0;
    MediaDelivery delivery;
    QString error;
    QString refusalReason;
};

/** The code a refusal's body gives for its reason, such as `party_no_stream_free`; empty without one. */
QString refusalReason(const QJsonObject &body);
/** What the listener reads about media that cannot play for the `reason` of a delivery. */
QString incompatibilityText(const QString &reason);

/** The client core's negotiateDelivery() for one member's client. */
class DeliveryNegotiator
{
public:
    using Callback = std::function<void(const MediaDeliveryOutcome &)>;

    explicit DeliveryNegotiator(core::ApiClient *api) : api_(api) {}

    /** The callback comes after this has returned, except without a client. */
    void negotiate(const MediaDeliveryRequest &request, const DestinationCapabilities &capabilities,
                   Callback callback) const;

private:
    core::ApiClient *api_ = nullptr;
};

} // namespace baander::playback
