#pragma once

#include "core/api_client.h"
#include "core/playback_queue.h"
#include "playback/equalizer_chain.h"
#include "playback/loudness_measure.h"
#include "playback/media_backend.h"
#include "playback/music_preferences.h"

#include <QDateTime>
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

namespace baander::playback {

class LoudnessWorker;

/**
 * The box's music playback engine: mirrors the member's PlaybackQueue into mpv's playlist
 * with gapless prefetch, applies the member's custom DSP chain (EQ and preamp, compressor,
 * stereo width, crossfeed, loudness contour, master gain and loudness normalisation) in the
 * saved order through lavfi, measures upcoming tracks with Bånder Audio Core on a worker
 * thread and caches the result on the box, runs a second handle for crossfades, and switches
 * the output to the exclusive bit-perfect path whenever every processing stage and crossfade
 * are off and the output format matches the source.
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
    void setAudioOutput(const QString &ao, const QString &device = {});
    void setClock(std::function<QDateTime()> clock);
    void setLoudnessMeasurer(std::shared_ptr<LoudnessMeasurer> measurer);
    void setLoudnessCachePath(const QString &path);
    LoudnessCache &loudnessCache() { return loudnessCache_; }

    void setAudioPreferences(const MusicAudioPreferences &preferences);
    MusicAudioPreferences audioPreferences() const { return audioPreferences_; }
    void setPlayerPreferences(const PlayerPreferences &preferences);
    PlayerPreferences playerPreferences() const { return playerPreferences_; }
    Q_INVOKABLE void refreshPreferences();
    Q_INVOKABLE bool applyAudioPreferencesPayload(const QVariantMap &payload);

    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }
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
    bool applyQueueEdit(const QVariantList &tracks, int currentIndex);
    int currentIndex() const { return activeQueueIndex_; }
    QVariantMap currentTrack() const;
    QString outputMode() const { return bitPerfect() ? QStringLiteral("bit-perfect") : QStringLiteral("processed"); }
    bool bitPerfect() const;
    QString filterGraph() const { return filterGraph_; }
    QString mpvAudioFilter() const { return appliedMpvFilter_; }
    double normalizationGainDb() const { return normalizationGainDb_; }
    QStringList unavailableSettings() const { return audioPreferences_.unavailableSettings(); }
    bool crossfadeActive() const { return crossfadeActive_; }
    double crossfadeProgress() const { return crossfadeProgress_; }
    bool isRadioActive() const { return radioActive_; }
    QString radioStationId() const { return radioStationId_; }

    Q_INVOKABLE void play();
    Q_INVOKABLE void playAt(int index);
    /** Plays an internet radio stream URL directly, pausing the queue without clearing it. */
    Q_INVOKABLE bool playRadioStream(const QString &url, const QString &title,
                                     const QString &stationId = {});
    Q_INVOKABLE void stopRadioStream();
    Q_INVOKABLE void pause();
    Q_INVOKABLE void resume();
    Q_INVOKABLE void togglePause();
    Q_INVOKABLE void next();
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

private:
    friend class LoudnessWorker;

    struct UrlState
    {
        QString url;
        QString error;
        bool resolving = false;
        QList<std::function<void(const QString &url, const QString &error)>> waiters;
    };

    void connectBackend(MediaBackend *backend);
    bool ensureMainBackend(QString *error = nullptr);
    bool ensureSecondaryBackend(QString *error = nullptr);
    bool initializeBackend(MediaBackend *backend, const QMap<QString, QString> &options, QString *error);
    QMap<QString, QString> musicOptions(bool bitPerfect) const;
    FilterGraph currentGraph() const;
    FilterGraph graphForTrack(int index, double sampleRate) const;
    QString currentTrackId() const;
    void applyProcessingGraph(bool forceProperty, bool allowCommand);
    void applyOutputMode();
    void updateBitPerfectState();
    bool processingRequested() const;
    bool backendFormatMatches() const;
    QVariant backendProperty(const QString &name) const;
    void syncQueueIndex(int index);
    void syncQueuePlaying(bool playing);
    void onChangeTrack(int index);
    void prefetchFrom(int index);
    void appendToMpvPlaylist(int queueIndex, const QString &url);
    void ensureUrlResolved(const QString &trackId,
                           std::function<void(const QString &url, const QString &error)> callback);
    void requestMeasurementFor(int index);
    void requestMeasurement(const QString &trackId, const QString &url);
    void ensureLoudnessWorker();
    void stopLoudnessWorker();
    void onMeasurementFinished(const QString &trackId, const QString &url,
                               const LoudnessMeasurement &measurement);
    void startTrackAt(int index, double startSeconds = 0, bool paused = false);
    void loadResolvedTrack(int generation, int index, const QString &trackId, const QString &url,
                           double startSeconds, bool paused);
    void fail(const QString &message);
    void finishPlayback();
    void maybeStartCrossfade();
    void startCrossfade(int nextIndex, const QString &url);
    void finishCrossfade();
    void cancelCrossfade();
    double playbackVolumePercent() const;
    void setBackendVolume(MediaBackend *backend, double volume);
    void applyCrossfadeVolumes(double progress);
    void trimPlaylistToCurrentTrack();

    void onPlaylistStarted(const QString &playlistId, const QString &name, const QVariantList &tracks);
    void onQueueIndexChanged();
    void onQueuePlayingChanged();
    void onQueueChanged();
    void onBackendPosition(MediaBackend *backend, double position);
    void onBackendDuration(MediaBackend *backend, double duration);
    void onBackendPause(MediaBackend *backend, bool paused);
    void onBackendFileLoaded(MediaBackend *backend);
    void onBackendEndFile(MediaBackend *backend, const QString &reason);
    void onBackendProperty(MediaBackend *backend, const QString &name, const QVariant &value);
    void onAudioPreferencesResponse(const core::ApiResponse &response);
    void onPlayerPreferencesResponse(const core::ApiResponse &response);

    core::ApiClient *api_ = nullptr;
    core::PlaybackQueue *queue_ = nullptr;
    std::function<std::unique_ptr<MediaBackend>()> backendFactory_;
    std::unique_ptr<MediaBackend> mainBackend_;
    std::unique_ptr<MediaBackend> secondaryBackend_;
    QSet<MediaBackend *> connectedBackends_;
    QSet<MediaBackend *> initializedBackends_;
    QMap<QString, QString> optionOverrides_;
    QString audioOutputAo_ = QStringLiteral("pipewire");
    QString audioOutputDevice_;
    std::function<QDateTime()> clock_;

    MusicAudioPreferences audioPreferences_;
    PlayerPreferences playerPreferences_;
    bool audioPreferencesLoaded_ = false;
    bool playerPreferencesLoaded_ = false;

    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    double position_ = 0;
    double duration_ = 0;
    bool paused_ = false;
    int activeQueueIndex_ = -1;
    QList<int> mpvQueueIndices_;
    int currentMpvSlot_ = 0;
    int nextFileLoadedSlot_ = 0;
    QMap<QString, QVariant> propertyCache_;

    QString filterGraph_;
    QString appliedMpvFilter_;
    QString appliedTopology_;
    double appliedVolume_ = 1.0;
    double normalizationGainDb_ = 0;
    double sampleRate_ = 48000;
    bool audioExclusiveApplied_ = false;

    int playGeneration_ = 0;
    bool pendingPlaylistStart_ = false;
    bool syncingFromEngine_ = false;
    bool applyingQueueEdit_ = false;
    int prefetchGeneration_ = 0;
    double playbackVolume_ = 1.0;

    QHash<QString, UrlState> urlStates_;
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
    QString radioStreamUrl_;
    QDateTime crossfadeStart_;
    double crossfadeFadeSeconds_ = 5.0;
    double crossfadeProgress_ = 0;
    QString crossfadeTargetTopology_;
    QString crossfadeTargetFilter_;
    double crossfadeTargetVolume_ = 1.0;
    QTimer crossfadeTimer_;
};

} // namespace baander::playback
