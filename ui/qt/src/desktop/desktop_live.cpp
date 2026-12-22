#include "desktop/desktop_live.h"

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "desktop/desktop_auth_controller.h"

#include "baander/client/live/families.h"

namespace baander::desktop {

namespace {

QStringList namesToQt(const std::vector<std::string> &names)
{
    QStringList converted;
    for (const std::string &name : names) converted.append(core::toQt(name));
    return converted;
}

} // namespace

DesktopLive::DesktopLive(DesktopAuthController *auth, QObject *parent)
    : QObject(parent)
    , auth_(auth)
    , socket_(auth->apiClient())
    , updates_(core::appLoop(), auth->apiClient()->coreClient(), socket_.coreSocket())
{
    scope_.connect(updates_.stateChanged, [this] { emit stateChanged(); });
    scope_.connect(updates_.changed, [this](const std::vector<std::string> &families) { emit changed(namesToQt(families)); });
    scope_.connect(updates_.stopped, [this] { emit sessionEnded(); });

    connect(auth_, &DesktopAuthController::authenticatedChanged, this, [this] {
        // A sign-in that replaces another account reports the change without a sign-out between.
        updates_.stop();
        follow();
    });
    connect(auth_, &DesktopAuthController::profileChanged, this, &DesktopLive::follow);
    follow();
}

QString DesktopLive::state() const
{
    return core::toQt(client::nameOf(updates_.state().status));
}

QStringList DesktopLive::families() const
{
    return namesToQt(updates_.state().families);
}

bool DesktopLive::isFamily(const QString &name) const
{
    return client::isLiveFamily(core::toCore(name));
}

void DesktopLive::follow()
{
    // The server refuses tickets and recovery to an account that has yet to verify its address.
    if (auth_->isAuthenticated() && !auth_->awaitsVerification()) updates_.start();
    else updates_.stop();
}

} // namespace baander::desktop
