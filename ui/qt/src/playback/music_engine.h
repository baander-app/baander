#pragma once

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/playback_authority.h"
#include "core/playback_queue.h"
#include "playback/audio_analysis.h"
#include "playback/audio_outputs.h"
#include "playback/audio_settings.h"
#include "playback/encoded_track_streams.h"
#include "playback/equalizer_chain.h"
#include "playback/loudness_measure.h"
#include "playback/media_backend.h"
#include "playback/music_preferences.h"
#include "playback/music_queue_store.h"
#include "playback/music_recovery.h"
#include "playback/player_preferences_sync.h"
#include "playback/queue_navigation.h"

#include <QDateTime>
#include <QElapsedTimer>
#include <QHash>
#include <QMap>
#include <QObject>
#include <QPointer>
#include <QSet>
#include <QString>
#include <QStringList>
#include <QThread>
#include <QTimer>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <memory>
#include <optional>

namespace baander::playback {

class LoudnessWorker;

/**
 * The box's music playback engine: mirrors the member's PlaybackQueue into mpv's playlist
 * with gapless prefetch, applies the member's custom DSP chain (EQ and preamp, compressor,
 * stereo width, crossfeed, loudness contour, master gain and loudness normalisation) in the
 * saved order through lavfi, measures upcoming tracks with Bånder Audio Core on a worker
 * thread and caches the result on the box, runs a second handle for crossfades, and switches
 * the output to the exclusive bit-perfect path whenever every processing stage and crossfade
 * are off and the output format matches the source. Every track that starts is recorded once in
 * the member's play history.
 *
 * With local playback, which the desktop uses, the engine also owns volume, mute, shuffle and
 * repeat as saved preferences, keeps the queue on the device, reconnects an interrupted track and
 * plays on the output chosen in `audioOutputs`.
 */
class MusicEngine : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY stateChanged)
    Q_PROPERTY(double position READ position NOTIFY positionChanged)
    Q_PROPERTY(double duration READ duration NOTIFY durationChanged)
    Q_PROPERTY(bool paused READ paused NOTIFY pausedChanged)
    Q_PROPERTY(double volume READ volume WRITE setVolume NOTIFY volumeChanged)
    Q_PROPERTY(bool muted READ muted WRITE setMuted NOTIFY playbackModesChanged)
    Q_PROPERTY(bool shuffle READ shuffle NOTIFY playbackModesChanged)
    /** `off`, `all` or `one`. */
    Q_PROPERTY(QString repeat READ repeat NOTIFY playbackModesChanged)
    /** The current track was interrupted and is being connected again. */
    Q_PROPERTY(bool recovering READ recovering NOTIFY recoveringChanged)
    Q_PROPERTY(int currentIndex READ currentIndex NOTIFY currentTrackChanged)
    Q_PROPERTY(QVariantMap currentTrack READ currentTrack NOTIFY currentTrackChanged)
    Q_PROPERTY(QString outputMode READ outputMode NOTIFY outputModeChanged)
    Q_PROPERTY(bool bitPerfect READ bitPerfect NOTIFY outputModeChanged)
    Q_PROPERTY(QString filterGraph READ filterGraph NOTIFY audioProcessingChanged)
    Q_PROPERTY(double normalizationGainDb READ normalizationGainDb NOTIFY normalizationGainChanged)
    Q_PROPERTY(QStringList unavailableSettings READ unavailableSettings NOTIFY preferencesChanged)
    Q_PROPERTY(bool crossfadeActive READ crossfadeActive NOTIFY crossfadeActiveChanged)
    Q_PROPERTY(double crossfadeProgress READ crossfadeProgress NOTIFY crossfadeProgressChanged)
    Q_PROPERTY(bool radioActive READ isRadioActive NOTIFY currentTrackChanged)
    Q_PROPERTY(QString radioStationId READ radioStationId NOTIFY currentTrackChanged)
    /** The current track's integrated loudness by Bånder Audio Core; undefined until it is measured. */
    Q_PROPERTY(QVariant trackLoudnessLufs READ trackLoudnessLufs NOTIFY normalizationGainChanged)
    Q_PROPERTY(baander::playback::AudioSettings *audioSettings READ audioSettings CONSTANT)
    Q_PROPERTY(baander::playback::AudioAnalysis *audioAnalysis READ audioAnalysis CONSTANT)
    Q_PROPERTY(baander::playback::AudioOutputs *audioOutputs READ audioOutputs CONSTANT)

public:
    explicit MusicEngine(QObject *parent = nullptr);
    ~MusicEngine() override;

    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_; }
    void setQueue(core::PlaybackQueue *queue);
    core::PlaybackQueue *queue() const { return queue_; }

    void setBackendFactory(std::function<std::unique_ptr<MediaBackend>()> factory);
    void setBackend(std::unique_ptr<MediaBackend> backend);
    void setCrossfadeBackend(std::unique_ptr<MediaBackend> backend);
    void setMpvOptionOverrides(const QMap<QString, QString> &overrides);
    void setClock(std::function<QDateTime()> clock);
    void setLoudnessMeasurer(std::shared_ptr<LoudnessMeasurer> measurer);
    void setLoudnessCachePath(const QString &path);
    void setRecoveryTiming(const MusicRecovery::Timing &timing);
    void setQueueDirectory(const QString &directory) { queueStore_.setDirectory(directory); }
    /**
     * Asks this authority before the engine carries out what the listener wants: play, pause, skip,
     * seek, volume and queue changes. A radio stream asks only before it starts, because no other
     * device can play it.
     */
    void setAuthority(core::PlaybackAuthority *authority) { authority_ = authority; }

    /** Plays a queue that another device played, from where it was there. */
    bool startQueue(const QVariantList &tracks, int index, double position, bool paused);
    /**
     * Shows the queue another device plays without playing it. The queue kept on this device stays
     * what it was until endMirror().
     */
    void mirrorQueue(const QVariantList &tracks, int index, bool playing);
    /** Makes the shown queue this device's own, or puts back the one it had. */
    void endMirror(bool keepShown);

    /** Puts the queue back that startPlaylist() is replacing, for a start that does not go through. */
    void dropStart();

    /**
     * Plays a party's track beside the queue, which stays as it is and can be edited meanwhile. The
     * track loads paused at `position`; no play is recorded for it, and nothing follows it.
     */
    void loadPartyTrack(const QString &party, const QVariantMap &track, double position);
    /**
     * Ends that. `restore` puts back the track of the queue that was loaded before, paused where it
     * was, unless it has left the queue.
     */
    void endParty(bool restore);
    bool playsForParty() const { return !party_.isEmpty(); }
    /** Playback speed with the pitch kept; the end of a party sets it back to 1. */
    void setSpeed(double speed);
    /** The position being heard, read from mpv, or the one that a load or seek under way will reach. */
    double playhead() const;
    /** A load or a seek has not reached its position yet. */
    bool isSettling() const;
    /** The track should play but waits for data. */
    bool isBuffering() const;

    void setLocalPlayback(bool local);
    /** The account whose queue and preferences this device keeps; an empty one keeps nothing. */
    void setAccount(const QString &account);
    LoudnessCache &loudnessCache() { return loudnessCache_; }
    AudioSettings *audioSettings() { return &audioSettings_; }
    AudioAnalysis *audioAnalysis() { return &audioAnalysis_; }
    AudioOutputs *audioOutputs() { return &audioOutputs_; }
    /** Keeps `audioOutputs.available` up to date from now on, also before anything has played. */
    Q_INVOKABLE void followAudioOutputs();

    void setAudioPreferences(const MusicAudioPreferences &preferences);
    MusicAudioPreferences audioPreferences() const { return audioPreferences_; }
    void setPlayerPreferences(const PlayerPreferences &preferences);
    PlayerPreferences playerPreferences() const { return playerPreferences_; }
    Q_INVOKABLE void refreshPreferences();

    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }
    /** The server's code for a refusal that ended playback, such as `party_no_stream_free`. */
    QString errorReason() const { return errorReason_; }
    double position() const { return position_; }
    double duration() const { return duration_; }
    bool paused() const { return paused_; }
    /** The box's playback volume, 0..1, mapped to mpv's 0..100 volume scale. */
    double volume() const { return playbackVolume_; }
    Q_INVOKABLE void setVolume(double volume);
    /** Inserts tracks after the current queue entry without restarting playback. */
    Q_INVOKABLE bool insertAfterCurrent(const QVariantList &tracks);
    /** Appends tracks that are not already queued to the end of the queue. */
    Q_INVOKABLE bool addToQueue(const QVariantList &tracks);
    /** Removes a track; without the current one, playback continues with the track that follows it. */
    Q_INVOKABLE bool removeFromQueue(int index);
    Q_INVOKABLE bool moveInQueue(int from, int to);
    Q_INVOKABLE void clearQueue();
    bool applyQueueEdit(const QVariantList &tracks, int currentIndex);
    int currentIndex() const { return activeQueueIndex_; }
    QVariantMap currentTrack() const;
    QString outputMode() const { return bitPerfect() ? QStringLiteral("bit-perfect") : QStringLiteral("processed"); }
    bool bitPerfect() const;
    QString filterGraph() const { return filterGraph_; }
    double normalizationGainDb() const { return normalizationGainDb_; }
    QVariant trackLoudnessLufs() const;
    QStringList unavailableSettings() const { return audioPreferences_.unavailableSettings(); }
    bool crossfadeActive() const { return crossfadeActive_; }
    double crossfadeProgress() const { return crossfadeProgress_; }
    bool isRadioActive() const { return radioActive_; }
    QString radioStationId() const { return radioStationId_; }
    bool muted() const { return localPlayback_ && playerPreferences_.muted; }
    bool shuffle() const { return localPlayback_ && playerPreferences_.shuffle; }
    QString repeat() const { return core::toQt(client::repeatModeName(repeatMode())); }
    bool recovering() const { return recovery_.isWorking(); }

    Q_INVOKABLE void setMuted(bool muted);
    Q_INVOKABLE void toggleMute() { setMuted(!muted()); }
    /** Turning shuffle on turns repeat off. */
    Q_INVOKABLE void toggleShuffle();
    /** Off, all, one; a repeat turns shuffle off. */
    Q_INVOKABLE void toggleRepeat();

    /** Resumes a paused track, or starts the current one when nothing plays. */
    Q_INVOKABLE void play();
    Q_INVOKABLE void playAt(int index);
    /**
     * Plays an internet radio stream URL directly, pausing the queue without clearing it.
     * `artworkUrl` is the station's logo.
     */
    Q_INVOKABLE bool playRadioStream(const QString &url, const QString &title,
                                     const QString &stationId = {}, const QString &artworkUrl = {});
    Q_INVOKABLE void stopRadioStream();
    Q_INVOKABLE void pause();
    Q_INVOKABLE void resume();
    Q_INVOKABLE void togglePause();
    Q_INVOKABLE void next();
    /** Goes back one track; local playback first restarts one that has played for over three seconds. */
    Q_INVOKABLE void previous();
    Q_INVOKABLE void stop();
    Q_INVOKABLE void seek(double seconds);
    Q_INVOKABLE void tickCrossfade();

signals:
    void stateChanged();
    void positionChanged();
    void durationChanged();
    void pausedChanged();
    void volumeChanged();
    void currentTrackChanged();
    void outputModeChanged();
    void audioProcessingChanged();
    void normalizationGainChanged();
    void preferencesChanged();
    void preferencesLoaded();
    void errorOccurred(const QString &message);
    void crossfadeActiveChanged();
    void crossfadeProgressChanged();
    void loudnessMeasured(const QString &trackId, double integratedLufs);
    void trackReady(const QString &trackId);
    void playbackFinished();
    /** isSettling() has become false: the load or seek has reached its position. */
    void playbackSettled();
    void playbackModesChanged();
    void recoveringChanged();

private:
    friend class LoudnessWorker;

    struct ResolvedUrl
    {
        QString url;
        QString error;
        QString refusal;
        /** The request may succeed later: no answer, a throttled request or a server failure. */
        bool temporary = false;
    };

    struct UrlState
    {
        QString url;
        std::optional<qint64> expiresAtMs;
        /** The number of the running request; 0 without one. */
        quint64 request = 0;
        QList<std::function<void(const ResolvedUrl &)>> waiters;
    };

    /** The equalizer chain of one mpv handle. */
    struct EqualizerState
    {
        EqualizerState() = default;
        explicit EqualizerState(const FilterGraph &graph)
            : filter(graph.mpvAudioFilter), built(graph.stages), running(graph.stages) {}

        /** Its part of the `af` property. */
        QString filter;
        /** The stages in `filter`, which mpv builds a new graph from. */
        QStringList built;
        /** The stages of the running graph, which commands have changed since. */
        QStringList running;
    };

    void connectBackend(MediaBackend *backend);
    bool ensureMainBackend(QString *error = nullptr);
    bool ensureSecondaryBackend(QString *error = nullptr);
    bool initializeBackend(MediaBackend *backend, const QMap<QString, QString> &options, QString *error);
    QMap<QString, QString> musicOptions(bool bitPerfect) const;
    FilterGraph currentGraph() const;
    FilterGraph graphForTrack(const QString &trackId, double sampleRate) const;
    QString currentTrackId() const;
    /**
     * Sends the current settings to mpv: as commands to the running filters where possible, and as a
     * new graph for `rebuild` and for a chain with other stages.
     */
    void applyProcessingGraph(bool rebuild = false);
    void updateFilters(const FilterGraph &graph, bool rebuild);
    void clearFilters();
    /** Writes the values that commands have set into the property, before mpv builds a new graph from it. */
    void renewFilters();
    void applyAudioDevice();
    void readAudioDevices();
    double playheadSeconds() const;
    void applyOutputMode();
    void updateBitPerfectState();
    bool processingRequested() const;
    bool backendFormatMatches() const;
    QVariant backendProperty(const QString &name) const;
    void syncQueueIndex(int index);
    void syncQueuePlaying(bool playing);
    void onChangeTrack(int index);
    /** The track that plays after `index`, or -1 where the queue ends. */
    int followingIndex(int index) const;
    RepeatMode repeatMode() const;
    QString trackIdAt(int index) const;
    double queuedDuration(int index) const;
    void reshuffle();
    void applyMute();
    void measureAhead();
    /** Fills mpv's playlist behind the current track, one entry after the other to keep the order. */
    void extendPlaylist();
    /** Empties mpv's playlist behind the current track and fills it again. */
    void replanPlaylist();
    void resolveUrl(const QString &trackId, std::function<void(const ResolvedUrl &)> callback);
    bool hasUsableUrl(const QString &trackId) const;
    void requestMeasurementFor(int index);
    void requestMeasurement(const QString &trackId, const QString &url);
    void ensureLoudnessWorker();
    void stopLoudnessWorker();
    void onMeasurementFinished(const QString &trackId, const QString &url,
                               const LoudnessMeasurement &measurement);
    void startTrackAt(int index, double startSeconds = 0, bool paused = false);
    /** Begins with the track that currentTrack() names. */
    void beginTrack(double startSeconds, bool paused);
    void loadCurrentTrack(double startSeconds);
    void loadResolvedTrack(const QString &trackId, const QString &url, double startSeconds);
    /** Takes over a prefetched entry that mpv has moved on to. */
    void adoptEntry(qint64 entryId);
    void continueAfterCurrentTrack();
    bool endedEarly();
    void interrupted(MusicRecovery::Cause cause, double position);
    /** Asks for a source again: an encode, unless only the URL had expired. */
    void retrySource(double position, const QString &message);
    void onRecoveryGaveUp();
    void updateStallTimer();
    void recordPlay();
    /** Stops mpv without changing what the engine shows. */
    void releaseBackend();
    void leaveRadio();
    void leaveParty();
    /** The current track is a radio stream or a party's, not one of the queue. */
    bool playsBesideQueue() const { return radioActive_ || playsForParty(); }
    void fail(const QString &message, const QString &reason = {});
    void finishPlayback();
    void maybeStartCrossfade();
    void startCrossfade(int nextIndex, const QString &url);
    void finishCrossfade();
    void cancelCrossfade();
    double playbackVolumePercent() const;
    void setBackendVolume(MediaBackend *backend, double volume);
    void applyCrossfadeVolumes(double progress);

    using IntentAction = core::PlaybackIntent::Action;
    /** Whether somebody else has playback and took the intent. */
    bool offered(IntentAction action, double value = 0, std::optional<int> index = {}) const;
    bool offeredQueue(IntentAction action, const QVariantList &tracks, int index, bool keepState = false) const;
    void applyVolume(double volume);
    /** Puts tracks in the queue without starting or stopping anything. */
    void showQueue(const QVariantList &tracks, int index);

    void onPlaylistStarted(const QString &playlistId, const QString &name, const QVariantList &tracks);
    void onQueueIndexChanged();
    void onQueuePlayingChanged();
    void onQueueChanged();
    void onBackendPosition(MediaBackend *backend, double position);
    void onBackendDuration(MediaBackend *backend, double duration);
    void onBackendPause(MediaBackend *backend, bool paused);
    void onBackendRestarted(MediaBackend *backend);
    void onBackendFileLoaded(MediaBackend *backend, qint64 entryId);
    void onBackendEndFile(MediaBackend *backend, const QString &reason, qint64 entryId);
    void onBackendProperty(MediaBackend *backend, const QString &name, const QVariant &value);
    void onAudioPreferencesResponse(const core::ApiResponse &response);
    void onPlayerPreferencesLoaded(const QJsonObject &payload);
    void changePlayerPreferences(const PlayerPreferences &preferences);

    QPointer<core::ApiClient> api_;
    QPointer<core::PlaybackAuthority> authority_;
    core::PlaybackQueue *queue_ = nullptr;
    // The backends read from it on threads of their own, so it outlives them.
    EncodedTrackStreams encodedStreams_;
    std::function<std::unique_ptr<MediaBackend>()> backendFactory_;
    std::unique_ptr<MediaBackend> mainBackend_;
    std::unique_ptr<MediaBackend> secondaryBackend_;
    QSet<MediaBackend *> connectedBackends_;
    QSet<MediaBackend *> initializedBackends_;
    QMap<QString, QString> optionOverrides_;
    std::function<QDateTime()> clock_;

    AudioSettings audioSettings_;
    AudioAnalysis audioAnalysis_;
    AudioOutputs audioOutputs_{&audioSettings_};
    bool followingOutputs_ = false;

    MusicAudioPreferences audioPreferences_;
    PlayerPreferences playerPreferences_;
    bool audioPreferencesLoaded_ = false;
    bool playerPreferencesLoaded_ = false;

    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    QString errorReason_;
    double position_ = 0;
    /** Runs since mpv last reported `position_`. */
    QElapsedTimer positionAge_;
    double duration_ = 0;
    bool paused_ = false;
    int activeQueueIndex_ = -1;
    /** The queue index of every mpv playlist entry added since the last load; -1 once it left the queue. */
    QHash<qint64, int> entries_;
    /** The entry of the current track; -1 until mpv has been told to load it. */
    qint64 currentEntry_ = -1;
    /** mpv has opened the current entry, so its positions and durations belong to the current track. */
    bool currentEntryLoaded_ = false;
    /** mpv has not yet played on after the latest load or seek. */
    bool seeking_ = false;
    double speed_ = 1;
    /** Queue indices of the entries behind the current one, in playlist order. */
    QList<int> upcoming_;
    QList<int> shuffleOrder_;
    QMap<QString, QVariant> propertyCache_;

    QString filterGraph_;
    EqualizerState equalizer_;
    /** The `af` property of the main handle. */
    QString audioFilter_;
    double normalizationGainDb_ = 0;
    double sampleRate_ = 48000;
    bool audioExclusiveApplied_ = false;

    int playGeneration_ = 0;
    bool pendingPlaylistStart_ = false;
    bool syncingFromEngine_ = false;
    bool applyingQueueEdit_ = false;
    int prefetchGeneration_ = 0;
    double playbackVolume_ = 1.0;

    bool localPlayback_ = false;
    PlayerPreferencesSync preferencesSync_;
    MusicQueueStore queueStore_;
    MusicRecovery recovery_;
    MusicRecovery::Timing recoveryTiming_;
    /** Runs while the current track should play but gives no sound and no recovery is at work. */
    QTimer stallTimer_;
    bool playUnrecorded_ = false;
    /** Where a new source was last asked for, so the same failure does not ask for ever. */
    std::optional<double> retriedAt_;
    /** The interrupted track's URL had expired, which says nothing about its file. */
    bool urlExpired_ = false;
    /** Where the current track last ended before its duration. */
    std::optional<double> earlyEnd_;

    QHash<QString, UrlState> urlStates_;
    quint64 urlRequests_ = 0;
    /** Tracks whose own file mpv could not play, which are asked for as an encode. */
    QSet<QString> refusedSources_;
    LoudnessCache loudnessCache_;
    std::shared_ptr<LoudnessMeasurer> measurer_;
    QThread loudnessThread_;
    LoudnessWorker *loudnessWorker_ = nullptr;
    QSet<QString> pendingMeasurementIds_;

    bool crossfadeActive_ = false;
    bool crossfadeStartedForTrack_ = false;
    int crossfadeTargetIndex_ = -1;
    bool radioActive_ = false;
    QString radioStationId_;
    QString radioTitle_;
    QString radioArtworkUrl_;
    QString radioStreamUrl_;
    /** The party whose track is the current one, and that track. */
    QString party_;
    QVariantMap partyTrack_;
    /** What the party's first track took the place of. */
    struct OwnTrack
    {
        QString id;
        double position = 0;
        bool playUnrecorded = false;
    };
    std::optional<OwnTrack> ownTrack_;
    QDateTime crossfadeStart_;
    double crossfadeFadeSeconds_ = 5.0;
    double crossfadeProgress_ = 0;
    EqualizerState crossfadeEqualizer_;
    QTimer crossfadeTimer_;
};

} // namespace baander::playback
