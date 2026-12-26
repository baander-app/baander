#include "baander/client/base/loop.h"

#include "baander/client/base/uuid.h"

#include <cstdio>
#include <cstdlib>
#include <utility>

namespace baander::client {

namespace {

/** Tasks that keep posting tasks give the app its turn after this many. */
constexpr int kTasksPerRun = 1000;

} // namespace

Loop::Loop(LoopHost &host) : host_(host) {}

Loop::~Loop()
{
    host_.wakeAt(std::nullopt);
}

void Loop::checkThread() const
{
#ifndef NDEBUG
    if (std::this_thread::get_id() == thread_) return;
    std::fputs("The client core was called from another thread than the one of its loop.\n", stderr);
    std::abort();
#endif
}

std::string Loop::uuid() const
{
    return uuidFromRandom(randomBytes(16));
}

milliseconds Loop::randomBelow(milliseconds limit) const
{
    if (limit <= milliseconds(0)) return milliseconds(0);
    std::uint32_t number = 0;
    for (const char byte : randomBytes(4)) number = number << 8 | static_cast<std::uint8_t>(byte);
    return milliseconds(number % limit.count());
}

void Loop::post(Task task)
{
    checkThread();
    if (stopped_) return;
    tasks_.push_back(std::move(task));
    wake();
}

Loop::TimerId Loop::startTimer(MonotonicTime due, Task task)
{
    checkThread();
    const TimerId id = ++lastTimer_;
    if (stopped_) return id;
    timers_.emplace(std::pair(due, id), std::move(task));
    dueById_.emplace(id, due);
    wake();
    return id;
}

void Loop::stopTimer(TimerId id)
{
    checkThread();
    const auto due = dueById_.find(id);
    if (due == dueById_.end()) return;
    timers_.erase({due->second, id});
    dueById_.erase(due);
    wake();
}

void Loop::stop()
{
    checkThread();
    stopped_ = true;
    dueById_.clear();
    // What a task holds may stop a timer when it goes.
    const auto tasks = std::exchange(tasks_, {});
    const auto timers = std::exchange(timers_, {});
    wake();
}

std::optional<MonotonicTime> Loop::nextDue() const
{
    if (!tasks_.empty()) return now();
    if (timers_.empty()) return std::nullopt;
    return timers_.begin()->first.first;
}

void Loop::wake()
{
    host_.wakeAt(nextDue());
}

void Loop::run(milliseconds longest)
{
    checkThread();
    const MonotonicTime begin = now();
    int left = kTasksPerRun;
    do {
        Task task;
        if (!tasks_.empty()) {
            task = std::move(tasks_.front());
            tasks_.pop_front();
        } else if (!timers_.empty() && timers_.begin()->first.first <= now()) {
            auto timer = timers_.extract(timers_.begin());
            dueById_.erase(timer.key().second);
            task = std::move(timer.mapped());
        } else {
            break;
        }
        // The task may run the app's event loop, as a dialog does, and what waits behind it then needs a wake-up.
        wake();
        task();
    } while (--left > 0 && now() - begin < longest);
    wake();
}

} // namespace baander::client
