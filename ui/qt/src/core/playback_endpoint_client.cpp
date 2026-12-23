#include "core/playback_endpoint_client.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <utility>

namespace baander::core {

QString processPageIdentity()
{
    static const QString identity = toQt(appLoop().uuid());
    return identity;
}

PlaybackEndpointClient::PlaybackEndpointClient(client::PlaybackEndpointClient &endpoint, QObject *parent)
    : QObject(parent)
    , endpoint_(endpoint)
{
    scope_.connect(endpoint_.commandRejected, [this](const std::string &id, const std::string &reason) {
        emit commandRejected(toQt(id), toQt(reason));
    });
    scope_.connect(endpoint_.commandAcknowledged, [this](const std::string &id, const client::Json &ack) {
        emit commandAcknowledged(toQt(id), objectToQt(ack));
    });
}

void PlaybackEndpointClient::setPrepareGate(PrepareGate gate)
{
    endpoint_.setPrepareGate([gate = std::move(gate)](const client::PlaybackCommand &command, std::function<void(std::string_view)> answer) {
        gate(commandToQt(command), [answer = std::move(answer)](const QString &reason) { answer(toCore(reason)); });
    });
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
