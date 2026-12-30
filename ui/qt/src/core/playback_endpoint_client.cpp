#include "core/playback_endpoint_client.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

namespace baander::core {

QString processPageIdentity()
{
    static const QString identity = toQt(appLoop().uuid());
    return identity;
}

std::vector<std::string> playbackCapabilities()
{
    // The desktop and the TV mode both have controls for books and episodes. The core declares the Android TV app without them.
    return {"song", "video", "spoken", "volume", "subtitle-rendering"};
}

PlaybackEndpointClient::PlaybackEndpointClient(client::PlaybackEndpointClient &endpoint, QObject *parent)
    : QObject(parent)
    , endpoint_(endpoint)
{
}

PlaybackEndpointInfo PlaybackEndpointClient::endpoint() const
{
    const client::PlaybackEndpoint &endpoint = endpoint_.endpoint();
    return {
        .destinationId = toQt(endpoint.destinationId),
        .incarnationId = toQt(endpoint.incarnationId),
        .epoch = static_cast<int>(endpoint.epoch),
        .capability = toQt(endpoint.capability),
    };
}

QJsonObject PlaybackEndpointClient::snapshot() const
{
    return objectToQt(endpoint_.snapshot());
}

} // namespace baander::core
