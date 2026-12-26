#pragma once

#include <QHash>
#include <QMenu>
#include <QObject>
#include <QString>
#include <QSystemTrayIcon>

#include <memory>

namespace baander::platform {

class ApplicationMenu;

/**
 * The icon in the system tray, and the messages that the desktop shows for the client. A click on the icon brings the
 * window to the front; its menu controls playback. The window reads this as `trayIcon`.
 */
class TrayController : public QObject
{
    Q_OBJECT

public:
    explicit TrayController(ApplicationMenu *menu, QObject *parent = nullptr);

    void setVisible(bool visible) { icon_.setVisible(visible); }
    /** The desktop has a tray with the icon in it, from which a hidden window comes back. */
    Q_INVOKABLE bool isShown() const;

    /** Shows a message beside the window. `purpose` comes back with a click on it. */
    Q_INVOKABLE void showMessage(const QString &purpose, const QString &title, const QString &text);

signals:
    void messageClicked(const QString &purpose);

private:
    void showThroughIcon(const QString &purpose, const QString &title, const QString &text);

    std::unique_ptr<QMenu> menu_;
    QSystemTrayIcon icon_;
    /** Of the message that the icon showed last. */
    QString iconPurpose_;

#ifdef BAANDER_QT_HAVE_DBUS
private slots:
    void keepActivationToken(uint id, const QString &token);
    void notificationInvoked(uint id, const QString &action);
    void notificationClosed(uint id, uint reason);

private:
    void listen();

    struct Notification
    {
        QString purpose;
        QByteArray activationToken;
    };

    bool listening_ = false;
    /** The open ones, by the ID of the desktop's service. */
    QHash<uint, Notification> notifications_;
#endif
};

} // namespace baander::platform
