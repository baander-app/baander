#include "playback/background_loudness_meter.h"

#include "core/bridge/convert.h"

#include <utility>

namespace baander::playback {

BackgroundLoudnessMeter::BackgroundLoudnessMeter(std::shared_ptr<LoudnessMeasurer> measurer)
    : measurer_(std::move(measurer))
{
    worker_.moveToThread(&thread_);
}

BackgroundLoudnessMeter::~BackgroundLoudnessMeter()
{
    thread_.quit();
    thread_.wait();
}

void BackgroundLoudnessMeter::measure(std::string url, Callback done)
{
    if (!thread_.isRunning()) thread_.start();
    QMetaObject::invokeMethod(&worker_, [this, url = core::toQt(url), done = std::move(done)] {
        const auto loudness = measurer_->measure(url).toCore();
        QMetaObject::invokeMethod(this, [done, loudness] { done(loudness); }, Qt::QueuedConnection);
    }, Qt::QueuedConnection);
}

} // namespace baander::playback
