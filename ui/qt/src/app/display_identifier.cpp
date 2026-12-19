#include "app/display_identifier.h"

#include <QList>
#include <QRect>
#include <QScreen>

#ifdef Q_OS_MACOS
#include <CoreGraphics/CoreGraphics.h>
#include <cmath>
#endif

namespace baander::app {

QString displayIdForScreen(const QScreen *screen)
{
    if (screen == nullptr) return {};
#ifdef Q_OS_MACOS
    uint32_t count = 0;
    if (CGGetOnlineDisplayList(0, nullptr, &count) == kCGErrorSuccess && count > 0) {
        QList<CGDirectDisplayID> displays(static_cast<qsizetype>(count));
        uint32_t actual = 0;
        if (CGGetOnlineDisplayList(count, displays.data(), &actual) == kCGErrorSuccess) {
            const QRect target = screen->geometry();
            const qreal dpr = screen->devicePixelRatio();
            for (uint32_t i = 0; i < actual; ++i) {
                const CGDirectDisplayID id = displays.at(static_cast<qsizetype>(i));
                const CGRect bounds = CGDisplayBounds(id);
                const QRect boundsRect(qRound(bounds.origin.x), qRound(bounds.origin.y),
                                       qRound(bounds.size.width), qRound(bounds.size.height));
                if (boundsRect == target) return QStringLiteral("cg:%1").arg(id);
                const qreal pixelWidth = CGDisplayPixelsWide(id);
                const qreal pixelHeight = CGDisplayPixelsHigh(id);
                if (std::abs(pixelWidth - target.width() * dpr) <= 1.0
                    && std::abs(pixelHeight - target.height() * dpr) <= 1.0
                    && boundsRect.topLeft() == target.topLeft()) {
                    return QStringLiteral("cg:%1").arg(id);
                }
            }
            for (uint32_t i = 0; i < actual; ++i) {
                const CGDirectDisplayID id = displays.at(static_cast<qsizetype>(i));
                const CGRect bounds = CGDisplayBounds(id);
                const QRect boundsRect(qRound(bounds.origin.x), qRound(bounds.origin.y),
                                       qRound(bounds.size.width), qRound(bounds.size.height));
                if (boundsRect.size() == target.size()) return QStringLiteral("cg:%1").arg(id);
            }
        }
    }
    return QStringLiteral("cg:%1").arg(CGMainDisplayID());
#else
    return screen->name();
#endif
}

} // namespace baander::app
