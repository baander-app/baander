#include "desktop/desktop_live.h"

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "desktop/desktop_auth_controller.h"

#include "baander/client/live/families.h"

namespace baander::desktop {

DesktopLive::DesktopLive(DesktopAuthController *auth, QObject *parent)
    : QObject(parent)
    , socket_(auth->apiClient())
    , updates_(core::appLoop(), auth->apiClient()->coreClient(), socket_.coreSocket())
    , live_(auth->session(), updates_)
{
    scope_.connect(updates_.stateChanged, [this] { emit stateChanged(); });
    scope_.connect(updates_.changed, [this](const std::vector<std::string> &families) { emit changed(core::listToQt(families)); });
    scope_.connect(updates_.stopped, [this] { emit sessionEnded(); });
}

QString DesktopLive::state() const
{
    return core::toQt(client::nameOf(updates_.state().status));
}

QStringList DesktopLive::families() const
{
    return core::listToQt(updates_.state().families);
}

bool DesktopLive::isFamily(const QString &name) const
{
    return client::isLiveFamily(core::toCore(name));
}

} // namespace baander::desktop
