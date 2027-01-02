#include "baander/client/library/pointer_way.h"

#include <algorithm>
#include <cmath>
#include <numeric>

namespace baander::client {

namespace {

/** How far a pointer has to go within a second to ask for the controls. A hand that rests stays below. */
constexpr double kWakingWay = 40;
constexpr milliseconds kWayCounts{1000};
/** This near to the upper or the lower edge a pointer is on its way to a bar. */
constexpr double kBarRoom = 96;
/** The share of the width at each side where a pointer finds the button for the turn. */
constexpr double kTurnRoom = 0.125;

} // namespace

std::optional<PageSide> sideNear(const StagePoint &at, const StageSize &area)
{
    if (at.x < area.width * kTurnRoom) return PageSide::Left;
    return at.x > area.width * (1 - kTurnRoom) ? std::optional(PageSide::Right) : std::nullopt;
}

bool PointerWay::move(const StagePoint &at, const StageSize &area, milliseconds time)
{
    // A toolkit also tells of a pointer that stands still while the page changes below it.
    const double length = last_ ? std::hypot(at.x - last_->x, at.y - last_->y) : 0;
    last_ = at;
    if (length == 0) return false;
    std::erase_if(steps_, [time](const Step &step) { return time - step.time >= kWayCounts; });
    steps_.push_back({.time = time, .length = length});
    const bool isNearBar = at.y < kBarRoom || at.y > area.height - kBarRoom;
    const double way = std::accumulate(steps_.begin(), steps_.end(), 0.0, [](double sum, const Step &step) { return sum + step.length; });
    if (!isNearBar && way < kWakingWay) return false;
    steps_.clear();
    return true;
}

void PointerWay::leave()
{
    last_.reset();
    steps_.clear();
}

} // namespace baander::client
