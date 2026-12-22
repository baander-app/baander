#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <functional>

namespace baander::client {

/**
 * Brings one interrupted track back to playback. It asks the server whether it answers, waits with
 * jittered exponential backoff while it does not, and has the owner load the track again at the
 * held position, for up to two minutes. Pausing, seeking and playing again act on the held position.
 */
class MusicRecovery
{
public:
    enum class Cause {
        /** The source failed; the server may have refused it for good. */
        Failure,
        /** The source stopped delivering. */
        Stall,
    };

    struct Timing
    {
        milliseconds budget{120'000};
        milliseconds firstBackoff{1'000};
        milliseconds largestBackoff{15'000};
        /** A load that neither fails nor makes progress within this time counts as a stall. */
        milliseconds step{10'000};
        milliseconds probe{5'000};
    };

    /** Asks the server whether it answers and calls back with the result, once. */
    using Probe = std::function<void(std::function<void(bool answers)> done)>;

    MusicRecovery(Loop &loop, Probe probe);

    void setTiming(const Timing &timing) { timing_ = timing; }

    /** Starts a recovery, or continues the running one after its load failed or stalled. */
    void interrupted(Cause cause, double position);
    /** The load makes progress but does not play yet. */
    void progressed();
    void cancel();
    /** Keeps the position without loading. False without a recovery. */
    bool pause();
    /** Loads at once with a new two-minute budget. False without a recovery. */
    bool resume();
    bool moveTo(double position);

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
    Timing timing_;
    Phase phase_ = Phase::None;
    double position_ = 0;
    milliseconds budget_{0};
    milliseconds backoff_{0};
    /** The server did not answer since the last load, so the source itself may be fine. */
    bool outage_ = false;
    bool reloaded_ = false;

    std::function<void()> late_;
    /** What the phase may still take from the budget, counted from `countedAt_`. */
    milliseconds limit_{0};
    MonotonicTime countedAt_{};
    Timer timer_;
    /** Ends with each phase. */
    Scope scope_;
};

} // namespace baander::client
