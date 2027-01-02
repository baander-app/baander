#pragma once

#include "baander/client/base/time.h"

#include <optional>

namespace baander::client {

/** Counts one turn of a page for each notch of a mouse wheel, and for each swipe on a touchpad, however often that reports. */
class WheelTurns
{
public:
    /**
     * The step that an event completes: 1 to the next page, -1 to the one before, or nothing. `right` and `down` are points, and
     * `time` is that of the event on any clock. Sideways it follows the way that the pages go.
     */
    std::optional<int> stepOf(double right, double down, milliseconds time, bool rightToLeft);

private:
    double sum_ = 0;
    std::optional<milliseconds> last_;
    bool hasTurned_ = false;
};

} // namespace baander::client
