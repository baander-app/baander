#include "baander/client/base/timer.h"

#include <algorithm>
#include <utility>

namespace baander::client {

void Timer::start(milliseconds delay)
{
    interval_.reset();
    schedule(loop_.now() + delay);
}

void Timer::repeat(milliseconds interval)
{
    interval_ = interval;
    schedule(loop_.now() + interval);
}

void Timer::stop()
{
    if (id_ != 0) loop_.stopTimer(std::exchange(id_, 0));
}

milliseconds Timer::remaining() const
{
    return isActive() ? std::max(due_ - loop_.now(), milliseconds(0)) : milliseconds(0);
}

void Timer::schedule(MonotonicTime due)
{
    stop();
    due_ = due;
    id_ = loop_.startTimer(due, [this] {
        id_ = 0;
        if (interval_) {
            const MonotonicTime next = due_ + *interval_;
            schedule(next > loop_.now() ? next : loop_.now() + *interval_);
        }
        // The task may delete the timer.
        const Loop::Task task = task_;
        task();
    });
}

} // namespace baander::client
