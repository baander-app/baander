#include "baander/client/party/party_clock.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kSampleWindow = 8;
constexpr std::size_t kWarmUpSamples = 3;
constexpr std::int64_t kUnansweredRequests = 8;
/** Between requests until the estimate is settled, and after that. */
constexpr seconds kWarmUpInterval{1};
constexpr seconds kSteadyInterval{30};
/** A timer that runs later than this waited for a computer that slept. */
constexpr seconds kSleep{2};

} // namespace

PartyClock::PartyClock(Loop &loop, std::function<void(std::int64_t)> request)
    : loop_(loop)
    , request_(std::move(request))
    , timer_(loop, [this] { ask(); })
{
}

void PartyClock::start()
{
    samples_.clear();
    sentAt_.clear();
    due_ = loop_.now();
    ask();
}

void PartyClock::stop()
{
    timer_.stop();
    sentAt_.clear();
}

void PartyClock::ask()
{
    lastSentAt_ = loop_.now();
    if (lastSentAt_ - due_ > kSleep) {
        // Many systems count the time they slept in whole seconds, which shifts this clock against the server's.
        outdated_ = true;
        sentAt_.clear();
    }
    sentAt_[++number_] = lastSentAt_;
    sentAt_.erase(number_ - kUnansweredRequests);
    // The next request does not wait for this answer, so a lost one does not end the sampling.
    askAt(lastSentAt_ + (isSettled() ? kSteadyInterval : kWarmUpInterval));
    request_(number_);
}

void PartyClock::askAt(MonotonicTime time)
{
    due_ = time;
    timer_.start(std::max(time - loop_.now(), milliseconds(0)));
}

void PartyClock::receive(std::int64_t number, WallTime serverTime)
{
    const auto sent = sentAt_.find(number);
    if (sent == sentAt_.end()) return;
    const MonotonicTime sentAt = sent->second;
    sentAt_.erase(sent);
    if (std::exchange(outdated_, false)) samples_.clear();
    const milliseconds roundTrip = loop_.now() - sentAt;
    const MonotonicTime answered = sentAt + roundTrip / 2;
    samples_.push_back({.roundTrip = roundTrip, .offset = serverTime.time_since_epoch() - answered.time_since_epoch()});
    if (samples_.size() > kSampleWindow) samples_.pop_front();
    if (samples_.size() == kWarmUpSamples) askAt(lastSentAt_ + kSteadyInterval);
}

std::optional<WallTime> PartyClock::serverNow() const
{
    if (samples_.empty()) return std::nullopt;
    return WallTime(loop_.now().time_since_epoch() + std::ranges::min_element(samples_, {}, &Sample::roundTrip)->offset);
}

bool PartyClock::isSettled() const
{
    return !outdated_ && samples_.size() >= kWarmUpSamples;
}

} // namespace baander::client
