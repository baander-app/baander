#pragma once

#include <QDeadlineTimer>
#include <QObject>
#include <QString>
#include <QTimer>

#include <functional>

namespace baander::playback {

/**
 * Brings one interrupted track back to playback. It asks the server whether it answers, waits with
 * jittered exponential backoff while it does not, and has the owner load the track again at the
 * held position, for up to two minutes. Pausing, seeking and playing again act on the held position.
 */
class MusicRecovery : public QObject
{
    Q_OBJECT

public:
    enum class Cause {
        /** The source failed; the server may have refused it for good. */
        Failure,
        /** The source stopped delivering. */
        Stall,
    };

    struct Timing
    {
        int budgetMs = 120'000;
        int firstBackoffMs = 1'000;
        int largestBackoffMs = 15'000;
        /** A load that neither fails nor makes progress within this time counts as a stall. */
        int stepMs = 10'000;
        int probeMs = 5'000;
    };

    /** Asks the server whether it answers and calls back with the result, on this thread. */
    using Probe = std::function<void(std::function<void(bool answers)> done)>;

    explicit MusicRecovery(QObject *parent = nullptr);

    void setProbe(Probe probe) { probe_ = std::move(probe); }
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
    bool isWorking() const;
    double position() const { return position_; }

signals:
    void workingChanged();
    void loadRequested(double position);
    /** The source failed although the server answers, which ends the recovery. */
    void sourceFailed(double position);
    /** The budget ran out. The position is kept for resume(). */
    void gaveUp();

private:
    enum class Phase { None, Probing, Waiting, Loading, Paused, Stopped };

    void enter(Phase phase, int timeoutMs, std::function<void()> next);
    void probe(Cause cause);
    void answered(Cause cause, bool answers);
    void wait(std::function<void()> next);
    void load();
    void giveUp();

    Probe probe_;
    Timing timing_;
    Phase phase_ = Phase::None;
    double position_ = 0;
    QDeadlineTimer deadline_;
    int backoffMs_ = 0;
    /** The server did not answer since the last load, so the source itself may be fine. */
    bool outage_ = false;
    bool reloaded_ = false;
    int step_ = 0;
    QTimer timer_;
    std::function<void()> next_;
};

} // namespace baander::playback
