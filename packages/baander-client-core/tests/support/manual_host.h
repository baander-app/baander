#pragma once

#include "baander/client/base/loop.h"

#include <cstdint>

namespace baander::client::test {

/** A host whose clocks move only when a test says so, and whose random bytes are a counter that shifts with each round. */
class ManualHost final : public LoopHost
{
public:
    MonotonicTime monotonicNow() override { return now_; }
    WallTime wallNow() override { return wall_; }
    std::string randomBytes(std::size_t count) override
    {
        std::string bytes;
        for (; bytes.size() < count; ++random_) bytes += static_cast<char>(random_ + random_ / 256);
        return bytes;
    }
    void wakeAt(std::optional<MonotonicTime> time) override { wake_ = time; }

    std::optional<MonotonicTime> wake() const { return wake_; }
    void setWallTime(WallTime time) { wall_ = time; }

    /** Runs what waits now, without moving the clock. */
    void settle(Loop &loop)
    {
        while (wake_ && *wake_ <= now_) loop.run();
    }

    /** Moves both clocks, stopping at each timer on the way so that it fires at its own time. */
    void advance(Loop &loop, milliseconds duration)
    {
        const MonotonicTime end = now_ + duration;
        settle(loop);
        while (wake_ && *wake_ <= end) {
            moveTo(*wake_);
            settle(loop);
        }
        moveTo(end);
    }

    /** Moves both clocks from timer to timer until this holds. False when it does not within the time. */
    template<class Condition>
    bool advanceUntil(Loop &loop, Condition holds, milliseconds limit)
    {
        const MonotonicTime end = now_ + limit;
        settle(loop);
        while (!holds()) {
            if (!wake_ || *wake_ > end) return false;
            moveTo(*wake_);
            settle(loop);
        }
        return true;
    }

    /** Moves both clocks and runs nothing, for a task that takes this long. */
    void pass(milliseconds duration) { moveTo(now_ + duration); }

    /** Moves both clocks in one step, as a computer that slept does. */
    void jump(Loop &loop, milliseconds duration)
    {
        moveTo(now_ + duration);
        settle(loop);
    }

private:
    void moveTo(MonotonicTime time)
    {
        wall_ += time - now_;
        now_ = time;
    }

    MonotonicTime now_{milliseconds(1'000'000)};
    WallTime wall_{std::chrono::sys_days(std::chrono::year(2026) / 12 / 22) + std::chrono::hours(12)};
    std::optional<MonotonicTime> wake_;
    std::uint32_t random_ = 1;
};

/** A loop on a manual host, as most tests need it. */
struct ManualLoop
{
    ManualHost host;
    Loop loop{host};

    void settle() { host.settle(loop); }
    void advance(milliseconds duration) { host.advance(loop, duration); }
    void jump(milliseconds duration) { host.jump(loop, duration); }
    template<class Condition>
    bool advanceUntil(Condition holds, milliseconds limit = std::chrono::minutes(1))
    {
        return host.advanceUntil(loop, std::move(holds), limit);
    }
};

} // namespace baander::client::test
