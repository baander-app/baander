#include "desktop/window_placement.h"

#include "desktop/desktop_settings.h"

#include <QGuiApplication>
#include <QScreen>

#include <algorithm>

namespace baander::desktop {

namespace {

qint64 areaOf(const QRect &rect)
{
    return rect.isValid() ? qint64(rect.width()) * rect.height() : 0;
}

bool canBePlaced()
{
    return !QGuiApplication::platformName().startsWith(QLatin1String("wayland"));
}

/** The parts of the screens that windows may cover, the primary one first. */
QList<QRect> usableScreens()
{
    QList<QRect> screens;
    for (const QScreen *screen : QGuiApplication::screens()) screens.append(screen->availableGeometry());
    return screens;
}

} // namespace

WindowPlace fittedInto(WindowPlace place, const QList<QRect> &screens)
{
    if (screens.isEmpty()) return place;
    QRect screen = *std::ranges::max_element(screens, {}, areaOf);
    if (place.position) {
        const QRect window(*place.position, place.size);
        screen = *std::ranges::max_element(screens, {}, [&window](const QRect &each) { return areaOf(each & window); });
        if (!screen.intersects(window)) {
            screen = screens.first();
            place.position.reset();
        }
    }
    place.size = place.size.boundedTo(screen.size());
    if (place.position) {
        const QPoint last = screen.bottomRight() - QPoint(place.size.width() - 1, place.size.height() - 1);
        place.position = QPoint(std::clamp(place.position->x(), screen.left(), last.x()),
                                std::clamp(place.position->y(), screen.top(), last.y()));
    }
    return place;
}

WindowPlacement::WindowPlacement(DesktopSettings &settings, QObject *parent)
    : QObject(parent)
    , settings_(settings)
{
    delay_.setSingleShot(true);
    delay_.setInterval(500);
    connect(&delay_, &QTimer::timeout, this, &WindowPlacement::keep);
}

bool WindowPlacement::restore(QWindow *window)
{
    window_ = window;
    WindowPlace place = settings_.windowPlace();
    if (!place.size.isValid()) place.size = window->size();
    if (!canBePlaced()) place.position.reset();
    place = fittedInto(place, usableScreens());
    window->resize(place.size.expandedTo(window->minimumSize()));
    if (place.position) {
        // Windows takes the scale of the window's screen to place it.
        if (QScreen *screen = QGuiApplication::screenAt(QRect(*place.position, place.size).center())) window->setScreen(screen);
        window->setFramePosition(*place.position);
    }

    const auto moved = [this] {
        if (window_->isVisible()) delay_.start();
    };
    connect(window, &QWindow::widthChanged, this, moved);
    connect(window, &QWindow::heightChanged, this, moved);
    connect(window, &QWindow::xChanged, this, moved);
    connect(window, &QWindow::yChanged, this, moved);
    connect(window, &QWindow::windowStateChanged, this, moved);
    // Closing hides a window too, and an application that quits closes it first.
    connect(window, &QWindow::visibleChanged, this, [this](bool visible) {
        if (!visible && delay_.isActive()) keep();
    });
    return place.maximized;
}

void WindowPlacement::keep()
{
    delay_.stop();
    if (!window_ || window_->windowStates() & (Qt::WindowMinimized | Qt::WindowFullScreen)) return;
    WindowPlace place = settings_.windowPlace();
    place.maximized = window_->windowStates().testFlag(Qt::WindowMaximized);
    if (!place.maximized) {
        place.size = window_->size();
        place.position = canBePlaced() ? std::optional(window_->framePosition()) : std::nullopt;
    }
    settings_.setWindowPlace(place);
}

} // namespace baander::desktop
