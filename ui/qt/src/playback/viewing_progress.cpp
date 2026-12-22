#include "playback/viewing_progress.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <utility>

namespace baander::playback {

ViewingProgressReporter::ViewingProgressReporter(QObject *parent)
    : QObject(parent)
    , progress_(core::appLoop(), [this](const client::ProgressReport &report, std::function<void(bool taken)> done) { send(report, std::move(done)); })
{
    scope_.connect(progress_.reported, [this](const client::ProgressReport &report) { emit reportQueued(core::objectToQt(report.body)); });
}

void ViewingProgressReporter::configure(const QString &videoId, const QString &titleKind,
                                        const QString &titleId, const QString &sourceGeneration,
                                        core::ApiClient *api)
{
    api_ = api;
    progress_.watch({
        .videoId = core::toCore(videoId),
        .titleKind = core::toCore(titleKind),
        .titleId = core::toCore(titleId),
        .sourceGeneration = core::toCore(sourceGeneration),
    });
}

QString ViewingProgressReporter::progressPath(const QString &videoId)
{
    return core::toQt(client::progressRequest({.videoId = core::toCore(videoId), .body = {}}).path);
}

client::WallTime ViewingProgressReporter::now() const
{
    return clock_ ? client::WallTime(client::milliseconds(clock_().toMSecsSinceEpoch())) : core::appLoop().wallNow();
}

void ViewingProgressReporter::send(const client::ProgressReport &report, std::function<void(bool taken)> done)
{
    if (sender_) {
        sender_(core::toQt(report.videoId), core::objectToQt(report.body), [done = std::move(done)](bool ok, const QString &) { done(ok); });
    } else if (api_ != nullptr) {
        api_->coreClient().send(client::progressRequest(report), [done = std::move(done)](const client::ApiAnswer &answer) { done(answer.ok()); });
    } else {
        done(false);
    }
}

} // namespace baander::playback
