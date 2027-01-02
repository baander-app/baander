#include "baander/client/library/time_in_sight.h"

#include <utility>

namespace baander::client {

TimeInSight::TimeInSight(Loop &loop, std::function<void()> stayed)
    : stayed_(std::move(stayed))
    , timer_(loop, [this] {
        sight_.reset();
        stayed_();
    })
{
}

void TimeInSight::watch(std::optional<int> sight)
{
    if (sight_ == sight) return;
    sight_ = sight;
    left_ = kStaysAfter;
    timer_.stop();
    count();
}

void TimeInSight::setShown(bool shown)
{
    if (isShown_ == shown) return;
    isShown_ = shown;
    if (timer_.isActive()) left_ = timer_.remaining();
    timer_.stop();
    count();
}

void TimeInSight::count()
{
    if (isShown_ && sight_) timer_.start(left_);
}

} // namespace baander::client
