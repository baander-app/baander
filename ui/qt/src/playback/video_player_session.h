#pragma once

#include "core/api_client.h"
#include "playback/media_preferences.h"
#include "playback/series_track_preferences.h"
#include "playback/video_playback_engine.h"

#include <QList>
#include <QObject>
#include <QString>
#include <QTimer>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <memory>
#include <optional>

namespace baander::core {
class WatchTogetherReporter;
}

namespace baander::playback {

/**
 * One video player session: reads the episode's playback information, the member's series audio
 * and subtitle choices, intro segments and credit/up-next data, then starts the playback engine
 * with the resolved tracks. It offers Skip Intro (auto-skipping when the member setting is on),
 * runs the Up Next countdown only from known credits, and saves track changes as the series
 * choice of the member who started playback.
 */
class VideoPlayerSession : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString title READ title NOTIFY stateChanged)
    Q_PROPERTY(QString videoId READ videoId NOTIFY stateChanged)
    Q_PROPERTY(QString titleKind READ titleKind NOTIFY stateChanged)
    Q_PROPERTY(QString titleId READ titleId NOTIFY stateChanged)
    Q_PROPERTY(QString episodeId READ episodeId NOTIFY stateChanged)
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QVariantList audioTracks READ audioTracks NOTIFY tracksChanged)
    Q_PROPERTY(QVariantList subtitleTracks READ subtitleTracks NOTIFY tracksChanged)
    Q_PROPERTY(QString selectedAudioKey READ selectedAudioKey NOTIFY tracksChanged)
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
    explicit VideoPlayerSession(QObject *parent = nullptr);
    ~VideoPlayerSession() override;

    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_; }
    void setEngine(VideoPlaybackEngine *engine);
    VideoPlaybackEngine *engine() const { return engine_; }
    SeriesTrackPreferences *preferences() const { return preferences_.get(); }
    void setWatchTogetherReporter(core::WatchTogetherReporter *reporter);
    core::WatchTogetherReporter *watchTogetherReporter() const { return watchTogetherReporter_; }

    void setCountdownDurationMs(int milliseconds);
    int countdownDurationMs() const { return countdownDurationMs_; }

    void open(const VideoPlaybackRequest &request);
    Q_INVOKABLE void openRequest(const QVariantMap &request) { open(VideoPlaybackRequest::fromVariantMap(request)); }

    /**
     * Opens the current title again, which autoplay may have changed since open(), at the last
     * position it played and with the tracks and quality chosen since. False when nothing was opened.
     */
    bool retry();

    /**
     * Follows a disc that jumped within the title already playing, such as from its pop-up menu:
     * seeks and applies the disc's track choice without a new delivery. False when the request
     * names another title or no title plays.
     */
    bool jumpWithinDiscTitle(const VideoPlaybackRequest &request);

    Q_INVOKABLE bool selectAudioTrack(const QString &key);
    /** `remember` keeps the choice for the episodes that follow. */
    Q_INVOKABLE bool selectSubtitleTrack(const QString &key, bool remember = true);
    Q_INVOKABLE bool selectQuality(const QString &key);
    Q_INVOKABLE void skipIntro();
    Q_INVOKABLE void cancelCountdown();
    Q_INVOKABLE void seekRelative(double deltaSeconds);
    Q_INVOKABLE void dismissNotice() { setNotice({}); }
    /** Asks again for playback information that failed to load. */
    Q_INVOKABLE void reloadInformation();
    Q_INVOKABLE void dismissResumeNotice() { setResumedAt(0); }
    Q_INVOKABLE void startOver();
    /** Moves the subtitles or the sound for this title, also when it is retried; positive is later. */
    Q_INVOKABLE void setSubtitleOffset(int milliseconds);
    Q_INVOKABLE void setAudioOffset(int milliseconds);

    QString title() const { return title_; }
    QString videoId() const { return videoId_; }
    QString titleKind() const { return titleKind_; }
    QString titleId() const { return titleId_; }
    QString episodeId() const { return episodeId_; }
    QString state() const { return state_; }
    QVariantList audioTracks() const { return audioTracks_; }
    QVariantList subtitleTracks() const { return subtitleTracks_; }
    QString selectedAudioKey() const { return selectedAudioKey_; }
    QString selectedSubtitleKey() const { return selectedSubtitleKey_; }
    QVariantList qualityChoices() const { return qualityChoices_; }
    QString selectedQualityKey() const { return selectedQualityKey_; }
    QString qualityMessage() const { return qualityMessage_; }
    bool sourceQualityAvailable() const;
    QString deliveryKind() const;
    bool skipIntroVisible() const { return skipIntroVisible_; }
    bool countdownVisible() const { return countdownActive_; }
    int countdownSeconds() const;
    QString nextEpisodeTitle() const { return countdownTitle_; }
    bool autoSkipIntro() const { return autoSkipIntro_; }
    void setAutoSkipIntro(bool enabled);
    bool autoplayNextEpisode() const { return autoplayNextEpisode_; }
    void setAutoplayNextEpisode(bool enabled);
    QString errorMessage() const { return errorMessage_; }
    QString notice() const { return notice_; }
    QString informationState() const { return informationState_; }
    QVariantList chapters() const { return chapters_; }
    QVariantMap timelinePreview() const { return timelinePreview_; }
    double resumedAt() const { return resumedAt_; }
    bool playsLocalFile() const { return !baseRequest_.localFile.isEmpty(); }

    // Read-only diagnostics for callers and tests.
    const AudioSelection &audioSelection() const { return audioSelection_; }
    const SubtitleSelection &subtitleSelection() const { return subtitleSelection_; }
    const QList<IntroSegment> &introSegments() const { return introSegments_; }
    std::optional<double> creditsStartSeconds() const { return creditsStart_; }
    std::optional<EpisodeSuccessor> successor() const { return successor_; }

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
    void connectEngine();
    void openWith(const VideoPlaybackRequest &request, const std::optional<QString> &audioKey,
                  const std::optional<QString> &subtitleKey);
    void launchLoads(int generation);
    void openFile();
    /** Follows what the engine finds in a local file, which takes the place of the server's information. */
    void readFile();
    void loadInformation(std::function<void()> done);
    void setInformation(const VideoPlaybackInformation &information, const QString &state);
    void applyOpeningTracks();
    void setResumedAt(double position);
    void completeLoad(int generation);
    void finalizeOpen();
    void fail(const QString &message);
    void onEnginePosition();
    void onEngineState();
    void updatePlaybackUi();
    void updateIntro(double position, double duration, bool playing);
    void updateCountdown(double position, double duration, bool running);
    void stopCountdown();
    void advanceToNextEpisode();
    void setSkipIntroVisible(bool visible);
    void setNotice(const QString &message);
    void onSubtitleFailed(const QString &message);
    std::optional<AudioTrackOption> openingAudioTrack() const;
    std::optional<SubtitleTrackOption> openingSubtitleTrack() const;
    bool applyAudioTrack(const QString &key);
    bool applySubtitleTrack(const QString &key);
    void rebuildTrackLists();
    void rebuildQualityChoices();
    void syncQualityFromEngine();
    void savePreferenceError(bool ok, const QString &error);
    static QString segmentKey(const IntroSegment &segment);

    core::ApiClient *api_ = nullptr;
    VideoPlaybackEngine *engine_ = nullptr;
    core::WatchTogetherReporter *watchTogetherReporter_ = nullptr;
    std::unique_ptr<SeriesTrackPreferences> preferences_;

    VideoPlaybackRequest baseRequest_;
    QString title_;
    QString videoId_;
    QString titleKind_;
    QString titleId_;
    QString episodeId_;
    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    QString notice_;
    double playedPosition_ = 0;
    double resumedAt_ = 0;
    // The tracks picked in the player, which outlive a retry; "off" for no subtitle.
    std::optional<QString> chosenAudioKey_;
    std::optional<QString> chosenSubtitleKey_;

    VideoPlaybackInformation information_;
    QString informationState_;
    QVariantList chapters_;
    QVariantMap timelinePreview_;
    AudioSelection audioSelection_;
    SubtitleSelection subtitleSelection_;
    QList<AudioTrackOption> audioTracksData_;
    QList<SubtitleTrackOption> subtitleTracksData_;
    QList<QualityChoiceOption> qualityChoicesData_;
    QVariantList audioTracks_;
    QVariantList subtitleTracks_;
    QVariantList qualityChoices_;
    QString selectedAudioKey_;
    QString selectedSubtitleKey_ = QStringLiteral("off");
    QString selectedQualityKey_ = QStringLiteral("auto");
    QString qualityMessage_;
    std::optional<int> subtitleStreamIndex_;

    QList<IntroSegment> introSegments_;
    std::optional<EpisodeSuccessor> successor_;
    std::optional<double> creditsStart_;
    std::optional<int> activeIntroIndex_;
    QString skippedIntroKey_;
    bool skipIntroVisible_ = false;

    bool autoSkipIntro_ = false;
    bool autoSkipIntroExplicit_ = false;
    bool autoplayNextEpisode_ = true;
    bool autoplayNextEpisodeExplicit_ = false;

    bool countdownActive_ = false;
    bool countdownCancelled_ = false;
    int countdownRemainingMs_ = 0;
    int countdownDurationMs_ = 10'000;
    QString countdownTitle_;
    QString nextEpisodeId_;
    QString nextVideoId_;
    double nextStartPosition_ = 0;
    bool advancing_ = false;
    QTimer countdownTimer_;

    int generation_ = 0;
    int pendingLoads_ = 0;
};

} // namespace baander::playback
