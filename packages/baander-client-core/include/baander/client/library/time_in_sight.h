#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/timer.h"

#include <functional>
#include <optional>

namespace baander::client {

/** Who looks at a place for so long reads there, also without a turn. */
inline constexpr seconds kStaysAfter{20};

/** Tells once that something has been in sight for `kStaysAfter`. The time while the app shows nothing of it does not count. */
class TimeInSight
{
public:
    TimeInSight(Loop &loop, std::function<void()> stayed);

    /** What is in sight, as a number of its own, or nothing where staying means nothing. Another one begins anew. */
    void watch(std::optional<int> sight);
    void setShown(bool shown);

private:
    void count();

    std::function<void()> stayed_;
    std::optional<int> sight_;
    milliseconds left_{kStaysAfter};
    bool isShown_ = true;
    Timer timer_;
};

} // namespace baander::client
