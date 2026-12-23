#include "core/live_socket.h"

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

namespace baander::core {

QString serializedOrigin(const QUrl &baseUrl)
{
    const auto url = urlToCore(baseUrl);
    return url && url->isHttp() ? toQt(url->origin()) : QString();
}

LiveSocket::LiveSocket(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api->coreClient())
    , own_(std::make_unique<client::LiveSocket>(appLoop(), api_, webSocket_))
    , socket_(*own_)
{
    connectSignals();
}

LiveSocket::LiveSocket(client::LiveSocket &socket, client::ApiClient &api, QObject *parent)
    : QObject(parent)
    , api_(api)
    , socket_(socket)
{
    connectSignals();
}

void LiveSocket::connectSignals()
{
    scope_.connect(socket_.connected, [this] { emit connected(); });
    scope_.connect(socket_.disconnected, [this] { emit disconnected(); });
    scope_.connect(socket_.messageReceived, [this](const client::Json &message) { emit messageReceived(objectToQt(message)); });
    scope_.connect(socket_.failed, [this](const std::string &reason) { emit errorOccurred(toQt(reason)); });
}

void LiveSocket::setWebSocketUrl(const QUrl &url)
{
    socket_.setAddress(url.isValid() ? urlToCore(url) : std::nullopt);
}

void LiveSocket::setReconnectPolicy(int initialDelayMs, int maxDelayMs)
{
    socket_.setReconnectDelays(client::milliseconds(initialDelayMs), client::milliseconds(maxDelayMs));
}

void LiveSocket::setKeepaliveInterval(int milliseconds)
{
    socket_.setKeepalive(client::milliseconds(milliseconds));
}

bool LiveSocket::send(const QJsonObject &message)
{
    return socket_.send(jsonToCore(message));
}

QString LiveSocket::origin() const
{
    return toQt(api_.server().origin());
}

} // namespace baander::core
