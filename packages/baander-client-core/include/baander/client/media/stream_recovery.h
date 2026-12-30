#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <functional>

namespace baander::client {

/**
 * Brings one interrupted song, station or video back to playback. It asks the server whether it answers,
 * waits with jittered exponential backoff while it does not, and has the owner load the stream again at
 * the held position, for as long as its patience lasts. Pausing, seeking and playing again act on the held
 * position.
 */
class StreamRecovery
{
public:
    enum class Cause {
        /** The source failed; the server may have refused it for good. */
        Failure,
        /** The source stopped delivering. */
        Stall,
    };

    /** A load that neither fails nor makes progress within this time counts as a stall. */
    static constexpr milliseconds kStep{10'000};
    static constexpr milliseconds kPatience{120'000};

    /** Asks the server whether it answers and calls back with the result, once. */
    using Probe = std::function<void(std::function<void(bool answers)> done)>;

    StreamRecovery(Loop &loop, Probe probe, milliseconds patience = kPatience);

    /**
     * Starts a recovery, or continues the running one after its load failed or stalled. `spent` is what a new one has
     * waited already, which its patience covers too.
     */
    void interrupted(Cause cause, double position, milliseconds spent = {});
    /** The load makes progress but does not play yet. */
    void progressed();
    void cancel();
    /** Keeps the position without loading. False without a recovery. */
    bool pause();
    /** Loads at once with new patience. False without a recovery. */
    bool resume();
    bool moveTo(double position);
    /**
     * The device has another connection. A recovery at work tries again at once, and without one the next
     * failure counts as an outage, because the stream may have been opened over the connection before.
     */
    void networkChanged();

    bool isActive() const { return phase_ != Phase::None; }
    /** The recovery works on its own, unlike one that is paused or has given up. */
    bool isWorking() const { return phase_ == Phase::Probing || phase_ == Phase::Waiting || phase_ == Phase::Loading; }
    double position() const { return position_; }

    Signal<> workingChanged;
    Signal<double> loadRequested;
    /** The source failed although the server answers, which ends the recovery. */
    Signal<double> sourceFailed;
    /** The budget ran out. The position is kept for resume(). */
    Signal<> gaveUp;

private:
    enum class Phase { None, Probing, Waiting, Loading, Paused, Stopped };

    /** Runs `then`, unless a listener ended the phase, and `late` when the phase lasts `limit`. */
    void enter(Phase phase, std::function<void()> then = nullptr, milliseconds limit = {}, std::function<void()> late = nullptr);
    void probe(Cause cause);
    void answered(Cause cause, bool answers);
    void wait(std::function<void()> next);
    void load();
    void giveUp();

    void setLimit(milliseconds limit);
    void renewBudget();
    void spend();

    Loop &loop_;
    Probe probe_;
    const milliseconds patience_;
    Phase phase_ = Phase::None;
    double position_ = 0;
    milliseconds budget_{0};
    milliseconds backoff_{0};
    /** The server did not answer since the last load, so the source itself may be fine. */
    bool outage_ = false;
    bool reloaded_ = false;
    /** The connection has changed since the last recovery. */
    bool networkChanged_ = false;

    std::function<void()> late_;
    /** What the phase may still take from the budget, counted from `countedAt_`. */
    milliseconds limit_{0};
    MonotonicTime countedAt_{};
    Timer timer_;
    /** Ends with each phase. */
    Scope scope_;
};

} // namespace baander::client
