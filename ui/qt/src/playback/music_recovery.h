#pragma once

#include "baander/client/media/music_recovery.h"

#include <QObject>

#include <functional>

namespace baander::playback {

/** The client core's MusicRecovery on the app's loop. */
class MusicRecovery : public QObject
{
    Q_OBJECT

public:
    using Cause = client::MusicRecovery::Cause;
    using Probe = client::MusicRecovery::Probe;

    struct Timing
    {
        int budgetMs = 120'000;
        int firstBackoffMs = 1'000;
        int largestBackoffMs = 15'000;
        int stepMs = 10'000;
        int probeMs = 5'000;
    };

    explicit MusicRecovery(QObject *parent = nullptr);

    void setProbe(Probe probe) { probe_ = std::move(probe); }
    void setTiming(const Timing &timing);

    void interrupted(Cause cause, double position) { recovery_.interrupted(cause, position); }
    void progressed() { recovery_.progressed(); }
    void cancel() { recovery_.cancel(); }
    bool pause() { return recovery_.pause(); }
    bool resume() { return recovery_.resume(); }
    bool moveTo(double position) { return recovery_.moveTo(position); }

    bool isActive() const { return recovery_.isActive(); }
    bool isWorking() const { return recovery_.isWorking(); }
    double position() const { return recovery_.position(); }

signals:
    void workingChanged();
    void loadRequested(double position);
    void sourceFailed(double position);
    void gaveUp();

private:
    Probe probe_;
    client::MusicRecovery recovery_;
    client::Scope scope_;
};

} // namespace baander::playback
