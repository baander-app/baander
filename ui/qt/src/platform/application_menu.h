#pragma once

#include <QHash>
#include <QObject>
#include <QString>
#include <QVariantList>

#include <memory>

class QAction;
class QMenu;
class QMenuBar;
class QWindow;

namespace baander::platform {

class MediaPlayer;

/**
 * The commands of the tray, the title bar's menu and the macOS menu bar, which share one enabled
 * state. It plays, seeks, edits and opens web pages itself; the window does the rest on a signal, and
 * says through the two writable properties what is possible in it.
 */
class ApplicationMenu : public QObject
{
    Q_OBJECT
    /** For the title bar: maps of `id`, `label`, `shortcut` and `enabled`, or of `separator`. */
    Q_PROPERTY(QVariantList entries READ entries NOTIFY changed)
    /** The desktop shell is in view and signed in. */
    Q_PROPERTY(bool shellReachable READ isShellReachable WRITE setShellReachable NOTIFY changed)
    /** The window is in view and nothing else would stay behind it. */
    Q_PROPERTY(bool windowHideable READ isWindowHideable WRITE setWindowHideable NOTIFY changed)

public:
    explicit ApplicationMenu(MediaPlayer *player, QObject *parent = nullptr);

    QVariantList entries() const;
    Q_INVOKABLE void trigger(const QString &id);

    bool isShellReachable() const { return shellReachable_; }
    void setShellReachable(bool reachable);
    bool isWindowHideable() const { return windowHideable_; }
    void setWindowHideable(bool hideable);

    std::unique_ptr<QMenu> createTrayMenu() const;
    /** The menu bar that macOS shows at the top of the screen. */
    std::unique_ptr<QMenuBar> createMenuBar() const;

    /** Brings a visible window to the front, also out of the task bar. */
    Q_INVOKABLE void activate(QWindow *window) const;

signals:
    void changed();
    void showRequested();
    void hideRequested();
    void settingsRequested();
    void fullScreenRequested();
    void tvModeRequested();
    void minimizeRequested();
    /** Maximizes the window, or gives it its size back. */
    void zoomRequested();
    void quitRequested();

private:
    QAction *add(const QString &id, const QString &text);
    /** Appends the actions; an empty ID is a separator. */
    void fill(QMenu *menu, const QStringList &ids) const;
    void showPlayback();

    MediaPlayer *player_;
    QHash<QString, QAction *> actions_;
    bool shellReachable_ = false;
    bool windowHideable_ = false;
};

} // namespace baander::platform
