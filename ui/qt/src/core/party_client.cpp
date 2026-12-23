#include "core/party_client.h"

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/live_socket.h"

namespace baander::core {

PartyClient::PartyClient()
    : client_(appLoop())
{
}

void PartyClient::attach(ApiClient *api, const QString &userId, LiveSocket *socket)
{
    if (api == nullptr || socket == nullptr || userId.isEmpty()) return client_.detach();
    attached_ = std::make_unique<QObject>();
    QObject::connect(api, &QObject::destroyed, attached_.get(), [this] { client_.detach(); });
    QObject::connect(socket, &QObject::destroyed, attached_.get(), [this] { client_.detach(); });
    client_.attach(api->coreClient(), toCore(userId), socket->coreSocket());
}

} // namespace baander::core
