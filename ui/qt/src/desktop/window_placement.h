#pragma once

#include <QList>
#include <QObject>
#include <QPoint>
#include <QPointer>
#include <QRect>
#include <QSize>
#include <QTimer>
#include <QWindow>

#include <optional>

namespace baander::desktop {

class DesktopSettings;

/** Where a window was: its size and place while it was neither maximized nor in full screen. */
struct WindowPlace
{
    /** Invalid until a window has been shown. */
    QSize size;
    /** Nothing where the system places windows itself, as Wayland does. */
    std::optional<QPoint> position;
    bool maximized = false;

    bool operator==(const WindowPlace &) const = default;
};

/**
 * Fits a window into the one of `screens` that shows most of it. It loses a position that no screen has any more, such
 * as that of an unplugged monitor, and is then fitted into the first screen. Without a position it can open on any of
 * them, so its size only has to fit the largest.
 */
WindowPlace fittedInto(WindowPlace place, const QList<QRect> &screens);

/** Opens a window where it was last, and keeps where it goes. */
class WindowPlacement : public QObject
{
    Q_OBJECT

public:
    explicit WindowPlacement(DesktopSettings &settings, QObject *parent = nullptr);

    /** For a window that is not shown yet. True when it was maximized, which only a shown window can be again. */
    Q_INVOKABLE bool restore(QWindow *window);

private:
    void keep();

    DesktopSettings &settings_;
    QPointer<QWindow> window_;
    /** A window that is maximized can report its new size before its new state. */
    QTimer delay_;
};

} // namespace baander::desktop
