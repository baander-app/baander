#include "baander/client/media/display_mode.h"

#include <algorithm>
#include <cmath>
#include <optional>
#include <tuple>

namespace baander::client {

namespace {

/** Of a mode to switch to. The present one may show each frame any number of times. */
constexpr double kLargestMultiple = 8;
/** Two errors closer than this differ by the rounding of the division only. */
constexpr double kRounding = 1e-12;

struct Candidate
{
    const DisplayMode *mode = nullptr;
    double multiple = 0;
    double error = 0;
};

bool isBetter(const Candidate &candidate, const Candidate &other)
{
    if (std::abs(candidate.error - other.error) > kRounding) return candidate.error < other.error;
    if (candidate.mode->isCurrent != other.mode->isCurrent) return candidate.mode->isCurrent;
    return std::tie(candidate.multiple, candidate.mode->id) < std::tie(other.multiple, other.mode->id);
}

} // namespace

const DisplayMode *displayModeFor(const std::vector<DisplayMode> &modes, double frameRate, double tolerance)
{
    if (!std::isfinite(frameRate) || frameRate <= 0) return nullptr;
    const auto current = std::ranges::find(modes, true, &DisplayMode::isCurrent);
    if (current == modes.end()) return nullptr;
    std::optional<Candidate> best;
    for (const DisplayMode &mode : modes) {
        if (mode.width != current->width || mode.height != current->height) continue;
        if (!std::isfinite(mode.refreshRate) || mode.refreshRate <= 0) continue;
        const double nearest = std::max(1.0, std::round(mode.refreshRate / frameRate));
        const double multiple = mode.isCurrent ? nearest : std::min(nearest, kLargestMultiple);
        const double wanted = frameRate * multiple;
        const Candidate candidate{
            .mode = &mode,
            .multiple = multiple,
            .error = std::abs(mode.refreshRate - wanted) / wanted,
        };
        if (candidate.error > tolerance + kRounding) continue;
        if (!best || isBetter(candidate, *best)) best = candidate;
    }
    return best ? best->mode : nullptr;
}

} // namespace baander::client
