#include "playback/display_mode_controller.h"

#include <algorithm>
#include <cmath>
#include <limits>

namespace baander::playback {

namespace {
constexpr int kMaxIntegerMultiple = 8;
}

std::optional<DisplayMode> DisplayModeController::matchMode(const QList<DisplayMode> &modes,
                                                            double targetFps,
                                                            double toleranceRatio)
{
    if (!std::isfinite(targetFps) || targetFps <= 0) return std::nullopt;
    const double tolerance = std::isfinite(toleranceRatio) && toleranceRatio >= 0
        ? toleranceRatio : kMaxRelativeDifference;

    const DisplayMode *current = nullptr;
    for (const DisplayMode &mode : modes) {
        if (mode.isCurrent) {
            current = &mode;
            break;
        }
    }
    const bool haveCurrentResolution = current != nullptr && current->widthPx > 0 && current->heightPx > 0;

    struct Candidate {
        const DisplayMode *mode = nullptr;
        int multiple = 0;
        double error = 0;
        bool exactResolution = false;
    };
    const auto betterCandidate = [](const Candidate &candidate, const Candidate &existing) {
        if (candidate.error < existing.error - 1e-12) return true;
        if (std::abs(candidate.error - existing.error) > 1e-12) return false;
        if (candidate.multiple != existing.multiple) {
            return candidate.multiple == 1
                || (existing.multiple != 1 && candidate.multiple < existing.multiple);
        }
        if (candidate.exactResolution != existing.exactResolution) {
            return candidate.exactResolution;
        }
        return candidate.mode->id < existing.mode->id;
    };

    std::optional<Candidate> bestAny;
    std::optional<Candidate> bestExact;
    for (const DisplayMode &mode : modes) {
        if (!std::isfinite(mode.refreshHz) || mode.refreshHz <= 0) continue;
        const bool exactResolution = haveCurrentResolution
            && mode.widthPx == current->widthPx && mode.heightPx == current->heightPx;

        int bestMultiple = 0;
        double bestError = std::numeric_limits<double>::max();
        for (int multiple = 1; multiple <= kMaxIntegerMultiple; ++multiple) {
            const double expected = targetFps * multiple;
            const double error = std::abs(mode.refreshHz - expected) / expected;
            if (error > tolerance + 1e-12) continue;
            if (error < bestError - 1e-12
                || (std::abs(error - bestError) <= 1e-12 && multiple < bestMultiple)) {
                bestMultiple = multiple;
                bestError = error;
            }
        }
        if (bestMultiple == 0) continue;
        const Candidate candidate{&mode, bestMultiple, bestError, exactResolution};
        if (!bestAny || betterCandidate(candidate, *bestAny)) bestAny = candidate;
        if (exactResolution && (!bestExact || betterCandidate(candidate, *bestExact))) {
            bestExact = candidate;
        }
    }
    const std::optional<Candidate> best = bestExact ? bestExact : bestAny;
    if (!best) return std::nullopt;
    return *best->mode;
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
