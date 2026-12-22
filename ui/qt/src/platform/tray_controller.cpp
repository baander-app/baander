#include "platform/tray_controller.h"

#include "core/identity.h"
#include "platform/application_menu.h"

#include <QGuiApplication>
#include <QIcon>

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
}

} // namespace baander::platform
