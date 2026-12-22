#pragma once

#include <QMenu>
#include <QObject>
#include <QSystemTrayIcon>

#include <memory>

namespace baander::platform {

class ApplicationMenu;

/** The icon in the system tray. A click brings the window to the front; its menu controls playback. */
class TrayController : public QObject
{
    Q_OBJECT

public:
    explicit TrayController(ApplicationMenu *menu, QObject *parent = nullptr);

    void setVisible(bool visible) { icon_.setVisible(visible); }

private:
    std::unique_ptr<QMenu> menu_;
    QSystemTrayIcon icon_;
};

} // namespace baander::platform
