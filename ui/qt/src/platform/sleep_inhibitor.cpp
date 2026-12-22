#include "platform/sleep_inhibitor.h"

#include "core/identity.h"

#if defined(BAANDER_QT_HAVE_DBUS)
#include <QDBusMessage>
#include <QDBusPendingCallWatcher>
#include <QDBusPendingReply>
#elif defined(Q_OS_WIN)
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#elif defined(Q_OS_MACOS)
#include <IOKit/pwr_mgt/IOPMLib.h>
#endif

namespace baander::platform {

namespace {

#if defined(BAANDER_QT_HAVE_DBUS)
QDBusMessage screenSaverCall(const QString &method)
{
    return QDBusMessage::createMethodCall(
        QStringLiteral("org.freedesktop.ScreenSaver"), QStringLiteral("/org/freedesktop/ScreenSaver"),
        QStringLiteral("org.freedesktop.ScreenSaver"), method);
}
#endif

} // namespace

SleepInhibitor::SleepInhibitor(QObject *parent)
    : QObject(parent)
{
}

SleepInhibitor::~SleepInhibitor()
{
    setActive(false);
}

void SleepInhibitor::setActive(bool active)
{
    if (active_ == active) return;
    active_ = active;
    apply();
}

void SleepInhibitor::apply()
{
#if defined(BAANDER_QT_HAVE_DBUS)
    if (requesting_) return;
    if (!active_) {
        if (cookie_) bus_.send(screenSaverCall(QStringLiteral("UnInhibit")) << *cookie_);
        cookie_.reset();
        return;
    }
    requesting_ = true;
    auto *watcher = new QDBusPendingCallWatcher(
        bus_.asyncCall(screenSaverCall(QStringLiteral("Inhibit"))
                       << core::identity::displayName.toString() << QStringLiteral("Playing a video")),
        this);
    connect(watcher, &QDBusPendingCallWatcher::finished, this, [this, watcher] {
        watcher->deleteLater();
        requesting_ = false;
        const QDBusPendingReply<uint> reply(*watcher);
        // A session without the service, such as a kiosk's, has no screen saver either.
        if (reply.isError()) return;
        cookie_ = reply.value();
        if (!active_) apply();
    });
#elif defined(Q_OS_WIN)
    SetThreadExecutionState(active_ ? ES_CONTINUOUS | ES_DISPLAY_REQUIRED | ES_SYSTEM_REQUIRED : ES_CONTINUOUS);
#elif defined(Q_OS_MACOS)
    if (active_) {
        IOPMAssertionCreateWithName(kIOPMAssertionTypePreventUserIdleDisplaySleep, kIOPMAssertionLevelOn,
                                    CFSTR("Playing a video"), &assertion_);
    } else {
        IOPMAssertionRelease(assertion_);
        assertion_ = kIOPMNullAssertionID;
    }
#endif
}

} // namespace baander::platform
