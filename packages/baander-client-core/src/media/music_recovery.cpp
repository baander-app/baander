#include "baander/client/media/music_recovery.h"

#include <algorithm>
#include <cstdint>
#include <utility>

namespace baander::client {

namespace {

constexpr milliseconds kBudget{120'000};
constexpr milliseconds kFirstBackoff{1'000};
constexpr milliseconds kLargestBackoff{15'000};
constexpr milliseconds kProbe{5'000};

} // namespace

MusicRecovery::MusicRecovery(Loop &loop, Probe probe)
    : loop_(loop)
    , probe_(std::move(probe))
    , timer_(loop, [this] {
        if (const auto late = std::exchange(late_, nullptr)) late();
    })
{
}

void MusicRecovery::enter(Phase phase, std::function<void()> then, milliseconds limit, std::function<void()> late)
{
    spend();
    const bool wasWorking = isWorking();
    phase_ = phase;
    late_ = std::move(late);
    setLimit(limit);
    scope_.restart();
    auto next = scope_.callback([then = std::move(then)] {
        if (then) then();
    });
    if (wasWorking != isWorking()) workingChanged();
    next();
}

void MusicRecovery::setLimit(milliseconds limit)
{
    limit_ = limit;
    countedAt_ = loop_.now();
    if (late_) timer_.start(limit);
    else timer_.stop();
}

void MusicRecovery::renewBudget()
{
    budget_ = kBudget;
    backoff_ = kFirstBackoff;
    limit_ = {};
}

/**
 * The loop's clock goes on while the computer sleeps, and a phase that was slept through ends late.
 * So a phase costs its limit at most.
 */
void MusicRecovery::spend()
{
    const MonotonicTime now = loop_.now();
    const milliseconds spent = std::min(now - countedAt_, limit_);
    budget_ -= spent;
    limit_ -= spent;
    countedAt_ = now;
}

void MusicRecovery::interrupted(Cause cause, double position)
{
    if (phase_ == Phase::None) {
        position_ = position;
        renewBudget();
        outage_ = false;
        reloaded_ = false;
    } else if (phase_ != Phase::Loading) {
        return;
    }
    probe(cause);
}

void MusicRecovery::progressed()
{
    if (phase_ != Phase::Loading) return;
    spend();
    setLimit(kStep);
}

void MusicRecovery::cancel()
{
    if (isActive()) enter(Phase::None);
}

bool MusicRecovery::pause()
{
    if (!isActive()) return false;
    if (phase_ != Phase::Stopped) enter(Phase::Paused);
    return true;
}

bool MusicRecovery::resume()
{
    if (!isActive()) return false;
    renewBudget();
    load();
    return true;
}

bool MusicRecovery::moveTo(double position)
{
    if (!isActive()) return false;
    position_ = position;
    if (phase_ == Phase::Loading) load();
    return true;
}

void MusicRecovery::probe(Cause cause)
{
    const auto ask = [this, cause] { probe_(scope_.callback([this, cause](bool answers) { answered(cause, answers); })); };
    enter(Phase::Probing, ask, kProbe, [this, cause] { answered(cause, false); });
}

void MusicRecovery::answered(Cause cause, bool answers)
{
    if (!answers) {
        outage_ = true;
        wait([this, cause] { probe(cause); });
    } else if (outage_) {
        backoff_ = kFirstBackoff;
        load();
    } else if (cause == Cause::Failure) {
        enter(Phase::None, [this] { sourceFailed(position_); });
    } else if (reloaded_) {
        wait([this] { load(); });
    } else {
        load();
    }
}

void MusicRecovery::wait(std::function<void()> next)
{
    spend();
    if (budget_ <= milliseconds(0)) return giveUp();
    // Between half and all of the backoff, so that the players of one server do not all ask at once.
    const auto random = static_cast<std::uint8_t>(loop_.randomBytes(1).front());
    const milliseconds delay = std::min(backoff_ / 2 + backoff_ * random / 510, budget_);
    backoff_ = std::min(backoff_ * 2, kLargestBackoff);
    enter(Phase::Waiting, nullptr, delay, [this, next = std::move(next)] {
        spend();
        if (budget_ <= milliseconds(0)) giveUp();
        else next();
    });
}

void MusicRecovery::load()
{
    outage_ = false;
    reloaded_ = true;
    enter(Phase::Loading, [this] { loadRequested(position_); }, kStep, [this] { probe(Cause::Stall); });
}

void MusicRecovery::giveUp()
{
    enter(Phase::Stopped, [this] { gaveUp(); });
}

} // namespace baander::client
