#include "core/playback_endpoint_client.h"

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/live_socket.h"

#include <utility>

namespace baander::core {

QString processPageIdentity()
{
    static const QString identity = toQt(appLoop().uuid());
    return identity;
}

PlaybackEndpointClient::PlaybackEndpointClient(QObject *parent)
    : QObject(parent)
    , endpoint_(appLoop())
{
    endpoint_.setPrepareGate([this](const client::PlaybackCommand &command, std::function<void(std::string_view)> answer) {
        decide(command, answer);
    });
    scope_.connect(endpoint_.socketClosed, [this] { emit socketClosed(); });
    scope_.connect(endpoint_.registered, [this] { emit registered(snapshot()); });
    scope_.connect(endpoint_.snapshotChanged, [this] { emit snapshotChanged(snapshot()); });
    scope_.connect(endpoint_.commandRejected, [this](const std::string &id, const std::string &reason) {
        emit commandRejected(toQt(id), toQt(reason));
    });
    scope_.connect(endpoint_.commandAcknowledged, [this](const std::string &id, const client::Json &ack) {
        emit commandAcknowledged(toQt(id), objectToQt(ack));
    });
    scope_.connect(endpoint_.failed, [this](const std::string &message) { emit errorOccurred(toQt(message)); });
}

void PlaybackEndpointClient::configure(const QString &deviceId, const QString &endpointId, const QString &name,
                                       const QStringList &capabilities, const QString &pageId)
{
    endpoint_.configure({.id = toCore(deviceId),
                         .name = toCore(name),
                         .kind = "tv",
                         .capabilities = listToCore(capabilities),
                         .pageId = toCore(pageId)},
                        toCore(endpointId));
}

void PlaybackEndpointClient::attach(ApiClient *api, LiveSocket *socket)
{
    attached_ = std::make_unique<QObject>();
    connect(api, &QObject::destroyed, attached_.get(), [this] { endpoint_.detach(); });
    connect(socket, &QObject::destroyed, attached_.get(), [this] { endpoint_.detach(); });
    endpoint_.attach(api->coreClient(), socket->coreSocket());
}

void PlaybackEndpointClient::setAdapter(PlaybackAdapter *adapter)
{
    endpoint_.setAdapter(nullptr);
    player_.reset();
    if (adapter != nullptr) endpoint_.setAdapter(&player_.emplace(adapter));
}

void PlaybackEndpointClient::decide(const client::PlaybackCommand &command, const std::function<void(std::string_view)> &answer)
{
    const PlaybackCommand asked = commandToQt(command);
    // The core drops an answer that comes too late, so the decision runs only while this object lives.
    auto passed = scope_.callback([this, asked, answer] {
        answer(toCore(prepareDecision_ ? prepareDecision_(asked) : QString()));
    });
    if (!prepareGate_) return passed();
    prepareGate_(asked, [passed, answer](const QString &reason) mutable {
        if (reason.isEmpty()) passed();
        else answer(toCore(reason));
    });
}

QString PlaybackEndpointClient::sendControlStop()
{
    return toQt(endpoint_.sendControlStop());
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
