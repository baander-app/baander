#include "desktop/desktop_client.h"

#include "core/api_client.h"
#include "core/bridge/qt_loop_host.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_live.h"

#include "baander/client/app/server_names.h"

namespace baander::desktop {

DesktopClient::DesktopClient(DesktopAuthController *auth, DesktopLive *live, QObject *parent)
    : ClientNames(parent)
{
    client::addServerNames(registry_, core::appLoop(), auth->apiClient()->coreClient(), live->updates());
}

DesktopClient::~DesktopClient()
{
    emit ending();
}

} // namespace baander::desktop
