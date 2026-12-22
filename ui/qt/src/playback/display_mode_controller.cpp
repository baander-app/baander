#include "playback/display_mode_controller.h"

#include "core/bridge/convert.h"

#include "baander/client/media/display_mode.h"

#include <cmath>

namespace baander::playback {

std::optional<DisplayMode> DisplayModeController::matchMode(const QList<DisplayMode> &modes,
                                                            double targetFps,
                                                            double toleranceRatio)
{
    std::vector<client::DisplayMode> known;
    for (const DisplayMode &mode : modes) {
        known.push_back({
            .id = core::toCore(mode.id),
            .width = mode.widthPx,
            .height = mode.heightPx,
            .refreshRate = mode.refreshHz,
            .isCurrent = mode.isCurrent,
        });
    }
    const bool usable = std::isfinite(toleranceRatio) && toleranceRatio >= 0;
    const client::DisplayMode *match = client::displayModeFor(known, targetFps, usable ? toleranceRatio : client::kRefreshRateTolerance);
    if (match == nullptr) return std::nullopt;
    return modes.at(match - known.data());
}

std::unique_ptr<DisplayModeController> createPlatformDisplayModeController()
{
#if defined(Q_OS_MACOS)
    return std::make_unique<CoreGraphicsDisplayModeController>();
#elif defined(Q_OS_WIN)
    return std::make_unique<Win32DisplayModeController>();
#else
    return std::make_unique<KScreenDisplayModeController>();
#endif
}

} // namespace baander::playback
