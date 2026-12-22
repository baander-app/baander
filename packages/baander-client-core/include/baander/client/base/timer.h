#pragma once

#include "baander/client/base/loop.h"

namespace baander::client {

/** One timer that belongs to an object: it stops with the object and starting it again replaces it. */
class Timer
{
public:
    Timer(Loop &loop, Loop::Task task) : loop_(loop), task_(std::move(task)) {}
    ~Timer() { stop(); }
    Timer(const Timer &) = delete;
    Timer &operator=(const Timer &) = delete;

    /** Runs the task once after the delay; no delay means the next turn of the loop. */
    void start(milliseconds delay);
    /** Runs the task after each interval. Intervals that passed while the loop slept count as one. */
    void repeat(milliseconds interval);
    void stop();
    bool isActive() const { return id_ != 0; }
    /** The time left until the task runs. */
    milliseconds remaining() const;

private:
    void schedule(MonotonicTime due);

    Loop &loop_;
    Loop::Task task_;
    Loop::TimerId id_ = 0;
    MonotonicTime due_{};
    std::optional<milliseconds> interval_;
};

} // namespace baander::client
