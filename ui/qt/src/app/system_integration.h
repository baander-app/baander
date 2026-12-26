#pragma once

#include "app/now_playing.h"
#include "platform/application_menu.h"
#include "platform/sleep_inhibitor.h"
#include "platform/tray_controller.h"
#include "platform/wake_monitor.h"

#include <QMenuBar>
#include <QObject>

#include <memory>

namespace baander::platform {
class MediaControls;
class SingleInstance;
}

namespace baander::app {

class AppController;
class UiModeStore;

/**
 * Connects the client to the operating system: the media panel and media keys, the tray icon of the
 * desktop shell, the macOS menu bar, the display's and the computer's sleep and later starts of the
 * application. It needs a QApplication, which the tray's menu is a widget of.
 */
class SystemIntegration : public QObject
{
    Q_OBJECT

public:
    SystemIntegration(AppController *controller, UiModeStore *uiMode, platform::SingleInstance *instance,
                      QObject *parent = nullptr);
    ~SystemIntegration() override;

    /** The window reads this menu as `applicationMenu`, and carries out what it asks. */
    platform::ApplicationMenu *menu() { return &menu_; }
    /** The window reads it as `trayIcon`. */
    platform::TrayController *tray() { return &tray_; }

protected:
    /** macOS sends a `baander://` link to the running application as an event. */
    bool eventFilter(QObject *watched, QEvent *event) override;

private:
    NowPlaying player_;
    platform::ApplicationMenu menu_{&player_};
    platform::TrayController tray_{&menu_};
    platform::SleepInhibitor sleepInhibitor_;
    platform::WakeMonitor wakeMonitor_;
    std::unique_ptr<platform::MediaControls> mediaControls_;
#ifdef Q_OS_MACOS
    std::unique_ptr<QMenuBar> menuBar_ = menu_.createMenuBar();
#endif
};

} // namespace baander::app
