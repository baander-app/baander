#pragma once

#include "core/api_client.h"
#include "playback/media_preferences.h"

#include <QList>
#include <QObject>
#include <QString>

#include <functional>

namespace baander::playback {

/**
 * Reads and saves one member's series audio and subtitle choices for the episode being played.
 * A save carries the expected preference version; a 409 reloads the choice once and retries the
 * save with the reloaded version. Reads keep a saved choice such as English SDH even when the
 * episode only has a substitute track, because the server already resolved `effectiveTrackKey`.
 */
class SeriesTrackPreferences : public QObject
{
    Q_OBJECT

public:
    using Done = std::function<void(bool ok, const QString &error)>;

    explicit SeriesTrackPreferences(QObject *parent = nullptr);
    explicit SeriesTrackPreferences(core::ApiClient *api, QObject *parent = nullptr);

    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_; }

    void configure(const QString &videoId, const QString &episodeId);
    QString videoId() const { return videoId_; }
    QString episodeId() const { return episodeId_; }
    bool isSeries() const { return !episodeId_.isEmpty(); }

    AudioSelection audio() const { return audio_; }
    SubtitleSelection subtitle() const { return subtitle_; }

    void load(Done done = {});
    void saveAudio(const QString &trackKey, Done done = {});
    void saveSubtitle(const QString &trackKey, Done done = {});
    void whenIdle(std::function<void()> done);
    bool hasPendingSaves() const { return pendingSaves_ > 0; }

signals:
    void audioChanged();
    void subtitleChanged();
    void saveFailed(const QString &resource, const QString &error);

private:
    void readAudio(Done done);
    void readSubtitle(Done done);
    void attemptSaveAudio(const QString &seriesQuery, const QString &trackKey, bool retried,
                          int generation, Done done);
    void attemptSaveSubtitle(const QString &seriesQuery, const QString &trackKey, bool retried,
                             int generation, Done done);
    void putAudio(const QString &seriesQuery, const QString &trackKey, int expectedVersion,
                  int generation, bool retried, Done done);
    void putSubtitle(const QString &seriesQuery, const QString &trackKey, int expectedVersion,
                     int generation, bool retried, Done done);
    void finishPending(Done done, bool ok, const QString &error);
    void failSave(const QString &resource, Done done, const QString &error);
    QString query() const;

    core::ApiClient *api_ = nullptr;
    QString videoId_;
    QString episodeId_;
    int generation_ = 0;
    int pendingSaves_ = 0;
    QList<std::function<void()>> idleWaiters_;
    AudioSelection audio_;
    SubtitleSelection subtitle_;
};

} // namespace baander::playback
