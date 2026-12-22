#pragma once

#include "baander/client/base/loop.h"

#include <cstdint>

namespace baander::client::test {

/** A host whose clocks move only when a test says so, and whose random bytes are a counter. */
class ManualHost final : public LoopHost
{
public:
    MonotonicTime monotonicNow() override { return now_; }
    WallTime wallNow() override { return wall_; }
    std::string randomBytes(std::size_t count) override
    {
        std::string bytes;
        while (bytes.size() < count) bytes += static_cast<char>(++random_);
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
    std::uint8_t random_ = 0;
};

/** A loop on a manual host, as most tests need it. */
struct ManualLoop
{
    ManualHost host;
    Loop loop{host};

    void settle() { host.settle(loop); }
    void advance(milliseconds duration) { host.advance(loop, duration); }
    void jump(milliseconds duration) { host.jump(loop, duration); }
};

} // namespace baander::client::test
