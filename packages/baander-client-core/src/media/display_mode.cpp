#include "baander/client/media/display_mode.h"

#include <algorithm>
#include <cmath>
#include <optional>
#include <tuple>

namespace baander::client {

namespace {

constexpr double kLargestMultiple = 8;
/** Two errors closer than this differ by the rounding of the division only. */
constexpr double kRounding = 1e-12;

struct Candidate
{
    const DisplayMode *mode = nullptr;
    double multiple = 0;
    double error = 0;
    bool sameResolution = false;
};

bool isBetter(const Candidate &candidate, const Candidate &other)
{
    if (candidate.sameResolution != other.sameResolution) return candidate.sameResolution;
    if (std::abs(candidate.error - other.error) > kRounding) return candidate.error < other.error;
    return std::tie(candidate.multiple, candidate.mode->id) < std::tie(other.multiple, other.mode->id);
}

} // namespace

const DisplayMode *displayModeFor(const std::vector<DisplayMode> &modes, double frameRate, double tolerance)
{
    if (!std::isfinite(frameRate) || frameRate <= 0) return nullptr;
    const auto current = std::ranges::find(modes, true, &DisplayMode::isCurrent);
    std::optional<Candidate> best;
    for (const DisplayMode &mode : modes) {
        if (!std::isfinite(mode.refreshRate) || mode.refreshRate <= 0) continue;
        const double multiple = std::clamp(std::round(mode.refreshRate / frameRate), 1.0, kLargestMultiple);
        const double wanted = frameRate * multiple;
        const Candidate candidate{
            .mode = &mode,
            .multiple = multiple,
            .error = std::abs(mode.refreshRate - wanted) / wanted,
            .sameResolution = current != modes.end() && mode.width == current->width && mode.height == current->height,
        };
        if (candidate.error > tolerance + kRounding) continue;
        if (!best || isBetter(candidate, *best)) best = candidate;
    }
    return best ? best->mode : nullptr;
}

} // namespace baander::client
