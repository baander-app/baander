#include "platform/tray_controller.h"

#include "core/identity.h"
#include "platform/application_menu.h"

#include <QGuiApplication>
#include <QIcon>

#ifdef BAANDER_QT_HAVE_DBUS
#include <QDBusConnection>
#include <QDBusMessage>
#include <QDBusPendingCallWatcher>
#include <QDBusPendingReply>
#endif

#include <utility>

namespace baander::platform {

TrayController::TrayController(ApplicationMenu *menu, QObject *parent)
    : QObject(parent)
    , menu_(menu->createTrayMenu())
    , icon_(QGuiApplication::windowIcon())
{
    icon_.setToolTip(core::identity::displayName.toString());
    icon_.setContextMenu(menu_.get());
#ifndef Q_OS_MACOS
    // On macOS a click opens the menu.
    connect(&icon_, &QSystemTrayIcon::activated, menu, [menu](QSystemTrayIcon::ActivationReason reason) {
        if (reason == QSystemTrayIcon::Trigger) emit menu->showRequested();
    });
#endif
    connect(&icon_, &QSystemTrayIcon::messageClicked, this, [this] { emit messageClicked(iconPurpose_); });
}

bool TrayController::isShown() const
{
    return icon_.isVisible() && QSystemTrayIcon::isSystemTrayAvailable();
}

void TrayController::showThroughIcon(const QString &purpose, const QString &title, const QString &text)
{
    iconPurpose_ = purpose;
    icon_.showMessage(title, text, icon_.icon());
}

#ifdef BAANDER_QT_HAVE_DBUS

namespace {

const QString kNotifications = QStringLiteral("org.freedesktop.Notifications");
const QString kNotificationsPath = QStringLiteral("/org/freedesktop/Notifications");

} // namespace

// The icon would hand the message to the same service, but Plasma's icon never tells of a click on it, and a desktop
// without a tray would show nothing.
void TrayController::showMessage(const QString &purpose, const QString &title, const QString &text)
{
    QDBusConnection bus = QDBusConnection::sessionBus();
    // A call without a bus never ends.
    if (!bus.isConnected()) return showThroughIcon(purpose, title, text);
    listen();
    QDBusMessage call = QDBusMessage::createMethodCall(kNotifications, kNotificationsPath, kNotifications, QStringLiteral("Notify"));
    // The service reads the text as markup, and not the title.
    call << core::identity::displayName.toString() << 0U << core::identity::appId.toString() << title << text.toHtmlEscaped()
         << QStringList{QStringLiteral("default"), QStringLiteral("Open")}
         << QVariantMap{{QStringLiteral("desktop-entry"), core::identity::appId.toString()}} << -1;
    auto *watcher = new QDBusPendingCallWatcher(bus.asyncCall(call), this);
    connect(watcher, &QDBusPendingCallWatcher::finished, this, [=, this] {
        watcher->deleteLater();
        const QDBusPendingReply<uint> reply(*watcher);
        // The icon passes the text on to the same kind of service.
        if (reply.isError()) showThroughIcon(purpose, title, text.toHtmlEscaped());
        else notifications_.insert(reply.value(), {.purpose = purpose, .activationToken = {}});
    });
}

void TrayController::listen()
{
    if (std::exchange(listening_, true)) return;
    QDBusConnection bus = QDBusConnection::sessionBus();
    const auto follow = [&](const QString &signal, const char *slot) {
        bus.connect(kNotifications, kNotificationsPath, kNotifications, signal, this, slot);
    };
    follow(QStringLiteral("ActivationToken"), SLOT(keepActivationToken(uint,QString)));
    follow(QStringLiteral("ActionInvoked"), SLOT(notificationInvoked(uint,QString)));
    follow(QStringLiteral("NotificationClosed"), SLOT(notificationClosed(uint,uint)));
}

// The service tells everybody of the notifications of every application.
void TrayController::keepActivationToken(uint id, const QString &token)
{
    if (const auto found = notifications_.find(id); found != notifications_.end()) found->activationToken = token.toUtf8();
}

void TrayController::notificationInvoked(uint id, const QString &)
{
    const auto found = notifications_.constFind(id);
    if (found == notifications_.constEnd()) return;
    // Qt's Wayland platform hands this variable to the compositor with the next activation.
    if (!found->activationToken.isEmpty()) qputenv("XDG_ACTIVATION_TOKEN", found->activationToken);
    emit messageClicked(found->purpose);
}

void TrayController::notificationClosed(uint id, uint)
{
    notifications_.remove(id);
}

#else

void TrayController::showMessage(const QString &purpose, const QString &title, const QString &text)
{
    showThroughIcon(purpose, title, text);
}

#endif

} // namespace baander::platform
