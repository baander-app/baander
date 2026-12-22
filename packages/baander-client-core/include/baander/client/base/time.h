#pragma once

#include <chrono>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

using std::chrono::milliseconds;
using std::chrono::seconds;

/** Counts from an arbitrary start, never goes back, and counts the time the machine sleeps. */
struct MonotonicClock
{
    using duration = milliseconds;
    using rep = duration::rep;
    using period = duration::period;
    using time_point = std::chrono::time_point<MonotonicClock>;
    static constexpr bool is_steady = true;
};

using MonotonicTime = MonotonicClock::time_point;
using WallTime = std::chrono::sys_time<milliseconds>;

/** An ISO 8601 date and time with `Z` or an offset; without either it is UTC. */
std::optional<WallTime> parseIsoTime(std::string_view text);
/** The date of an HTTP header: `Tue, 22 Dec 2026 21:45:00 GMT`. */
std::optional<WallTime> parseHttpTime(std::string_view text);
/** `2026-12-22T21:45:00.125Z` */
std::string isoTime(WallTime time);

} // namespace baander::client
