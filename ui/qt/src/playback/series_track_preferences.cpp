#include "playback/series_track_preferences.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <utility>

namespace baander::playback {

namespace {

client::SeriesTrackPreferences::Done doneToCore(SeriesTrackPreferences::Done done)
{
    return [done = std::move(done)](const std::expected<void, client::Failure> &result) {
        if (done) done(result.has_value(), result ? QString() : core::toQt(result.error().message));
    };
}

void answerWithoutClient(const SeriesTrackPreferences::Done &done)
{
    if (done) done(false, QStringLiteral("No authenticated API client is available."));
}

} // namespace

SeriesTrackPreferences::SeriesTrackPreferences(core::ApiClient *api, QObject *parent)
    : QObject(parent)
{
    setApiClient(api);
}

void SeriesTrackPreferences::setApiClient(core::ApiClient *api)
{
    if (api_ == api) return;
    if (api_) disconnect(api_, nullptr, this, nullptr);
    api_ = api;
    preferences_.reset();
    if (api == nullptr) return;
    preferences_.emplace(core::appLoop(), api->coreClient());
    preferences_->watch(core::toCore(videoId_), core::toCore(episodeId_));
    connect(api, &QObject::destroyed, this, [this] { preferences_.reset(); });
}

void SeriesTrackPreferences::configure(const QString &videoId, const QString &episodeId)
{
    videoId_ = videoId;
    episodeId_ = episodeId;
    if (preferences_) preferences_->watch(core::toCore(videoId), core::toCore(episodeId));
}

AudioSelection SeriesTrackPreferences::audio() const
{
    return preferences_ ? selectionToQt(preferences_->audio()) : AudioSelection();
}

SubtitleSelection SeriesTrackPreferences::subtitle() const
{
    return preferences_ ? selectionToQt(preferences_->subtitle()) : SubtitleSelection();
}

void SeriesTrackPreferences::load(Done done)
{
    if (!preferences_) return answerWithoutClient(done);
    preferences_->load(doneToCore(std::move(done)));
}

void SeriesTrackPreferences::saveAudio(const QString &trackKey, Done done)
{
    if (!preferences_) return answerWithoutClient(done);
    preferences_->saveAudio(core::toCore(trackKey), doneToCore(std::move(done)));
}

void SeriesTrackPreferences::saveSubtitle(const QString &trackKey, Done done)
{
    if (!preferences_) return answerWithoutClient(done);
    preferences_->saveSubtitle(core::toCore(trackKey), doneToCore(std::move(done)));
}

void SeriesTrackPreferences::whenIdle(std::function<void()> done)
{
    if (!preferences_) return done();
    preferences_->whenIdle(std::move(done));
}

} // namespace baander::playback
