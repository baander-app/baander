#pragma once

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "playback/video_playback_engine.h"

#include "baander/client/base/scope.h"
#include "baander/client/playback/video_session.h"

#include <QObject>
#include <QString>
#include <QVariantList>
#include <QVariantMap>

namespace baander::core {
class WatchTogetherReporter;
}

namespace baander::playback {

/** The client core's VideoSession on the playback engine, for QML and the app. */
class VideoPlayerSession : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString title READ title NOTIFY stateChanged)
    Q_PROPERTY(QString videoId READ videoId NOTIFY stateChanged)
    Q_PROPERTY(QString titleKind READ titleKind NOTIFY stateChanged)
    Q_PROPERTY(QString titleId READ titleId NOTIFY stateChanged)
    Q_PROPERTY(QString episodeId READ episodeId NOTIFY stateChanged)
    /** idle, loading, ready or error. */
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QVariantList audioTracks READ audioTracks NOTIFY tracksChanged)
    Q_PROPERTY(QVariantList subtitleTracks READ subtitleTracks NOTIFY tracksChanged)
    Q_PROPERTY(QString selectedAudioKey READ selectedAudioKey NOTIFY tracksChanged)
    /** `off` for no subtitles. */
    Q_PROPERTY(QString selectedSubtitleKey READ selectedSubtitleKey NOTIFY tracksChanged)
    Q_PROPERTY(QVariantList qualityChoices READ qualityChoices NOTIFY qualityChanged)
    Q_PROPERTY(QString selectedQualityKey READ selectedQualityKey NOTIFY qualityChanged)
    Q_PROPERTY(QString qualityMessage READ qualityMessage NOTIFY qualityChanged)
    Q_PROPERTY(bool sourceQualityAvailable READ sourceQualityAvailable NOTIFY qualityChanged)
    Q_PROPERTY(QString deliveryKind READ deliveryKind NOTIFY qualityChanged)
    Q_PROPERTY(bool skipIntroVisible READ skipIntroVisible NOTIFY skipIntroChanged)
    Q_PROPERTY(bool countdownVisible READ countdownVisible NOTIFY countdownChanged)
    Q_PROPERTY(int countdownSeconds READ countdownSeconds NOTIFY countdownChanged)
    Q_PROPERTY(QString nextEpisodeTitle READ nextEpisodeTitle NOTIFY countdownChanged)
    Q_PROPERTY(bool autoSkipIntro READ autoSkipIntro WRITE setAutoSkipIntro NOTIFY settingsChanged)
    Q_PROPERTY(bool autoplayNextEpisode READ autoplayNextEpisode WRITE setAutoplayNextEpisode NOTIFY settingsChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)
    /** What is known of the title's tracks, chapters and preview: loading, ready or failed. */
    Q_PROPERTY(QString informationState READ informationState NOTIFY informationChanged)
    /** The chapters in title time, as maps of `start`, `end` and `title`. */
    Q_PROPERTY(QVariantList chapters READ chapters NOTIFY informationChanged)
    /** The sheet of frames for the timeline: `path`, `interval`, `width`, `height`, `columns` and
     *  `count`; empty when the server has none. */
    Q_PROPERTY(QVariantMap timelinePreview READ timelinePreview NOTIFY informationChanged)
    /** Where the title was picked up, until the viewer dismisses it or starts over; 0 for the beginning. */
    Q_PROPERTY(double resumedAt READ resumedAt NOTIFY resumedAtChanged)
    /** Whether the title is a file on this device: its tracks and chapters come from the file itself. */
    Q_PROPERTY(bool playsLocalFile READ playsLocalFile NOTIFY stateChanged)
    /** A problem that leaves playback running, such as a subtitle that could not be shown. */
    Q_PROPERTY(QString notice READ notice NOTIFY noticeChanged)

public:
    client::VideoSession &coreSession() { return session_; }
    /** The engine outlives the session. */
    explicit VideoPlayerSession(VideoPlaybackEngine *engine, QObject *parent = nullptr);

    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_; }
    void setWatchTogetherReporter(core::WatchTogetherReporter *reporter);
    void setCountdownDurationMs(int milliseconds) { session_.setCountdownDuration(client::milliseconds(milliseconds)); }

    void open(const VideoPlaybackRequest &request);
    Q_INVOKABLE void openRequest(const QVariantMap &request) { open(VideoPlaybackRequest::fromVariantMap(request)); }
    /** False when nothing was opened. */
    bool retry();
    /** False when the request names another title or no title plays. */
    bool jumpWithinDiscTitle(const VideoPlaybackRequest &request);

    Q_INVOKABLE bool selectAudioTrack(const QString &key);
    /** `remember` keeps the choice for the episodes that follow. */
    Q_INVOKABLE bool selectSubtitleTrack(const QString &key, bool remember = true);
    Q_INVOKABLE bool selectQuality(const QString &key);
    Q_INVOKABLE void skipIntro();
    Q_INVOKABLE void cancelCountdown() { session_.cancelCountdown(); }
    Q_INVOKABLE void seekRelative(double deltaSeconds) { engine_->seekRelative(deltaSeconds); }
    Q_INVOKABLE void dismissNotice() { session_.dismissNotice(); }
    /** Asks again for playback information that failed to load. */
    Q_INVOKABLE void reloadInformation() { session_.reloadInformation(); }
    Q_INVOKABLE void dismissResumeNotice() { session_.dismissResume(); }
    Q_INVOKABLE void startOver();
    /** Moves the subtitles or the sound for this title, also when it is retried; positive is later. */
    Q_INVOKABLE void setSubtitleOffset(int milliseconds) { session_.setSubtitleOffset(milliseconds); }
    Q_INVOKABLE void setAudioOffset(int milliseconds) { session_.setAudioOffset(milliseconds); }

    QString title() const { return core::toQt(session_.request().title); }
    QString videoId() const { return core::toQt(session_.request().videoId); }
    QString titleKind() const { return core::toQt(session_.request().titleKind); }
    QString titleId() const { return core::toQt(session_.request().titleId); }
    QString episodeId() const { return core::toQt(session_.episodeId()); }
    QString state() const;
    QVariantList audioTracks() const;
    QVariantList subtitleTracks() const;
    QString selectedAudioKey() const { return core::toQt(session_.audioKey()); }
    QString selectedSubtitleKey() const;
    QVariantList qualityChoices() const;
    QString selectedQualityKey() const { return core::toQt(session_.quality()); }
    QString qualityMessage() const { return core::toQt(session_.qualityMessage()); }
    bool sourceQualityAvailable() const { return engine_->sourceQualityAvailable(); }
    QString deliveryKind() const { return engine_->deliveryKind(); }
    bool skipIntroVisible() const { return session_.canSkipIntro(); }
    bool countdownVisible() const { return session_.nextEpisode().has_value(); }
    int countdownSeconds() const;
    QString nextEpisodeTitle() const;
    bool autoSkipIntro() const { return session_.skipsIntros(); }
    void setAutoSkipIntro(bool enabled) { session_.setSkipsIntros(enabled); }
    bool autoplayNextEpisode() const { return session_.playsNextEpisode(); }
    void setAutoplayNextEpisode(bool enabled) { session_.setPlaysNextEpisode(enabled); }
    QString errorMessage() const { return core::toQt(session_.errorMessage()); }
    QString notice() const { return core::toQt(session_.notice()); }
    QString informationState() const;
    QVariantList chapters() const;
    QVariantMap timelinePreview() const;
    double resumedAt() const { return session_.resumedAt(); }
    bool playsLocalFile() const { return !session_.request().localFile.empty(); }

signals:
    void stateChanged();
    void tracksChanged();
    void qualityChanged();
    void skipIntroChanged();
    void countdownChanged();
    void settingsChanged();
    void errorMessageChanged();
    void noticeChanged();
    void informationChanged();
    void resumedAtChanged();
    void nextEpisodeStarted(const QString &episodeId, const QString &videoId, const QString &title);

private:
    void sessionChanged(const client::VideoSessionChange &change);

    VideoPlaybackEngine *engine_;
    core::ApiClient *api_ = nullptr;
    QMetaObject::Connection apiDestroyed_;
    client::VideoSession session_;
    client::Scope scope_;
};

} // namespace baander::playback
