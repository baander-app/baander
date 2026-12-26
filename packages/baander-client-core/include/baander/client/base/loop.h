#pragma once

#include "baander/client/base/time.h"

#include <cstdint>
#include <deque>
#include <functional>
#include <map>
#include <optional>
#include <string>
#include <thread>

namespace baander::client {

/** What the loop needs from the app. */
class LoopHost
{
public:
    virtual ~LoopHost() = default;

    virtual MonotonicTime monotonicNow() = 0;
    virtual WallTime wallNow() = 0;
    /** Bytes fit for keys and nonces. */
    virtual std::string randomBytes(std::size_t count) = 0;
    /**
     * Asks for one call of Loop::run() at this time or soon after it, never from inside this call.
     * A new request replaces the one before; none takes it back.
     */
    virtual void wakeAt(std::optional<MonotonicTime> time) = 0;
};

/**
 * Runs tasks and timers on the one thread the core is used from. Tasks run in the order they were
 * posted, timers in the order they are due, and those due at the same time in the order they were
 * started. A task may run the loop again, as an app does that opens a dialog inside a callback.
 */
class Loop
{
public:
    using Task = std::function<void()>;
    using TimerId = std::uint64_t;

    explicit Loop(LoopHost &host);
    ~Loop();
    Loop(const Loop &) = delete;
    Loop &operator=(const Loop &) = delete;

    MonotonicTime now() const { return host_.monotonicNow(); }
    WallTime wallNow() const { return host_.wallNow(); }
    std::string randomBytes(std::size_t count) const { return host_.randomBytes(count); }
    /** A random version 4 UUID. */
    std::string uuid() const;
    /** A random time from 0 up to this one, so that many clients do not try again at the same moment. */
    milliseconds randomBelow(milliseconds limit) const;

    void post(Task task);
    TimerId startTimer(MonotonicTime due, Task task);
    /** The timer's task does not run after this, not even when it was already due. */
    void stopTimer(TimerId id);

    /**
     * Runs what is due. The app calls it when the host was asked to wake the loop. An app whose thread has more to do
     * says how long a run may take, and the host is asked again for the rest.
     */
    void run(milliseconds longest = milliseconds::max());
    /** Drops what waits and takes nothing more, for an app that ends the core inside one of its tasks. */
    void stop();
    /** The time of the next timer, or now when a task waits. */
    std::optional<MonotonicTime> nextDue() const;

    /** Stops a debug build that is on another thread than the loop's. */
    void checkThread() const;

private:
    void wake();

    LoopHost &host_;
    std::deque<Task> tasks_;
    std::map<std::pair<MonotonicTime, TimerId>, Task> timers_;
    std::map<TimerId, MonotonicTime> dueById_;
    TimerId lastTimer_ = 0;
    bool stopped_ = false;
    std::thread::id thread_ = std::this_thread::get_id();
};

} // namespace baander::client
