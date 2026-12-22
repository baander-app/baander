#include "playback/music_recovery.h"

#include <QPointer>
#include <QRandomGenerator>

#include <algorithm>

namespace baander::playback {

MusicRecovery::MusicRecovery(QObject *parent)
    : QObject(parent)
{
    timer_.setSingleShot(true);
    connect(&timer_, &QTimer::timeout, this, [this] {
        if (const auto next = std::exchange(next_, nullptr)) next();
    });
}

bool MusicRecovery::isWorking() const
{
    return phase_ == Phase::Probing || phase_ == Phase::Waiting || phase_ == Phase::Loading;
}

void MusicRecovery::enter(Phase phase, int timeoutMs, std::function<void()> next)
{
    const bool wasWorking = isWorking();
    phase_ = phase;
    ++step_;
    next_ = std::move(next);
    if (timeoutMs >= 0) timer_.start(timeoutMs);
    else timer_.stop();
    if (wasWorking != isWorking()) emit workingChanged();
}

void MusicRecovery::interrupted(Cause cause, double position)
{
    if (phase_ == Phase::None) {
        position_ = position;
        deadline_ = QDeadlineTimer(timing_.budgetMs);
        backoffMs_ = timing_.firstBackoffMs;
        outage_ = false;
        reloaded_ = false;
    } else if (phase_ != Phase::Loading) {
        return;
    }
    probe(cause);
}

void MusicRecovery::progressed()
{
    if (phase_ == Phase::Loading) timer_.start(timing_.stepMs);
}

void MusicRecovery::cancel()
{
    if (isActive()) enter(Phase::None, -1, nullptr);
}

bool MusicRecovery::pause()
{
    if (!isActive()) return false;
    if (phase_ != Phase::Stopped) enter(Phase::Paused, -1, nullptr);
    return true;
}

bool MusicRecovery::resume()
{
    if (!isActive()) return false;
    deadline_ = QDeadlineTimer(timing_.budgetMs);
    backoffMs_ = timing_.firstBackoffMs;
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
    enter(Phase::Probing, timing_.probeMs, [this, cause] { answered(cause, false); });
    probe_([self = QPointer(this), cause, step = step_](bool answers) {
        if (self && self->step_ == step) self->answered(cause, answers);
    });
}

void MusicRecovery::answered(Cause cause, bool answers)
{
    if (!answers) {
        outage_ = true;
        wait([this, cause] { probe(cause); });
        return;
    }
    if (outage_) {
        backoffMs_ = timing_.firstBackoffMs;
        load();
    } else if (cause == Cause::Failure) {
        cancel();
        emit sourceFailed(position_);
    } else if (reloaded_) {
        wait([this] { load(); });
    } else {
        load();
    }
}

void MusicRecovery::wait(std::function<void()> next)
{
    const int remaining = static_cast<int>(deadline_.remainingTime());
    if (remaining <= 0) {
        giveUp();
        return;
    }
    const double jitter = 0.5 + QRandomGenerator::global()->generateDouble() / 2;
    const int delay = std::min(static_cast<int>(backoffMs_ * jitter), remaining);
    backoffMs_ = std::min(backoffMs_ * 2, timing_.largestBackoffMs);
    enter(Phase::Waiting, delay, [this, next = std::move(next)] {
        if (deadline_.hasExpired()) giveUp();
        else next();
    });
}

void MusicRecovery::load()
{
    enter(Phase::Loading, timing_.stepMs, [this] { probe(Cause::Stall); });
    outage_ = false;
    reloaded_ = true;
    emit loadRequested(position_);
}

void MusicRecovery::giveUp()
{
    enter(Phase::Stopped, -1, nullptr);
    emit gaveUp();
}

} // namespace baander::playback
