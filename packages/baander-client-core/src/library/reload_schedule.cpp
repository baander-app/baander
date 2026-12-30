#include "baander/client/library/reload_schedule.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

/** Collects the changes of one operation on the server into one read. */
constexpr milliseconds kCollect{100};
constexpr milliseconds kDistance{500};
constexpr seconds kFirstRetry{1};
constexpr seconds kLongestRetry{30};

bool intersects(const std::vector<std::string> &some, const std::vector<std::string> &others)
{
    return std::ranges::any_of(some, [&](const std::string &name) { return std::ranges::find(others, name) != others.end(); });
}

} // namespace

ReloadSchedule::ReloadSchedule(Loop &loop, LiveUpdates &live, std::function<void()> read)
    : loop_(loop)
    , live_(live)
    , read_(std::move(read))
    , distance_(kDistance)
    , collect_(loop, [this] { read_(); })
    , sample_(loop, [this] { expire(); })
{
    scope_.connect(live_.changed, [this](const std::vector<std::string> &families) {
        if (intersects(families_, families)) expire();
    });
    scope_.connect(live_.stateChanged, [this] { update(); });
}

void ReloadSchedule::follow(std::vector<std::string> families)
{
    families_ = std::move(families);
    update();
}

void ReloadSchedule::sampleEvery(seconds interval)
{
    interval_ = interval;
    sample_.stop();
    update();
}

void ReloadSchedule::setShown(bool shown)
{
    if (std::exchange(shown_, shown) == shown) return;
    if (!shown && interval_ > seconds(0)) expired_ = true;
    update();
}

void ReloadSchedule::setHeld(bool held)
{
    held_ = held;
    update();
}

void ReloadSchedule::setDistance(milliseconds distance)
{
    if (std::exchange(distance_, distance) == distance) return;
    collect_.stop();
    update();
}

void ReloadSchedule::expire()
{
    expired_ = true;
    update();
}

void ReloadSchedule::started(bool again)
{
    if (again) expired_ = false;
    reading_ = true;
    lastStart_ = loop_.now();
    earliest_ = {};
    update();
}

void ReloadSchedule::ended(bool settled, seconds wait)
{
    reading_ = false;
    if (settled) {
        failures_ = 0;
    } else {
        const milliseconds delay = std::min(kLongestRetry, kFirstRetry * (1 << std::min(failures_, 5)));
        earliest_ = loop_.now() + std::max<milliseconds>(delay, wait);
        expired_ = true;
        ++failures_;
    }
    update();
}

void ReloadSchedule::endedWithoutPart()
{
    reading_ = false;
    update();
}

void ReloadSchedule::dropped()
{
    reading_ = false;
    expire();
}

bool ReloadSchedule::mayRead() const
{
    return shown_ && !held_ && !reading_ && (families_.empty() || isLive());
}

void ReloadSchedule::update()
{
    const MonotonicTime next = std::max(earliest_, lastStart_ ? *lastStart_ + distance_ : earliest_);
    if (!mayRead() || !expired_) collect_.stop();
    else if (!collect_.isActive()) collect_.start(std::max(kCollect, std::chrono::ceil<milliseconds>(next - loop_.now())));

    const bool mayAsk = families_.empty() || intersects(families_, live_.state().families);
    if (interval_ <= seconds(0) || !mayRead() || !mayAsk) sample_.stop();
    else if (!sample_.isActive()) sample_.start(interval_);

    if (std::exchange(newerHeld_, isNewerHeld()) != isNewerHeld()) scope_.post(loop_, [this] { newerHeldChanged(); });
}

} // namespace baander::client
