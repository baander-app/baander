#include "playback/music_recovery.h"

#include "core/bridge/qt_loop_host.h"

namespace baander::playback {

MusicRecovery::MusicRecovery(QObject *parent)
    : QObject(parent)
    , recovery_(core::appLoop(), [this](std::function<void(bool)> done) { probe_(std::move(done)); })
{
    scope_.connect(recovery_.workingChanged, [this] { emit workingChanged(); });
    scope_.connect(recovery_.loadRequested, [this](double position) { emit loadRequested(position); });
    scope_.connect(recovery_.sourceFailed, [this](double position) { emit sourceFailed(position); });
    scope_.connect(recovery_.gaveUp, [this] { emit gaveUp(); });
}

void MusicRecovery::setTiming(const Timing &timing)
{
    using client::milliseconds;
    recovery_.setTiming({.budget = milliseconds(timing.budgetMs),
                         .firstBackoff = milliseconds(timing.firstBackoffMs),
                         .largestBackoff = milliseconds(timing.largestBackoffMs),
                         .step = milliseconds(timing.stepMs),
                         .probe = milliseconds(timing.probeMs)});
}

} // namespace baander::playback
