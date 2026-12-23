#pragma once

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_storage.h"
#include "core/playback_authority.h"
#include "core/playback_queue.h"
#include "playback/audio_analysis.h"
#include "playback/audio_outputs.h"
#include "playback/audio_settings.h"
#include "playback/background_loudness_meter.h"
#include "playback/media_backend.h"
#include "playback/mpv_music_player.h"
#include "playback/music_preferences.h"
#include "playback/music_storage.h"
#include "playback/radio_player.h"

#include "baander/client/playback/music_playback.h"

#include <QElapsedTimer>
#include <QMap>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <memory>

namespace baander::playback {

/** The client core's MusicPlayback on mpv, for QML and the app. */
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
    Q_PROPERTY(baander::playback::RadioPlayer *radio READ radio CONSTANT)

public:
    explicit MusicEngine(QObject *parent = nullptr);
    ~MusicEngine() override;

    client::MusicPlayback &coreMusic() { return playback_; }
    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_; }
    void setQueue(core::PlaybackQueue *queue);
    core::PlaybackQueue *queue() const { return queue_; }

    void setBackendFactory(MpvMusicPlayer::BackendFactory factory) { player_.setBackendFactory(std::move(factory)); }
    void setBackend(std::unique_ptr<MediaBackend> backend) { player_.setBackend(std::move(backend)); }
    void setCrossfadeBackend(std::unique_ptr<MediaBackend> backend) { player_.setSecondBackend(std::move(backend)); }
    void setMpvOptionOverrides(const QMap<QString, QString> &overrides) { player_.setOptionOverrides(overrides); }
    void setAudioDriver(const QString &driver) { player_.setAudioDriver(driver); }
    void setLoudnessMeasurer(std::shared_ptr<LoudnessMeasurer> measurer);
    /** Before the first track plays. */
    void setLoudnessCachePath(const QString &path) { storage_.setLoudnessPath(path); }
    void setQueueDirectory(const QString &directory) { storage_.setQueueDirectory(directory); }
    void setAuthority(core::PlaybackAuthority *authority);

    bool startQueue(const QVariantList &tracks, int index, double position, bool paused);
    void mirrorQueue(const QVariantList &tracks, int index, bool playing);
    void endMirror(bool keepShown) { playback_.endMirror(keepShown); }
    void dropStart() { playback_.dropStart(); }

    void loadPartyTrack(const QString &party, const QVariantMap &track, double position);
    void endParty(bool restore) { playback_.endParty(restore); }
    bool playsForParty() const { return playback_.playsForParty(); }
    void setSpeed(double speed) { playback_.setSpeed(speed); }
    double playhead() const { return playback_.playhead(); }
    bool isSettling() const { return playback_.isSettling(); }
    bool isBuffering() const { return playback_.isBuffering(); }

    void setLocalPlayback(bool local);
    void setAccount(const QString &account) { playback_.setAccount(core::toCore(account)); }
    AudioSettings *audioSettings() { return &audioSettings_; }
    AudioAnalysis *audioAnalysis() { return &player_.analysis(); }
    AudioOutputs *audioOutputs() { return &audioOutputs_; }
    RadioPlayer *radio() { return &radio_; }
    Q_INVOKABLE void followAudioOutputs() { playback_.followOutputs(); }

    void setAudioPreferences(const MusicAudioPreferences &preferences) { playback_.setAudioPreferences(preferences.toCore()); }
    MusicAudioPreferences audioPreferences() const;
    void setPlayerPreferences(const PlayerPreferences &preferences) { playback_.setPlayerPreferences(preferences.toCore()); }
    PlayerPreferences playerPreferences() const { return PlayerPreferences::fromCore(playback_.playerPreferences()); }
    Q_INVOKABLE void refreshPreferences() { playback_.refreshPreferences(); }

    QString state() const { return core::toQt(client::musicStateName(playback_.state())); }
    QString errorMessage() const { return core::toQt(playback_.errorMessage()); }
    /** The server's code for a refusal that ended playback, such as `party_no_stream_free`. */
    QString errorReason() const { return core::toQt(playback_.errorReason()); }
    double position() const { return playback_.position(); }
    double duration() const { return playback_.duration(); }
    bool paused() const { return playback_.isPaused(); }
    double volume() const { return playback_.volume(); }
    Q_INVOKABLE void setVolume(double volume) { playback_.setVolume(volume); }
    Q_INVOKABLE bool insertAfterCurrent(const QVariantList &tracks);
    Q_INVOKABLE bool addToQueue(const QVariantList &tracks);
    Q_INVOKABLE bool removeFromQueue(int index) { return playback_.removeFromQueue(index); }
    Q_INVOKABLE bool moveInQueue(int from, int to) { return playback_.moveInQueue(from, to); }
    Q_INVOKABLE void clearQueue() { playback_.clearQueue(); }
    bool applyQueueEdit(const QVariantList &tracks, int currentIndex);
    int currentIndex() const { return playback_.currentIndex(); }
    QVariantMap currentTrack() const;
    QString outputMode() const { return bitPerfect() ? QStringLiteral("bit-perfect") : QStringLiteral("processed"); }
    bool bitPerfect() const { return playback_.isExact(); }
    /** The filters that the current track asks for, as mpv reads them. */
    QString filterGraph() const { return filterGraph_; }
    double normalizationGainDb() const { return playback_.normalizationGainDb(); }
    QVariant trackLoudnessLufs() const;
    QStringList unavailableSettings() const { return core::listToQt(playback_.unavailableSettings()); }
    bool crossfadeActive() const { return playback_.isCrossfading(); }
    double crossfadeProgress() const { return playback_.crossfadeProgress(); }
    bool isRadioActive() const { return playback_.radio().has_value(); }
    QString radioStationId() const { return isRadioActive() ? core::toQt(playback_.radio()->stationId) : QString(); }
    bool muted() const { return playback_.isMuted(); }
    bool shuffle() const { return playback_.isShuffled(); }
    QString repeat() const { return core::toQt(client::repeatModeName(playback_.repeat())); }
    bool recovering() const { return playback_.isRecovering(); }

    Q_INVOKABLE void setMuted(bool muted) { playback_.setMuted(muted); }
    Q_INVOKABLE void toggleMute() { setMuted(!muted()); }
    Q_INVOKABLE void toggleShuffle() { playback_.toggleShuffle(); }
    Q_INVOKABLE void toggleRepeat() { playback_.toggleRepeat(); }

    Q_INVOKABLE void play() { playback_.play(); }
    Q_INVOKABLE void playAt(int index) { playback_.playAt(index); }
    Q_INVOKABLE bool playRadioStream(const QString &url, const QString &title,
                                     const QString &stationId = {}, const QString &artworkUrl = {});
    Q_INVOKABLE void stopRadioStream();
    Q_INVOKABLE void pause() { playback_.pause(); }
    Q_INVOKABLE void resume() { playback_.resume(); }
    Q_INVOKABLE void togglePause() { playback_.togglePause(); }
    Q_INVOKABLE void next() { playback_.next(); }
    Q_INVOKABLE void previous() { playback_.previous(); }
    Q_INVOKABLE void stop() { playback_.stop(); }
    Q_INVOKABLE void seek(double seconds) { playback_.seek(seconds); }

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
    void show(const client::MusicChange &change);
    /** `position()` and the time since the player reported it, while the music plays. */
    double heardPosition() const;

    QPointer<core::ApiClient> api_;
    QPointer<core::PlaybackQueue> queue_;
    AudioSettings audioSettings_;
    AudioOutputs audioOutputs_{&audioSettings_};
    MusicStorage storage_;
    core::QtLog log_;
    MpvMusicPlayer player_;
    std::unique_ptr<BackgroundLoudnessMeter> meter_;
    client::MusicPlayback playback_;
    RadioPlayer radio_{playback_};

    QString filterGraph_;
    QElapsedTimer positionAge_;
    QMetaObject::Connection apiDestroyed_;
    QMetaObject::Connection queueDestroyed_;
    QMetaObject::Connection authorityDestroyed_;
    client::Scope scope_;
};

} // namespace baander::playback
