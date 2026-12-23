#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/time.h"
#include "baander/client/base/timer.h"

#include <cstdint>
#include <deque>
#include <functional>
#include <map>
#include <optional>

namespace baander::client {

/**
 * Estimates the server's clock from requests for its time. Of the last samples the one with the
 * shortest round trip counts, because its answer spent the least unknown time on the way.
 */
class PartyClock
{
public:
    /** `request` asks the server for its time and passes the number on; the answer goes to receive(). */
    PartyClock(Loop &loop, std::function<void(std::int64_t number)> request);

    /** Drops earlier samples and asks at once. */
    void start();
    /** Stops asking. The estimate stays; answers still on their way are dropped. */
    void stop();
    bool isRunning() const { return timer_.isActive(); }
    void receive(std::int64_t number, WallTime serverTime);

    /** Nothing before the first sample. */
    std::optional<WallTime> serverNow() const;

private:
    struct Sample
    {
        milliseconds roundTrip{0};
        /** What the server's clock is ahead of the loop's. */
        milliseconds offset{0};
    };

    void ask();
    void askAt(MonotonicTime time);
    bool isSettled() const;

    Loop &loop_;
    std::function<void(std::int64_t)> request_;
    Timer timer_;
    MonotonicTime due_{};
    std::int64_t number_ = 0;
    MonotonicTime lastSentAt_{};
    /** When each unanswered request was sent. */
    std::map<std::int64_t, MonotonicTime> sentAt_;
    std::deque<Sample> samples_;
    /** The samples are from before the computer slept and go when the next one comes. */
    bool outdated_ = false;
};

} // namespace baander::client
