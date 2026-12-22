#pragma once

#include <string>
#include <vector>

namespace baander::client {

struct DisplayMode
{
    std::string id;
    int width = 0;
    int height = 0;
    double refreshRate = 0;
    bool isCurrent = false;
};

/** 24000/1001 and 24 frames per second are 0.1 % apart, so half of that tells them apart. */
inline constexpr double kRefreshRateTolerance = 0.0005;

/**
 * The mode that shows every frame of a video equally long: its refresh rate is the frame rate or a
 * whole multiple of it, within the tolerance as a fraction. A mode of the present resolution comes
 * before any other, then the closest rate, then the smallest multiple, then the lowest id. Null when
 * no mode fits.
 */
const DisplayMode *displayModeFor(const std::vector<DisplayMode> &modes, double frameRate,
                                  double tolerance = kRefreshRateTolerance);

} // namespace baander::client
