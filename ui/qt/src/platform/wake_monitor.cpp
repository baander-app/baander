#include "platform/wake_monitor.h"

#ifdef BAANDER_QT_HAVE_DBUS
#include <QDBusConnection>
#endif

namespace baander::platform {

WakeMonitor::WakeMonitor(QObject *parent)
    : QObject(parent)
{
#ifdef BAANDER_QT_HAVE_DBUS
    QDBusConnection::systemBus().connect(
        QStringLiteral("org.freedesktop.login1"), QStringLiteral("/org/freedesktop/login1"),
        QStringLiteral("org.freedesktop.login1.Manager"), QStringLiteral("PrepareForSleep"), this, SLOT(prepareForSleep(bool)));
#endif
}

void WakeMonitor::prepareForSleep(bool starting)
{
    if (!starting) emit woke();
}

} // namespace baander::platform
