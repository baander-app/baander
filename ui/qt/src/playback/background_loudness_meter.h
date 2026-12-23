#pragma once

#include "playback/loudness_measure.h"

#include "baander/client/platform/loudness_meter.h"

#include <QObject>
#include <QThread>

#include <memory>

namespace baander::playback {

/** Measures one track after the other on a thread that starts with the first. */
class BackgroundLoudnessMeter final : public QObject, public client::LoudnessMeter
{
public:
    explicit BackgroundLoudnessMeter(std::shared_ptr<LoudnessMeasurer> measurer);
    /** Waits for the measurement that runs, and drops the ones behind it. */
    ~BackgroundLoudnessMeter() override;

    void measure(std::string url, Callback done) override;

private:
    const std::shared_ptr<LoudnessMeasurer> measurer_;
    /** Takes the thread's turns, and goes after the thread has ended. */
    QObject worker_;
    QThread thread_;
};

} // namespace baander::playback
