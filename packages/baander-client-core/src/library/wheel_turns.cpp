#include "baander/client/library/wheel_turns.h"

#include <cmath>

namespace baander::client {

namespace {

/** The wheel turns one page after so many points. A touchpad goes on sending for a while, until it rests this long. */
constexpr double kTurn = 40;
constexpr milliseconds kRest{140};
/** One event of a mouse wheel is this much, and comes this long after the one before. A touchpad sends more often. */
constexpr double kNotch = 100;
constexpr milliseconds kNotchApart{30};

int signOf(double value)
{
    return value > 0 ? 1 : value < 0 ? -1 : 0;
}

} // namespace

std::optional<int> WheelTurns::stepOf(double right, double down, milliseconds time, bool rightToLeft)
{
    const double way = std::abs(right) > std::abs(down) ? (rightToLeft ? -right : right) : down;
    const bool hasRested = !last_ || time - *last_ > kRest;
    const bool isNotch = std::abs(way) >= kNotch && (!last_ || time - *last_ > kNotchApart);
    if (hasRested || signOf(way) != signOf(sum_)) {
        sum_ = 0;
        hasTurned_ = false;
    }
    sum_ += way;
    last_ = time;
    if ((hasTurned_ && !isNotch) || std::abs(sum_) < kTurn) return std::nullopt;
    // What is left keeps the direction.
    sum_ = signOf(way);
    hasTurned_ = true;
    return signOf(way);
}

} // namespace baander::client
