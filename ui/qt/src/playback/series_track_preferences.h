#pragma once

#include "core/api_client.h"
#include "playback/media_preferences.h"

#include "baander/client/media/series_track_preferences.h"

#include <QObject>
#include <QPointer>
#include <QString>

#include <functional>
#include <optional>

namespace baander::playback {

/** The client core's SeriesTrackPreferences for the member's present client. */
class SeriesTrackPreferences : public QObject
{
    Q_OBJECT

public:
    using Done = std::function<void(bool ok, const QString &error)>;

    explicit SeriesTrackPreferences(core::ApiClient *api = nullptr, QObject *parent = nullptr);

    /** Another client ends the reads and saves still on their way, without calling back. */
    void setApiClient(core::ApiClient *api);
    void configure(const QString &videoId, const QString &episodeId);

    AudioSelection audio() const;
    SubtitleSelection subtitle() const;

    void load(Done done = {});
    void saveAudio(const QString &trackKey, Done done = {});
    void saveSubtitle(const QString &trackKey, Done done = {});
    void whenIdle(std::function<void()> done);
    bool hasPendingSaves() const { return preferences_ && preferences_->hasPendingSaves(); }

private:
    QPointer<core::ApiClient> api_;
    QString videoId_;
    QString episodeId_;
    /** Gone with its client. */
    std::optional<client::SeriesTrackPreferences> preferences_;
};

} // namespace baander::playback
