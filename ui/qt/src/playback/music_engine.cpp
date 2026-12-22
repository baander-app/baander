#include "playback/music_engine.h"

#include "playback/media_delivery.h"
#include "playback/mpv_player.h"

#include <QDebug>
#include <QJsonDocument>
#include <QJsonObject>
#include <QMetaObject>
#include <QTimer>

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::playback {

namespace {

constexpr int kCrossfadeTimerMs = 20;
constexpr int kPrefetchAhead = 2;
constexpr double kRestartAfterSeconds = 3.0;
/** A decoded duration can differ this much from the real one, so ending so close to it is the end. */
constexpr double kEndToleranceSeconds = 3.0;
/** Playback this far past the held position shows that a reconnected track really plays. */
constexpr double kRecoveredAfterSeconds = 0.5;
/** A signed URL is asked for again when it has less than this left. */
constexpr qint64 kUrlMarginMs = 60'000;
/** The mpv audio driver, whose devices are the outputs to choose from. */
const QString kAudioDriver = QStringLiteral("pipewire");
const QString kAudioDevice = QStringLiteral("audio-device");
const QString kAudioDeviceList = QStringLiteral("audio-device-list");

QString loadfileOptions(double startSeconds)
{
    return MpvPlayer::loadOptions(startSeconds);
}

QVariantMap mapValue(const QVariant &value)
{
    if (value.canConvert<QVariantMap>()) return value.toMap();
    return {};
}

double numberFromMap(const QVariantMap &map, const QStringList &keys, double fallback = 0)
{
    for (const QString &key : keys) {
        const QVariant value = map.value(key);
        if (!value.isValid() || value.isNull()) continue;
        bool ok = false;
        const double number = value.toDouble(&ok);
        if (ok) return number;
        const QString text = value.toString();
        if (!text.isEmpty()) {
            const double parsed = text.toDouble(&ok);
            if (ok) return parsed;
        }
    }
    return fallback;
}

double trackDuration(const QVariantMap &track)
{
    return std::max(0.0, numberFromMap(track, {QStringLiteral("length"), QStringLiteral("duration")}));
}

QString stringFromMap(const QVariantMap &map, const QStringList &keys)
{
    for (const QString &key : keys) {
        const QVariant value = map.value(key);
        if (value.isValid() && !value.isNull() && !value.toString().isEmpty()) return value.toString();
    }
    return {};
}

} // namespace

class LoudnessWorker : public QObject
{
    Q_OBJECT

public:
    explicit LoudnessWorker(std::shared_ptr<LoudnessMeasurer> measurer)
        : measurer_(std::move(measurer))
    {
    }

public slots:
    void measure(const QString &trackId, const QString &url)
    {
        LoudnessMeasurement measurement;
        if (measurer_) measurement = measurer_->measure(url);
        emit measured(trackId, url, measurement);
    }

signals:
    void measured(const QString &trackId, const QString &url, const LoudnessMeasurement &measurement);

private:
    std::shared_ptr<LoudnessMeasurer> measurer_;
};

MusicEngine::MusicEngine(QObject *parent)
    : QObject(parent)
    , clock_([] { return QDateTime::currentDateTimeUtc(); })
    , loudnessCache_(LoudnessCache::defaultPath())
{
    qRegisterMetaType<LoudnessMeasurement>("baander::playback::LoudnessMeasurement");
    backendFactory_ = [] { return std::make_unique<MpvPlayer>(); };
    measurer_ = std::make_shared<FfmpegLoudnessMeasurer>();
    crossfadeTimer_.setInterval(kCrossfadeTimerMs);
    connect(&crossfadeTimer_, &QTimer::timeout, this, &MusicEngine::tickCrossfade);

    stallTimer_.setSingleShot(true);
    connect(&stallTimer_, &QTimer::timeout, this,
            [this] { interrupted(MusicRecovery::Cause::Stall, position_); });
    connect(&encodedStreams_, &EncodedTrackStreams::progressed, this, [this](const QString &trackId) {
        if (trackId != currentTrackId()) return;
        recovery_.progressed();
        if (stallTimer_.isActive()) stallTimer_.start();
    });
    recovery_.setProbe([this](std::function<void(bool)> done) {
        if (!api_) {
            done(false);
            return;
        }
        api_->checkLive(std::move(done));
    });
    connect(&recovery_, &MusicRecovery::workingChanged, this, &MusicEngine::recoveringChanged);
    connect(&recovery_, &MusicRecovery::loadRequested, this, &MusicEngine::loadCurrentTrack);
    connect(&recovery_, &MusicRecovery::sourceFailed, this, [this](double position) {
        retrySource(position, QStringLiteral("The track could not be played."));
    });
    connect(&recovery_, &MusicRecovery::gaveUp, this, &MusicEngine::onRecoveryGaveUp);

    connect(&preferencesSync_, &PlayerPreferencesSync::loaded, this, &MusicEngine::onPlayerPreferencesLoaded);
    queueStore_.setSettings([this] {
        return QJsonObject{{QStringLiteral("preferences"), playerPreferences_.toPayload()},
                           {QStringLiteral("audioOutput"), audioOutputs_.state()}};
    });

    connect(&audioSettings_, &AudioSettings::audibleChanged, this, [this] {
        setAudioPreferences(MusicAudioPreferences::fromPayload(QJsonObject::fromVariantMap(audioSettings_.audible())));
    });
    audioAnalysis_.setPlayhead([this] { return playheadSeconds(); });
    connect(&audioAnalysis_, &AudioAnalysis::filterChanged, this, [this] { applyProcessingGraph(); });
    connect(this, &MusicEngine::stateChanged, &audioAnalysis_, [this] {
        if (state_ != QStringLiteral("playing")) audioAnalysis_.reset();
    });
    connect(&audioOutputs_, &AudioOutputs::selectedChanged, this, [this] {
        applyAudioDevice();
        queueStore_.saveLater();
    });
    connect(this, &MusicEngine::preferencesLoaded, &audioOutputs_, &AudioOutputs::refresh);
}

MusicEngine::~MusicEngine()
{
    crossfadeTimer_.stop();
    ++playGeneration_;
    state_ = QStringLiteral("idle");
    activeQueueIndex_ = -1;
    if (mainBackend_) mainBackend_->stop();
    if (secondaryBackend_) secondaryBackend_->stop();
    stopLoudnessWorker();
}

void MusicEngine::setApiClient(core::ApiClient *api)
{
    if (api_ == api) return;
    api_ = api;
    urlStates_.clear();
    refusedSources_.clear();
    encodedStreams_.setApiClient(api);
    preferencesSync_.setApiClient(api);
    audioSettings_.reset();
    audioOutputs_.setApiClient(api);
    if (api_ != nullptr) refreshPreferences();
}

void MusicEngine::setQueue(core::PlaybackQueue *queue)
{
    if (queue_ == queue) return;
    if (queue_ != nullptr) disconnect(queue_, nullptr, this, nullptr);
    queue_ = queue;
    if (queue_ != nullptr) {
        connect(queue_, &core::PlaybackQueue::playlistStarted, this, &MusicEngine::onPlaylistStarted);
        connect(queue_, &core::PlaybackQueue::currentIndexChanged, this, &MusicEngine::onQueueIndexChanged);
        connect(queue_, &core::PlaybackQueue::playingChanged, this, &MusicEngine::onQueuePlayingChanged);
        connect(queue_, &core::PlaybackQueue::queueChanged, this, &MusicEngine::onQueueChanged);
    }
    queueStore_.setQueue(queue_);
}

void MusicEngine::setBackendFactory(std::function<std::unique_ptr<MediaBackend>()> factory)
{
    backendFactory_ = std::move(factory);
}

void MusicEngine::setBackend(std::unique_ptr<MediaBackend> backend)
{
    if (mainBackend_) {
        connectedBackends_.remove(mainBackend_.get());
        initializedBackends_.remove(mainBackend_.get());
    }
    mainBackend_ = std::move(backend);
}

void MusicEngine::setCrossfadeBackend(std::unique_ptr<MediaBackend> backend)
{
    if (secondaryBackend_) {
        connectedBackends_.remove(secondaryBackend_.get());
        initializedBackends_.remove(secondaryBackend_.get());
    }
    secondaryBackend_ = std::move(backend);
}

void MusicEngine::setMpvOptionOverrides(const QMap<QString, QString> &overrides)
{
    optionOverrides_ = overrides;
}

void MusicEngine::setClock(std::function<QDateTime()> clock)
{
    clock_ = clock ? std::move(clock) : std::function<QDateTime()>([] { return QDateTime::currentDateTimeUtc(); });
}

void MusicEngine::setLoudnessMeasurer(std::shared_ptr<LoudnessMeasurer> measurer)
{
    stopLoudnessWorker();
    measurer_ = std::move(measurer);
}

void MusicEngine::setLoudnessCachePath(const QString &path)
{
    loudnessCache_ = LoudnessCache(path);
}

void MusicEngine::setRecoveryTiming(const MusicRecovery::Timing &timing)
{
    recoveryTiming_ = timing;
    recovery_.setTiming(timing);
}

void MusicEngine::setLocalPlayback(bool local)
{
    if (localPlayback_ == local) return;
    localPlayback_ = local;
    if (local) {
        applyVolume(playerPreferences_.volume);
    } else {
        setAccount({});
        audioOutputs_.restore({});
    }
    reshuffle();
    applyMute();
    emit playbackModesChanged();
}

void MusicEngine::setAccount(const QString &account)
{
    if (queueStore_.account() == account) return;
    // The queue is saved as it was, not as stop() and the next account leave it.
    queueStore_.flush();
    stop();
    applyingQueueEdit_ = true;
    const QJsonObject stored = queueStore_.open(account);
    applyingQueueEdit_ = false;
    reshuffle();
    if (!account.isEmpty()) {
        setPlayerPreferences(PlayerPreferences::fromPayload(stored.value(QStringLiteral("preferences")).toObject()));
    }
    audioOutputs_.restore(stored.value(QStringLiteral("audioOutput")).toObject());
    if (!audioOutputs_.selected().isEmpty()) followAudioOutputs();
    emit currentTrackChanged();
}

void MusicEngine::setAudioPreferences(const MusicAudioPreferences &preferences)
{
    if (audioPreferences_ == preferences) return;
    audioPreferences_ = preferences;
    emit preferencesChanged();
    applyProcessingGraph();
}

void MusicEngine::setPlayerPreferences(const PlayerPreferences &preferences)
{
    if (playerPreferences_ == preferences) return;
    const PlayerPreferences previous = std::exchange(playerPreferences_, preferences);
    if (localPlayback_) {
        applyVolume(preferences.volume);
        applyMute();
        if (preferences.shuffle != previous.shuffle) reshuffle();
    }
    emit preferencesChanged();
    emit playbackModesChanged();
    if (!preferences.crossfadeEnabled && previous.crossfadeEnabled) cancelCrossfade();
    applyProcessingGraph();
    if (preferences.crossfadeEnabled != previous.crossfadeEnabled
        || (localPlayback_ && (preferences.shuffle != previous.shuffle || preferences.repeat != previous.repeat))) {
        replanPlaylist();
    }
    queueStore_.saveLater();
}

void MusicEngine::changePlayerPreferences(const PlayerPreferences &preferences)
{
    setPlayerPreferences(preferences);
    preferencesSync_.change(preferences.toPayload());
}

void MusicEngine::setMuted(bool muted)
{
    if (!localPlayback_) return;
    PlayerPreferences preferences = playerPreferences_;
    preferences.muted = muted;
    changePlayerPreferences(preferences);
}

void MusicEngine::toggleShuffle()
{
    if (!localPlayback_) return;
    PlayerPreferences preferences = playerPreferences_;
    preferences.shuffle = !preferences.shuffle;
    if (preferences.shuffle) preferences.repeat = core::toQt(client::repeatModeName(RepeatMode::Off));
    changePlayerPreferences(preferences);
}

void MusicEngine::toggleRepeat()
{
    if (!localPlayback_) return;
    const RepeatMode current = repeatMode();
    const RepeatMode next = current == RepeatMode::Off ? RepeatMode::All
        : current == RepeatMode::All                   ? RepeatMode::One
                                                       : RepeatMode::Off;
    PlayerPreferences preferences = playerPreferences_;
    preferences.repeat = core::toQt(client::repeatModeName(next));
    if (next != RepeatMode::Off) preferences.shuffle = false;
    changePlayerPreferences(preferences);
}

void MusicEngine::applyMute()
{
    for (MediaBackend *backend : {mainBackend_.get(), secondaryBackend_.get()}) {
        if (initializedBackends_.contains(backend)) {
            backend->setPropertyString(QStringLiteral("mute"), muted() ? QStringLiteral("yes") : QStringLiteral("no"));
        }
    }
    updateBitPerfectState();
}

RepeatMode MusicEngine::repeatMode() const
{
    return localPlayback_ ? repeatModeFromName(playerPreferences_.repeat) : RepeatMode::Off;
}

void MusicEngine::reshuffle()
{
    shuffleOrder_ = shuffle() && queue_ != nullptr
        ? shuffledOrder(queue_->queue().size(), queue_->currentIndex())
        : QList<int>{};
}

void MusicEngine::refreshPreferences()
{
    if (api_ == nullptr) return;
    audioPreferencesLoaded_ = false;
    playerPreferencesLoaded_ = false;
    QPointer<MusicEngine> self(this);
    api_->get(QStringLiteral("/api/user/audio-preferences/"), [self](const core::ApiResponse &response) {
        if (!self) return;
        self->onAudioPreferencesResponse(response);
    });
    preferencesSync_.load();
}

void MusicEngine::onAudioPreferencesResponse(const core::ApiResponse &response)
{
    audioPreferencesLoaded_ = true;
    if (response.status == 200) {
        const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
        audioSettings_.setSaved(data.value(QStringLiteral("payload")).toObject().toVariantMap(),
                                data.value(QStringLiteral("version")).toInt());
    }
    if (audioPreferencesLoaded_ && playerPreferencesLoaded_) emit preferencesLoaded();
}

void MusicEngine::onPlayerPreferencesLoaded(const QJsonObject &payload)
{
    playerPreferencesLoaded_ = true;
    if (!payload.isEmpty()) setPlayerPreferences(PlayerPreferences::fromPayload(payload));
    if (audioPreferencesLoaded_ && playerPreferencesLoaded_) emit preferencesLoaded();
}

QString MusicEngine::trackIdAt(int index) const
{
    if (queue_ == nullptr) return {};
    return queue_->queue().value(index).toMap().value(QStringLiteral("publicId")).toString();
}

QString MusicEngine::currentTrackId() const
{
    return playsForParty() ? partyTrack_.value(QStringLiteral("publicId")).toString() : trackIdAt(activeQueueIndex_);
}

double MusicEngine::queuedDuration(int index) const
{
    return queue_ == nullptr ? 0 : trackDuration(queue_->queue().value(index).toMap());
}

QVariantMap MusicEngine::currentTrack() const
{
    if (radioActive_) {
        QVariantMap radio;
        radio.insert(QStringLiteral("publicId"),
                     radioStationId_.isEmpty() ? QStringLiteral("radio") : QStringLiteral("radio:") + radioStationId_);
        radio.insert(QStringLiteral("title"), radioTitle_);
        radio.insert(QStringLiteral("artistName"), QStringLiteral("Radio"));
        radio.insert(QStringLiteral("albumName"), QStringLiteral("Live radio"));
        radio.insert(QStringLiteral("subtitle"), QStringLiteral("Radio"));
        radio.insert(QStringLiteral("artworkUrl"), radioArtworkUrl_);
        radio.insert(QStringLiteral("isRadio"), true);
        radio.insert(QStringLiteral("stationId"), radioStationId_);
        return radio;
    }
    if (playsForParty()) return partyTrack_;
    if (queue_ == nullptr || activeQueueIndex_ < 0) return {};
    const QVariantList tracks = queue_->queue();
    if (activeQueueIndex_ >= tracks.size()) return {};
    return tracks.at(activeQueueIndex_).toMap();
}

bool MusicEngine::processingRequested() const
{
    return audioPreferences_.eqEnabled || audioPreferences_.normalizationEnabled
        || audioPreferences_.compressionEnabled || audioPreferences_.stereoEnabled
        || audioPreferences_.crossfeedEnabled || audioPreferences_.loudnessContourEnabled
        || playerPreferences_.crossfadeEnabled
        || std::abs(audioPreferences_.masterGain) > 1e-9;
}

FilterGraph MusicEngine::graphForTrack(const QString &trackId, double sampleRate) const
{
    const std::optional<LoudnessMeasurement> measurement = loudnessCache_.measurement(trackId);
    const double rate = measurement && measurement->sampleRate > 0 ? measurement->sampleRate : sampleRate;
    return EqualizerChain::build(audioPreferences_, measurement, rate, playbackVolumePercent());
}

FilterGraph MusicEngine::currentGraph() const
{
    return graphForTrack(currentTrackId(), sampleRate_);
}

QMap<QString, QString> MusicEngine::musicOptions(bool bitPerfect) const
{
    QMap<QString, QString> options;
    options.insert(QStringLiteral("config"), QStringLiteral("no"));
    options.insert(QStringLiteral("vo"), QStringLiteral("null"));
    options.insert(QStringLiteral("vid"), QStringLiteral("no"));
    options.insert(QStringLiteral("force-window"), QStringLiteral("no"));
    options.insert(QStringLiteral("idle"), QStringLiteral("yes"));
    options.insert(QStringLiteral("prefetch-playlist"), QStringLiteral("yes"));
    options.insert(QStringLiteral("cache"), QStringLiteral("yes"));
    options.insert(QStringLiteral("gapless-audio"), bitPerfect ? QStringLiteral("weak") : QStringLiteral("yes"));
    options.insert(QStringLiteral("audio-exclusive"), bitPerfect ? QStringLiteral("yes") : QStringLiteral("no"));
    options.insert(QStringLiteral("replaygain"), QStringLiteral("no"));
    options.insert(QStringLiteral("mute"), muted() ? QStringLiteral("yes") : QStringLiteral("no"));
    options.insert(QStringLiteral("volume"), QString::number(playbackVolumePercent(), 'f', 4));
    options.insert(QStringLiteral("ao"), kAudioDriver);
    if (!audioOutputs_.device().isEmpty()) options.insert(kAudioDevice, audioOutputs_.device());
    if (!bitPerfect) {
        const FilterGraph graph = currentGraph();
        if (!graph.mpvAudioFilter.isEmpty()) options.insert(QStringLiteral("af"), graph.mpvAudioFilter);
    }
    for (auto it = optionOverrides_.cbegin(); it != optionOverrides_.cend(); ++it) {
        options.insert(it.key(), it.value());
    }
    return options;
}

bool MusicEngine::initializeBackend(MediaBackend *backend, const QMap<QString, QString> &options, QString *error)
{
    if (backend == nullptr) {
        if (error != nullptr) *error = QStringLiteral("No playback backend is available.");
        return false;
    }
    if (!initializedBackends_.contains(backend)) {
        backend->setStreamOpener([streams = &encodedStreams_](const QString &url) { return streams->open(url); });
        QString backendError;
        if (!backend->initialize(options, &backendError)) {
            if (error != nullptr) {
                *error = backendError.isEmpty() ? QStringLiteral("The playback backend could not be initialized.") : backendError;
            }
            return false;
        }
        initializedBackends_.insert(backend);
        connectBackend(backend);
        if (followingOutputs_) backend->observeProperty(kAudioDeviceList);
    }
    if (error != nullptr) error->clear();
    return true;
}

bool MusicEngine::ensureMainBackend(QString *error)
{
    if (!mainBackend_) {
        mainBackend_ = backendFactory_ ? backendFactory_() : nullptr;
    }
    if (!mainBackend_) {
        if (error != nullptr) *error = QStringLiteral("No playback backend is available.");
        return false;
    }
    if (!initializedBackends_.contains(mainBackend_.get())) {
        const bool bitPerfect = !processingRequested();
        if (!initializeBackend(mainBackend_.get(), musicOptions(bitPerfect), error)) return false;
        const FilterGraph graph = currentGraph();
        equalizer_ = bitPerfect ? EqualizerState() : EqualizerState(graph);
        audioFilter_ = equalizer_.filter;
        audioExclusiveApplied_ = bitPerfect;
    }
    setBackendVolume(mainBackend_.get(), playbackVolumePercent());
    return true;
}

bool MusicEngine::ensureSecondaryBackend(QString *error)
{
    if (!secondaryBackend_) {
        secondaryBackend_ = backendFactory_ ? backendFactory_() : nullptr;
    }
    if (!secondaryBackend_) {
        if (error != nullptr) *error = QStringLiteral("No second playback handle is available.");
        return false;
    }
    connectBackend(secondaryBackend_.get());
    if (error != nullptr) error->clear();
    return true;
}

void MusicEngine::connectBackend(MediaBackend *backend)
{
    if (backend == nullptr || connectedBackends_.contains(backend)) return;
    connectedBackends_.insert(backend);
    connect(backend, &MediaBackend::positionChanged, this,
            [this, backend](double position) { onBackendPosition(backend, position); });
    connect(backend, &MediaBackend::durationChanged, this,
            [this, backend](double duration) { onBackendDuration(backend, duration); });
    connect(backend, &MediaBackend::pauseChanged, this,
            [this, backend](bool paused) { onBackendPause(backend, paused); });
    connect(backend, &MediaBackend::playbackRestarted, this, [this, backend] { onBackendRestarted(backend); });
    connect(backend, &MediaBackend::fileLoaded, this,
            [this, backend](qint64 entryId) { onBackendFileLoaded(backend, entryId); });
    connect(backend, &MediaBackend::endFile, this,
            [this, backend](const QString &reason, qint64 entryId) { onBackendEndFile(backend, reason, entryId); });
    connect(backend, &MediaBackend::propertyChanged, this,
            [this, backend](const QString &name, const QVariant &value) {
                onBackendProperty(backend, name, value);
            });
}

QVariant MusicEngine::backendProperty(const QString &name) const
{
    if (mainBackend_) {
        const QVariant value = mainBackend_->property(name);
        if (value.isValid()) return value;
    }
    return propertyCache_.value(name);
}

bool MusicEngine::backendFormatMatches() const
{
    const QVariantMap input = mapValue(backendProperty(QStringLiteral("audio-params")));
    const QVariantMap output = mapValue(backendProperty(QStringLiteral("audio-out-params")));
    if (input.isEmpty() || output.isEmpty()) return false;
    const double inputRate = numberFromMap(input, {QStringLiteral("samplerate"), QStringLiteral("sample-rate")});
    const double outputRate = numberFromMap(output, {QStringLiteral("samplerate"), QStringLiteral("sample-rate")});
    if (inputRate <= 0 || std::abs(inputRate - outputRate) > 0.5) return false;
    const QString inputFormat = stringFromMap(input, {QStringLiteral("format")});
    const QString outputFormat = stringFromMap(output, {QStringLiteral("format")});
    if (inputFormat.isEmpty() || inputFormat != outputFormat) return false;
    const double inputChannels = numberFromMap(input, {QStringLiteral("channel-count"), QStringLiteral("channels")}, -1);
    const double outputChannels = numberFromMap(output, {QStringLiteral("channel-count"), QStringLiteral("channels")}, -1);
    if (inputChannels > 0 && outputChannels > 0 && std::abs(inputChannels - outputChannels) > 0.5) return false;
    const QString inputLayout = stringFromMap(input, {QStringLiteral("channels")});
    const QString outputLayout = stringFromMap(output, {QStringLiteral("channels")});
    if (!inputLayout.isEmpty() && !outputLayout.isEmpty() && inputLayout != outputLayout) return false;
    return true;
}

bool MusicEngine::bitPerfect() const
{
    if (processingRequested() || !mainBackend_) return false;
    if (state_ != QStringLiteral("playing") && state_ != QStringLiteral("paused")) return false;
    if (!audioExclusiveApplied_) return false;
    const QVariant volumeValue = backendProperty(QStringLiteral("volume"));
    if (volumeValue.isValid()) {
        bool ok = false;
        const double volume = volumeValue.toDouble(&ok);
        if (ok && std::abs(volume - 100.0) > 0.01) return false;
    }
    const QVariant muteValue = backendProperty(QStringLiteral("mute"));
    if (muteValue.isValid() && muteValue.toBool()) return false;
    const QVariant replayGainValue = backendProperty(QStringLiteral("replaygain"));
    if (replayGainValue.isValid()) {
        if (replayGainValue.typeId() == QMetaType::Bool) {
            if (replayGainValue.toBool()) return false;
        } else {
            const QString text = replayGainValue.toString().toLower();
            if (!text.isEmpty() && text != QStringLiteral("no") && text != QStringLiteral("false")
                && text != QStringLiteral("0")) {
                return false;
            }
        }
    }
    return backendFormatMatches();
}

void MusicEngine::updateBitPerfectState()
{
    emit outputModeChanged();
}

void MusicEngine::applyOutputMode()
{
    if (!mainBackend_ || !initializedBackends_.contains(mainBackend_.get())) {
        audioExclusiveApplied_ = !processingRequested();
        updateBitPerfectState();
        return;
    }
    const bool bitPerfect = !processingRequested();
    if (audioExclusiveApplied_ != bitPerfect) {
        mainBackend_->setPropertyString(QStringLiteral("audio-exclusive"),
                                        bitPerfect ? QStringLiteral("yes") : QStringLiteral("no"));
        mainBackend_->setPropertyString(QStringLiteral("gapless-audio"),
                                        bitPerfect ? QStringLiteral("weak") : QStringLiteral("yes"));
        audioExclusiveApplied_ = bitPerfect;
    }
    updateBitPerfectState();
}

void MusicEngine::applyProcessingGraph(bool rebuild)
{
    const FilterGraph graph = currentGraph();
    normalizationGainDb_ = graph.normalizationGainDb;
    filterGraph_ = processingRequested() ? graph.lavfi : QString();
    emit audioProcessingChanged();
    emit normalizationGainChanged();
    audioAnalysis_.setAvailable(processingRequested());
    applyOutputMode();
    if (!mainBackend_ || !initializedBackends_.contains(mainBackend_.get())) return;
    if (processingRequested()) updateFilters(graph, rebuild);
    else clearFilters();
}

void MusicEngine::updateFilters(const FilterGraph &graph, bool rebuild)
{
    const auto commands = rebuild || equalizer_.filter.isEmpty()
        ? std::nullopt : EqualizerChain::commandsBetween(equalizer_.running, graph.stages);
    const bool sent = commands && std::ranges::all_of(*commands, [this](const FilterCommand &command) {
        return mainBackend_->command({QStringLiteral("af-command"), QStringLiteral("baander"), command.key,
                                      command.value, command.target});
    });
    if (sent) equalizer_.running = graph.stages;
    else equalizer_ = EqualizerState(graph);
    // mpv keeps the running filter for an entry whose text is the same, so the analysis can come and
    // go without a rebuild of the equalizer.
    QStringList filters{audioAnalysis_.mpvAudioFilter(), equalizer_.filter};
    filters.removeAll(QString());
    const QString property = filters.join(QLatin1Char(','));
    if (!rebuild && property == audioFilter_) return;
    audioFilter_ = property;
    mainBackend_->setPropertyString(QStringLiteral("af"), property);
}

void MusicEngine::renewFilters()
{
    if (equalizer_.running != equalizer_.built) applyProcessingGraph(true);
}

void MusicEngine::clearFilters()
{
    equalizer_ = {};
    if (audioFilter_.isEmpty()) return;
    audioFilter_.clear();
    mainBackend_->setPropertyString(QStringLiteral("af"), QString());
}

double MusicEngine::playheadSeconds() const
{
    return state_ == QStringLiteral("playing") && positionAge_.isValid()
        ? position_ + static_cast<double>(positionAge_.elapsed()) / 1000.0 : position_;
}

QVariant MusicEngine::trackLoudnessLufs() const
{
    const auto measurement = loudnessCache_.measurement(currentTrackId());
    return measurement ? QVariant(measurement->integratedLufs) : QVariant();
}

void MusicEngine::followAudioOutputs()
{
    if (!localPlayback_) return;
    if (followingOutputs_) {
        // The list has not changed for mpv, but another account's choice waits for it.
        readAudioDevices();
        return;
    }
    followingOutputs_ = true;
    for (MediaBackend *backend : std::as_const(initializedBackends_)) backend->observeProperty(kAudioDeviceList);
    if (mainBackend_ == nullptr || !initializedBackends_.contains(mainBackend_.get())) ensureMainBackend();
}

void MusicEngine::readAudioDevices()
{
    // The list arrives with the first event at the latest, but a track must not start on the wrong output.
    if (!followingOutputs_ || audioOutputs_.isKnown() || !initializedBackends_.contains(mainBackend_.get())) return;
    const QVariant devices = mainBackend_->property(kAudioDeviceList);
    if (devices.isValid()) audioOutputs_.setDevices(devices.toList(), kAudioDriver);
}

void MusicEngine::applyAudioDevice()
{
    const QString device = audioOutputs_.device();
    for (MediaBackend *backend : {mainBackend_.get(), secondaryBackend_.get()}) {
        if (!initializedBackends_.contains(backend)) continue;
        backend->setPropertyString(kAudioDevice, device.isEmpty() ? QStringLiteral("auto") : device);
    }
    renewFilters();
}

void MusicEngine::syncQueueIndex(int index)
{
    if (queue_ == nullptr || index < 0) return;
    if (queue_->currentIndex() == index) return;
    syncingFromEngine_ = true;
    queue_->playAt(index);
    syncingFromEngine_ = false;
}

void MusicEngine::syncQueuePlaying(bool playing)
{
    if (queue_ == nullptr) return;
    if (queue_->isPlaying() == playing) return;
    syncingFromEngine_ = true;
    queue_->togglePlaying();
    syncingFromEngine_ = false;
}

void MusicEngine::onPlaylistStarted(const QString &, const QString &, const QVariantList &tracks)
{
    pendingPlaylistStart_ = false;
    if (tracks.isEmpty()) {
        stop();
        return;
    }
    if (offeredQueue(IntentAction::Load, tracks, queue_->currentIndex())) return;
    reshuffle();
    startTrackAt(queue_->currentIndex());
}

void MusicEngine::onQueueChanged()
{
    if (applyingQueueEdit_) return;
    if (queue_ == nullptr || playsBesideQueue()) return;
    if (!queue_->hasQueue()) {
        pendingPlaylistStart_ = false;
        stop();
        return;
    }
    pendingPlaylistStart_ = true;
}

void MusicEngine::onQueueIndexChanged()
{
    if (applyingQueueEdit_) return;
    if (playsBesideQueue() || syncingFromEngine_ || pendingPlaylistStart_ || queue_ == nullptr || !queue_->hasQueue()) return;
    const int index = queue_->currentIndex();
    if (index == activeQueueIndex_ && state_ != QStringLiteral("idle")
        && state_ != QStringLiteral("error")) {
        return;
    }
    if (offeredQueue(IntentAction::Load, queue_->queue(), index)) return;
    startTrackAt(index, 0, !queue_->isPlaying());
}

void MusicEngine::onQueuePlayingChanged()
{
    if (applyingQueueEdit_) return;
    if (playsBesideQueue() || syncingFromEngine_ || pendingPlaylistStart_ || queue_ == nullptr || !queue_->hasQueue()) return;
    if (offered(queue_->isPlaying() ? IntentAction::Play : IntentAction::Pause)) return;
    if (queue_->isPlaying()) {
        if (state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")
            || activeQueueIndex_ < 0) {
            startTrackAt(queue_->currentIndex(), 0, false);
        } else {
            resume();
        }
    } else {
        pause();
    }
}

bool MusicEngine::hasUsableUrl(const QString &trackId) const
{
    const auto state = urlStates_.constFind(trackId);
    return state != urlStates_.cend() && !state->url.isEmpty()
        && (!state->expiresAtMs || *state->expiresAtMs - clock_().toMSecsSinceEpoch() > kUrlMarginMs);
}

void MusicEngine::resolveUrl(const QString &trackId, std::function<void(const ResolvedUrl &)> callback)
{
    if (trackId.isEmpty()) {
        callback({.error = QStringLiteral("The track has no public id.")});
        return;
    }
    if (hasUsableUrl(trackId)) {
        callback({.url = urlStates_.value(trackId).url});
        return;
    }
    if (!api_) {
        callback({.error = QStringLiteral("No authenticated API client is available.")});
        return;
    }
    UrlState &state = urlStates_[trackId];
    state.waiters.append(std::move(callback));
    if (state.request != 0) return;
    state.request = ++urlRequests_;
    MediaDeliveryRequest request;
    request.kind = QStringLiteral("track");
    request.id = trackId;
    request.sourcePlaybackFailed = refusedSources_.contains(trackId);
    request.party = party_;
    DeliveryNegotiator(api_).negotiate(request, DestinationCapabilities::music(),
                                       [self = QPointer(this), trackId, number = state.request](const MediaDeliveryOutcome &outcome) {
        if (!self) return;
        // The state goes with its waiters when the client changes or playback gives up waiting.
        const auto it = self->urlStates_.find(trackId);
        if (it == self->urlStates_.end() || it->request != number) return;
        it->request = 0;
        ResolvedUrl resolved;
        if (!outcome.ok) {
            resolved.error = outcome.error.isEmpty() ? QStringLiteral("Track delivery failed.") : outcome.error;
            resolved.refusal = outcome.refusalReason;
            resolved.temporary = outcome.status == 0 || outcome.status == 408 || outcome.status == 429
                || outcome.status >= 500;
        } else if (outcome.delivery.kind == DeliveryKind::Incompatible) {
            resolved.error = incompatibilityText(outcome.delivery.reason);
            resolved.refusal = outcome.delivery.reason;
        } else if (outcome.delivery.kind == DeliveryKind::Encoded) {
            resolved.url = EncodedTrackStreams::url(trackId);
        } else if (!outcome.delivery.hasPlayableUrl()) {
            resolved.error = QStringLiteral("The delivery answer carries no playable URL.");
        } else {
            resolved.url = outcome.delivery.url;
            it->expiresAtMs = outcome.delivery.urlExpiresAtMs();
        }
        it->url = resolved.url;
        const auto waiters = std::exchange(it->waiters, {});
        if (!resolved.url.isEmpty()) emit self->trackReady(trackId);
        for (const auto &waiter : waiters) waiter(resolved);
    });
}

void MusicEngine::requestMeasurementFor(int index)
{
    const QString trackId = trackIdAt(index);
    if (trackId.isEmpty() || loudnessCache_.measurement(trackId)) return;
    resolveUrl(trackId, [this, trackId](const ResolvedUrl &resolved) { requestMeasurement(trackId, resolved.url); });
}

void MusicEngine::requestMeasurement(const QString &trackId, const QString &url)
{
    // The worker opens the URL itself, and only this client can request an encoded track.
    if (trackId.isEmpty() || url.isEmpty() || EncodedTrackStreams::handles(url) || !measurer_) return;
    if (loudnessCache_.measurement(trackId)) return;
    if (pendingMeasurementIds_.contains(trackId)) return;
    pendingMeasurementIds_.insert(trackId);
    ensureLoudnessWorker();
    if (loudnessWorker_ == nullptr) return;
    QMetaObject::invokeMethod(loudnessWorker_, "measure", Qt::QueuedConnection,
                              Q_ARG(QString, trackId), Q_ARG(QString, url));
}

void MusicEngine::ensureLoudnessWorker()
{
    if (loudnessWorker_ != nullptr) return;
    loudnessWorker_ = new LoudnessWorker(measurer_);
    loudnessWorker_->moveToThread(&loudnessThread_);
    connect(&loudnessThread_, &QThread::finished, loudnessWorker_, &QObject::deleteLater);
    connect(loudnessWorker_, &LoudnessWorker::measured, this, &MusicEngine::onMeasurementFinished,
            Qt::QueuedConnection);
    loudnessThread_.start();
}

void MusicEngine::stopLoudnessWorker()
{
    pendingMeasurementIds_.clear();
    if (loudnessWorker_ == nullptr) return;
    if (loudnessThread_.isRunning()) {
        loudnessThread_.quit();
        loudnessThread_.wait();
    }
    loudnessWorker_ = nullptr;
}

void MusicEngine::onMeasurementFinished(const QString &trackId, const QString &url,
                                        const LoudnessMeasurement &measurement)
{
    Q_UNUSED(url);
    pendingMeasurementIds_.remove(trackId);
    if (!measurement.valid) return;
    loudnessCache_.store(trackId, measurement);
    emit loudnessMeasured(trackId, measurement.integratedLufs);
    if (trackId != currentTrackId()) return;
    if (measurement.sampleRate > 0) sampleRate_ = measurement.sampleRate;
    applyProcessingGraph();
}

void MusicEngine::leaveRadio()
{
    radioActive_ = false;
    radioStationId_.clear();
    radioTitle_.clear();
    radioArtworkUrl_.clear();
    radioStreamUrl_.clear();
}

void MusicEngine::leaveParty()
{
    if (!playsForParty()) return;
    setSpeed(1);
    party_.clear();
    partyTrack_.clear();
    // The party's streams are the party's, and what was resolved for it names them.
    urlStates_.clear();
    encodedStreams_.setParty({});
}

void MusicEngine::loadPartyTrack(const QString &party, const QVariantMap &track, double position)
{
    if (party.isEmpty()) return;
    if (!playsForParty() && activeQueueIndex_ >= 0 && state_ != QStringLiteral("idle") && state_ != QStringLiteral("error")) {
        ownTrack_ = OwnTrack{currentTrackId(), position_, playUnrecorded_};
    }
    cancelCrossfade();
    leaveRadio();
    if (party_ != party) {
        urlStates_.clear();
        encodedStreams_.setParty(party);
        party_ = party;
    }
    partyTrack_ = track;
    activeQueueIndex_ = -1;
    playUnrecorded_ = false;
    syncQueuePlaying(false);
    beginTrack(position, true);
}

void MusicEngine::endParty(bool restore)
{
    if (!playsForParty()) return;
    const std::optional<OwnTrack> own = std::exchange(ownTrack_, std::nullopt);
    stop();
    if (!restore || !own || queue_ == nullptr || trackIdAt(queue_->currentIndex()) != own->id) return;
    startTrackAt(queue_->currentIndex(), own->position, true);
    playUnrecorded_ = own->playUnrecorded;
}

void MusicEngine::setSpeed(double speed)
{
    if (speed_ == speed || !mainBackend_ || !initializedBackends_.contains(mainBackend_.get())) return;
    speed_ = speed;
    mainBackend_->setPropertyString(QStringLiteral("speed"), QString::number(speed));
}

double MusicEngine::playhead() const
{
    return currentEntryLoaded_ && !seeking_ ? std::max(0.0, mainBackend_->position()) : position_;
}

bool MusicEngine::isSettling() const
{
    return state_ != QStringLiteral("idle") && state_ != QStringLiteral("error") && (!currentEntryLoaded_ || seeking_);
}

bool MusicEngine::isBuffering() const
{
    return !paused_ && (state_ == QStringLiteral("loading")
                        || (state_ == QStringLiteral("playing")
                            && propertyCache_.value(QStringLiteral("paused-for-cache")).toBool()));
}

void MusicEngine::startTrackAt(int index, double startSeconds, bool paused)
{
    if (queue_ == nullptr || index < 0 || index >= queue_->queue().size()) return;
    cancelCrossfade();
    leaveRadio();
    leaveParty();
    activeQueueIndex_ = index;
    playUnrecorded_ = true;
    syncQueueIndex(index);
    if (!paused) syncQueuePlaying(true);
    beginTrack(startSeconds, paused);
}

void MusicEngine::beginTrack(double startSeconds, bool paused)
{
    recovery_.cancel();
    crossfadeStartedForTrack_ = false;
    retriedAt_.reset();
    earlyEnd_.reset();
    position_ = std::max(0.0, startSeconds);
    duration_ = trackDuration(currentTrack());
    paused_ = paused;
    emit currentTrackChanged();
    emit positionChanged();
    emit durationChanged();
    emit pausedChanged();
    loadCurrentTrack(position_);
}

void MusicEngine::loadCurrentTrack(double startSeconds)
{
    const int generation = ++playGeneration_;
    ++prefetchGeneration_;
    entries_.clear();
    upcoming_.clear();
    currentEntry_ = -1;
    currentEntryLoaded_ = false;
    seeking_ = true;
    errorMessage_.clear();
    errorReason_.clear();
    state_ = paused_ ? QStringLiteral("paused") : QStringLiteral("loading");
    emit stateChanged();
    updateStallTimer();

    const QString trackId = currentTrackId();
    if (trackId.isEmpty()) {
        fail(QStringLiteral("The queued track has no public id."));
        return;
    }
    // The previous track would play on under the new one's title until the server answers.
    if (!hasUsableUrl(trackId)) releaseBackend();
    resolveUrl(trackId, [this, generation, trackId, startSeconds](const ResolvedUrl &resolved) {
        if (generation != playGeneration_) return;
        if (resolved.url.isEmpty()) {
            if (resolved.temporary && localPlayback_) interrupted(MusicRecovery::Cause::Stall, startSeconds);
            else fail(resolved.error, resolved.refusal);
            return;
        }
        const auto load = [this, generation, trackId, startSeconds, url = resolved.url] {
            if (generation == playGeneration_) loadResolvedTrack(trackId, url, startSeconds);
        };
        const int next = playerPreferences_.crossfadeEnabled ? -1 : followingIndex(activeQueueIndex_);
        if (next < 0) load();
        else resolveUrl(trackIdAt(next), [load](const ResolvedUrl &) { load(); });
    });
}

void MusicEngine::loadResolvedTrack(const QString &trackId, const QString &url, double startSeconds)
{
    if (!ensureMainBackend(&errorMessage_)) {
        fail(errorMessage_.isEmpty() ? QStringLiteral("The playback backend could not be initialized.") : errorMessage_);
        return;
    }
    sampleRate_ = 48000;
    if (const auto measurement = loudnessCache_.measurement(trackId); measurement && measurement->sampleRate > 0) {
        sampleRate_ = measurement->sampleRate;
    }
    readAudioDevices();
    applyProcessingGraph(true);
    QString source = url;
    if (EncodedTrackStreams::handles(url)) {
        if (encodedStreams_.failure(trackId)) encodedStreams_.forget(trackId);
        if (startSeconds > 0) source = EncodedTrackStreams::url(trackId, true);
    }
    // Playback is held until the next tracks are in mpv's playlist, because a short track could
    // end before they arrive.
    if (!mainBackend_->load(source, startSeconds, true)) {
        fail(QStringLiteral("mpv could not load the track."));
        return;
    }
    currentEntry_ = mainBackend_->lastEntryId();
    entries_.insert(currentEntry_, activeQueueIndex_);
    // Measuring reads the file once more, which would take a stream of the party.
    if (!playsForParty()) requestMeasurement(trackId, url);
    measureAhead();
    extendPlaylist();
    if (!paused_) mainBackend_->setPaused(false);
}

int MusicEngine::followingIndex(int index) const
{
    if (queue_ == nullptr || index < 0) return -1;
    return nextIndex(queue_->queue(), index, repeatMode(), shuffleOrder_);
}

void MusicEngine::measureAhead()
{
    int index = activeQueueIndex_;
    for (int ahead = 0; ahead < kPrefetchAhead; ++ahead) {
        index = followingIndex(index);
        if (index < 0 || index == activeQueueIndex_) return;
        requestMeasurementFor(index);
    }
}

void MusicEngine::extendPlaylist()
{
    if (playerPreferences_.crossfadeEnabled || repeatMode() == RepeatMode::One || currentEntry_ < 0
        || upcoming_.size() >= kPrefetchAhead) {
        return;
    }
    const int index = followingIndex(upcoming_.isEmpty() ? activeQueueIndex_ : upcoming_.last());
    if (index < 0) return;
    const int generation = prefetchGeneration_;
    resolveUrl(trackIdAt(index), [this, generation, index](const ResolvedUrl &resolved) {
        if (generation != prefetchGeneration_ || resolved.url.isEmpty()) return;
        // Playback may have moved on by one track while the server answered.
        if (index != followingIndex(upcoming_.isEmpty() ? activeQueueIndex_ : upcoming_.last())) return;
        if (!mainBackend_->command({QStringLiteral("loadfile"), resolved.url, QStringLiteral("append-play"),
                                    QStringLiteral("-1"), loadfileOptions(0)})) {
            return;
        }
        entries_.insert(mainBackend_->lastEntryId(), index);
        upcoming_.append(index);
        extendPlaylist();
    });
}

void MusicEngine::replanPlaylist()
{
    ++prefetchGeneration_;
    if (!upcoming_.isEmpty()) {
        // Keeps the entry mpv plays, which may be one it moved on to a moment ago; its number stays
        // in `entries_` for the event that is on its way.
        mainBackend_->command({QStringLiteral("playlist-clear")});
        upcoming_.clear();
    }
    extendPlaylist();
}

void MusicEngine::adoptEntry(qint64 entryId)
{
    const int index = entries_.value(entryId);
    while (!upcoming_.isEmpty() && upcoming_.takeFirst() != index) {
    }
    ++prefetchGeneration_;
    currentEntry_ = entryId;
    currentEntryLoaded_ = false;
    activeQueueIndex_ = index;
    crossfadeStartedForTrack_ = false;
    playUnrecorded_ = true;
    retriedAt_.reset();
    earlyEnd_.reset();
    recovery_.cancel();
    position_ = 0;
    duration_ = queuedDuration(index);
    syncQueueIndex(index);
    emit currentTrackChanged();
    emit positionChanged();
    emit durationChanged();
    const auto measurement = loudnessCache_.measurement(currentTrackId());
    if (measurement && measurement->sampleRate > 0) sampleRate_ = measurement->sampleRate;
    // mpv built the graph of this track from the property.
    equalizer_.running = equalizer_.built;
    applyProcessingGraph();
}

void MusicEngine::continueAfterCurrentTrack()
{
    const int next = repeatMode() == RepeatMode::One ? activeQueueIndex_ : followingIndex(activeQueueIndex_);
    if (next >= 0) startTrackAt(next);
    else finishPlayback();
}

bool MusicEngine::endedEarly()
{
    const QString trackId = currentTrackId();
    // Without an id the track has left the queue, and nothing can be loaded again.
    if (trackId.isEmpty()) return false;
    if (EncodedTrackStreams::handles(urlStates_.value(trackId).url)) return !encodedStreams_.isComplete(trackId);
    if (!localPlayback_ || duration_ <= 0 || position_ >= duration_ - kEndToleranceSeconds) return false;
    // A track that ends at the same place again is shorter than its duration says.
    const bool sameEnd = earlyEnd_ && std::abs(*earlyEnd_ - position_) < kEndToleranceSeconds;
    earlyEnd_ = position_;
    return !sameEnd;
}

void MusicEngine::interrupted(MusicRecovery::Cause cause, double position)
{
    const QString trackId = currentTrackId();
    if (playsForParty()) {
        // The server gives the party's streams to its members in turn, so asking again at once does not help.
        const auto refusal = encodedStreams_.failure(trackId);
        const QString reason = refusal ? refusalReason(refusal->json.object()) : QString();
        if (!reason.isEmpty()) return fail(QStringLiteral("The track could not be played."), reason);
    }
    const std::optional<qint64> expiresAtMs = urlStates_.take(trackId).expiresAtMs;
    urlExpired_ = expiresAtMs && *expiresAtMs <= clock_().toMSecsSinceEpoch();
    if (!localPlayback_) {
        retrySource(position, QStringLiteral("The track could not be played."));
        return;
    }
    encodedStreams_.forget(trackId);
    ++playGeneration_;
    ++prefetchGeneration_;
    releaseBackend();
    position_ = position;
    state_ = paused_ ? QStringLiteral("paused") : QStringLiteral("loading");
    emit positionChanged();
    emit stateChanged();
    recovery_.interrupted(cause, position);
    if (paused_) recovery_.pause();
    updateStallTimer();
}

void MusicEngine::retrySource(double position, const QString &message)
{
    if (retriedAt_ && position <= *retriedAt_ + kRecoveredAfterSeconds) {
        fail(message);
        return;
    }
    retriedAt_ = position;
    const QString trackId = currentTrackId();
    if (!urlExpired_) refusedSources_.insert(trackId);
    encodedStreams_.forget(trackId);
    loadCurrentTrack(position);
}

void MusicEngine::onRecoveryGaveUp()
{
    fail(QStringLiteral("Playback was interrupted and could not reconnect. Press play to try again."));
}

void MusicEngine::updateStallTimer()
{
    const bool waiting = localPlayback_ && !radioActive_ && !paused_ && !recovery_.isActive()
        && (state_ == QStringLiteral("loading")
            || (state_ == QStringLiteral("playing")
                && propertyCache_.value(QStringLiteral("paused-for-cache")).toBool()));
    if (!waiting) stallTimer_.stop();
    else if (!stallTimer_.isActive()) stallTimer_.start(recoveryTiming_.stepMs);
}

void MusicEngine::recordPlay()
{
    if (!playUnrecorded_ || paused_ || !api_) return;
    playUnrecorded_ = false;
    const QVariantMap track = currentTrack();
    QJsonObject body{
        {QStringLiteral("songId"), track.value(QStringLiteral("publicId")).toString()},
        {QStringLiteral("platform"), localPlayback_ ? QStringLiteral("desktop") : QStringLiteral("tv")},
        {QStringLiteral("player"), QStringLiteral("baander-qt")},
    };
    const QString albumId = track.value(QStringLiteral("albumId"), track.value(QStringLiteral("albumPublicId"))).toString();
    if (!albumId.isEmpty()) body.insert(QStringLiteral("albumId"), albumId);
    api_->postJson(QStringLiteral("/api/activity/play"), body, [](const core::ApiResponse &response) {
        if (!response.ok) qWarning().noquote() << "The play could not be recorded:" << response.error;
    });
}

void MusicEngine::releaseBackend()
{
    entries_.clear();
    upcoming_.clear();
    currentEntry_ = -1;
    currentEntryLoaded_ = false;
    if (mainBackend_ && initializedBackends_.contains(mainBackend_.get())) mainBackend_->stop();
}

void MusicEngine::onBackendPosition(MediaBackend *backend, double position)
{
    if (backend != mainBackend_.get() || !std::isfinite(position)) return;
    // Until mpv opens the current track, its positions are the previous one's.
    if (!radioActive_ && !currentEntryLoaded_) return;
    position_ = std::max(0.0, position);
    positionAge_.start();
    emit positionChanged();
    if (recovery_.isActive() && position_ > recovery_.position() + kRecoveredAfterSeconds) recovery_.cancel();
    maybeStartCrossfade();
}

void MusicEngine::onBackendDuration(MediaBackend *backend, double duration)
{
    if (backend != mainBackend_.get() || !std::isfinite(duration)) return;
    // A running encode has no duration, so the catalogue's stays.
    if (!radioActive_ && (currentEntry_ < 0 || duration <= 0)) return;
    duration_ = std::max(0.0, duration);
    emit durationChanged();
    maybeStartCrossfade();
}

void MusicEngine::onBackendPause(MediaBackend *backend, bool paused)
{
    if (backend != mainBackend_.get() || paused_ == paused) return;
    // A load holds mpv paused for a moment, which is not the listener's pause.
    if (!radioActive_ && !currentEntryLoaded_) return;
    paused_ = paused;
    if (state_ == QStringLiteral("playing") || state_ == QStringLiteral("paused") || state_ == QStringLiteral("loading")) {
        state_ = paused ? QStringLiteral("paused") : QStringLiteral("playing");
        emit stateChanged();
    }
    emit pausedChanged();
    updateStallTimer();
    updateBitPerfectState();
}

void MusicEngine::onBackendRestarted(MediaBackend *backend)
{
    // Until mpv opens the current track, it is the previous one that plays on.
    if (backend != mainBackend_.get() || !currentEntryLoaded_ || !seeking_) return;
    seeking_ = false;
    emit playbackSettled();
}

void MusicEngine::onBackendFileLoaded(MediaBackend *backend, qint64 entryId)
{
    if (backend != mainBackend_.get() || !entries_.contains(entryId)) return;
    if (!radioActive_) {
        if (entryId != currentEntry_) {
            if (entries_.value(entryId) < 0) {
                // The track left the queue just as mpv moved on to it.
                continueAfterCurrentTrack();
                return;
            }
            adoptEntry(entryId);
        }
        currentEntryLoaded_ = true;
    }
    state_ = paused_ ? QStringLiteral("paused") : QStringLiteral("playing");
    emit stateChanged();
    updateStallTimer();
    updateBitPerfectState();
    if (radioActive_) return;
    recordPlay();
    requestMeasurementFor(activeQueueIndex_);
    measureAhead();
    extendPlaylist();
}

void MusicEngine::onBackendEndFile(MediaBackend *backend, const QString &reason, qint64 entryId)
{
    const bool noOutput = reason == QStringLiteral("no-output");
    const bool failed = noOutput || reason == QStringLiteral("error");
    if (backend != mainBackend_.get()) {
        // The current track plays to its end, and the failed one is tried again after it.
        if (crossfadeActive_ && failed) cancelCrossfade();
        return;
    }
    // Any other reason answers a command of the engine.
    if (!entries_.contains(entryId) || (!failed && reason != QStringLiteral("eof"))) return;
    // No other version of the track would sound either.
    if (noOutput) return fail(QStringLiteral("No sound output could be opened. Check the audio output, then press play."));
    if (radioActive_) {
        fail(failed ? QStringLiteral("The radio stream could not be played.")
                    : QStringLiteral("The radio stream ended."));
        return;
    }
    if (crossfadeActive_) return;
    if (entryId != currentEntry_) {
        // A prefetched entry that ends before it was loaded has failed.
        if (entries_.value(entryId) < 0) return;
        adoptEntry(entryId);
    }
    if (failed) {
        interrupted(MusicRecovery::Cause::Failure, position_);
        return;
    }
    if (endedEarly()) {
        interrupted(encodedStreams_.failure(currentTrackId()) ? MusicRecovery::Cause::Failure
                                                              : MusicRecovery::Cause::Stall, position_);
        return;
    }
    if (upcoming_.isEmpty()) continueAfterCurrentTrack();
}

void MusicEngine::onBackendProperty(MediaBackend *backend, const QString &name, const QVariant &value)
{
    if (backend != mainBackend_.get()) return;
    if (name == kAudioDeviceList) {
        if (value.isValid()) audioOutputs_.setDevices(value.toList(), kAudioDriver);
        return;
    }
    propertyCache_.insert(name, value);
    if (name == QStringLiteral("audio-params")) {
        const QVariantMap map = mapValue(value);
        const double rate = numberFromMap(map, {QStringLiteral("samplerate"), QStringLiteral("sample-rate")});
        if (rate >= 8000 && rate <= 384000 && std::abs(rate - sampleRate_) > 0.5
            && !loudnessCache_.measurement(currentTrackId())) {
            sampleRate_ = rate;
            if (processingRequested()) applyProcessingGraph();
        }
    }
    if (name == QStringLiteral("paused-for-cache")) updateStallTimer();
    if (name == QStringLiteral("audio-params") || name == QStringLiteral("audio-out-params")
        || name == QStringLiteral("volume") || name == QStringLiteral("mute")
        || name == QStringLiteral("replaygain") || name == QStringLiteral("audio-exclusive")) {
        updateBitPerfectState();
    }
}

void MusicEngine::maybeStartCrossfade()
{
    if (!playerPreferences_.crossfadeEnabled || crossfadeActive_ || crossfadeStartedForTrack_
        || repeatMode() == RepeatMode::One || state_ != QStringLiteral("playing") || !currentEntryLoaded_
        || radioActive_ || duration_ <= 0) {
        return;
    }
    const double fade = std::min(playerPreferences_.crossfadeDuration, duration_);
    if (fade <= 0) return;
    const double remaining = duration_ - position_;
    if (remaining > fade + 1e-6) return;
    const int next = followingIndex(activeQueueIndex_);
    if (next < 0) return;
    crossfadeStartedForTrack_ = true;
    resolveUrl(trackIdAt(next), [this, generation = playGeneration_, next](const ResolvedUrl &resolved) {
        if (generation != playGeneration_ || !crossfadeStartedForTrack_ || resolved.url.isEmpty()) return;
        startCrossfade(next, resolved.url);
    });
}

void MusicEngine::startCrossfade(int nextIndex, const QString &url)
{
    if (crossfadeActive_) return;
    if (!playerPreferences_.crossfadeEnabled || state_ != QStringLiteral("playing")
        || nextIndex != followingIndex(activeQueueIndex_)) {
        crossfadeStartedForTrack_ = false;
        return;
    }
    if (!ensureSecondaryBackend(&errorMessage_)) {
        crossfadeStartedForTrack_ = false;
        return;
    }
    const FilterGraph targetGraph = graphForTrack(trackIdAt(nextIndex), sampleRate_);
    QMap<QString, QString> options = musicOptions(false);
    options.insert(QStringLiteral("audio-exclusive"), QStringLiteral("no"));
    options.insert(QStringLiteral("af"), targetGraph.mpvAudioFilter);
    if (!initializedBackends_.contains(secondaryBackend_.get())) {
        if (!initializeBackend(secondaryBackend_.get(), options, &errorMessage_)) {
            crossfadeStartedForTrack_ = false;
            return;
        }
    }
    secondaryBackend_->setPropertyString(QStringLiteral("mute"), muted() ? QStringLiteral("yes") : QStringLiteral("no"));
    secondaryBackend_->setPropertyString(QStringLiteral("audio-exclusive"), QStringLiteral("no"));
    secondaryBackend_->setPropertyString(QStringLiteral("af"), targetGraph.mpvAudioFilter);
    setBackendVolume(secondaryBackend_.get(), 0);
    if (!secondaryBackend_->load(url, 0, false)) {
        crossfadeStartedForTrack_ = false;
        return;
    }
    setBackendVolume(mainBackend_.get(), playbackVolumePercent());
    crossfadeActive_ = true;
    crossfadeTargetIndex_ = nextIndex;
    crossfadeStart_ = clock_();
    crossfadeFadeSeconds_ = std::min(playerPreferences_.crossfadeDuration,
                                     duration_ > 0 ? duration_ : playerPreferences_.crossfadeDuration);
    if (crossfadeFadeSeconds_ <= 0) crossfadeFadeSeconds_ = 0.001;
    crossfadeProgress_ = 0;
    crossfadeEqualizer_ = EqualizerState(targetGraph);
    emit crossfadeActiveChanged();
    emit crossfadeProgressChanged();
    crossfadeTimer_.start();
}

void MusicEngine::tickCrossfade()
{
    if (!crossfadeActive_) return;
    const qint64 elapsedMs = std::max<qint64>(0, crossfadeStart_.msecsTo(clock_()));
    const double durationMs = crossfadeFadeSeconds_ * 1000.0;
    const double progress = durationMs > 0 ? std::clamp(static_cast<double>(elapsedMs) / durationMs, 0.0, 1.0) : 1.0;
    crossfadeProgress_ = progress;
    emit crossfadeProgressChanged();
    applyCrossfadeVolumes(progress);
    if (progress >= 1.0) finishCrossfade();
}

void MusicEngine::applyCrossfadeVolumes(double progress)
{
    const double percent = playbackVolumePercent();
    if (mainBackend_) setBackendVolume(mainBackend_.get(), percent * (1.0 - progress));
    if (secondaryBackend_) setBackendVolume(secondaryBackend_.get(), percent * progress);
}

void MusicEngine::finishCrossfade()
{
    if (!crossfadeActive_) return;
    crossfadeTimer_.stop();
    crossfadeActive_ = false;
    crossfadeProgress_ = 1.0;
    emit crossfadeProgressChanged();
    MediaBackend *oldMain = mainBackend_.get();
    std::swap(mainBackend_, secondaryBackend_);
    if (oldMain != nullptr) oldMain->stop();
    setBackendVolume(mainBackend_.get(), playbackVolumePercent());
    if (oldMain != nullptr) setBackendVolume(oldMain, playbackVolumePercent());
    activeQueueIndex_ = crossfadeTargetIndex_;
    crossfadeTargetIndex_ = -1;
    crossfadeProgress_ = 0;
    crossfadeStartedForTrack_ = false;
    currentEntry_ = mainBackend_->lastEntryId();
    currentEntryLoaded_ = true;
    seeking_ = false;
    entries_ = {{currentEntry_, activeQueueIndex_}};
    upcoming_.clear();
    ++prefetchGeneration_;
    playUnrecorded_ = true;
    retriedAt_.reset();
    earlyEnd_.reset();
    position_ = std::max(0.0, mainBackend_->position());
    duration_ = mainBackend_->duration() > 0 ? mainBackend_->duration() : queuedDuration(activeQueueIndex_);
    paused_ = false;
    state_ = QStringLiteral("playing");
    equalizer_ = crossfadeEqualizer_;
    audioFilter_ = equalizer_.filter;
    audioExclusiveApplied_ = false;
    syncQueueIndex(activeQueueIndex_);
    emit currentTrackChanged();
    emit positionChanged();
    emit durationChanged();
    emit pausedChanged();
    emit stateChanged();
    emit crossfadeActiveChanged();
    emit crossfadeProgressChanged();
    applyProcessingGraph();
    recordPlay();
    requestMeasurementFor(activeQueueIndex_);
    measureAhead();
    updateBitPerfectState();
}

void MusicEngine::cancelCrossfade()
{
    if (!crossfadeActive_ && !crossfadeTimer_.isActive()) return;
    crossfadeTimer_.stop();
    if (secondaryBackend_) {
        secondaryBackend_->stop();
        setBackendVolume(secondaryBackend_.get(), playbackVolumePercent());
    }
    setBackendVolume(mainBackend_.get(), playbackVolumePercent());
    crossfadeActive_ = false;
    crossfadeProgress_ = 0;
    crossfadeTargetIndex_ = -1;
    emit crossfadeActiveChanged();
    emit crossfadeProgressChanged();
}

double MusicEngine::playbackVolumePercent() const
{
    return std::clamp(playbackVolume_, 0.0, 1.0) * 100.0;
}

void MusicEngine::setVolume(double volume)
{
    if (std::isfinite(volume) && !offered(IntentAction::Volume, volume)) applyVolume(volume);
}

void MusicEngine::applyVolume(double volume)
{
    const double clamped = std::clamp(volume, 0.0, 1.0);
    if (std::abs(playbackVolume_ - clamped) < 1e-9) return;
    playbackVolume_ = clamped;
    if (localPlayback_ && playerPreferences_.volume != clamped) {
        playerPreferences_.volume = clamped;
        preferencesSync_.change(playerPreferences_.toPayload());
        queueStore_.saveLater();
    }
    if (crossfadeActive_) applyCrossfadeVolumes(crossfadeProgress_);
    else if (mainBackend_) setBackendVolume(mainBackend_.get(), playbackVolumePercent());
    emit volumeChanged();
    if (audioPreferences_.loudnessContourEnabled) applyProcessingGraph();
    updateBitPerfectState();
}

void MusicEngine::setBackendVolume(MediaBackend *backend, double volume)
{
    if (backend == nullptr) return;
    const double clamped = std::clamp(volume, 0.0, 100.0);
    backend->setPropertyString(QStringLiteral("volume"), QString::number(clamped, 'f', 4));
}

bool MusicEngine::insertAfterCurrent(const QVariantList &tracks)
{
    if (queue_ == nullptr) return false;
    QVariantList filtered;
    for (const QVariant &value : tracks) {
        const QVariantMap track = mapValue(value);
        if (track.isEmpty()) continue;
        if (track.contains(QStringLiteral("available")) && !track.value(QStringLiteral("available")).toBool()) {
            continue;
        }
        if (track.value(QStringLiteral("publicId")).toString().isEmpty()) continue;
        filtered.append(track);
    }
    if (filtered.isEmpty()) return false;
    const QVariantList current = queue_->queue();
    if (current.isEmpty()) return applyQueueEdit(filtered, 0);
    int index = queue_->currentIndex();
    if (index < 0 || index >= current.size()) index = current.size() - 1;
    QVariantList next = current.mid(0, index + 1);
    next.append(filtered);
    next.append(current.mid(index + 1));
    return applyQueueEdit(next, index);
}

bool MusicEngine::addToQueue(const QVariantList &tracks)
{
    if (queue_ == nullptr) return false;
    const QVariantList current = queue_->queue();
    QSet<QString> existing;
    for (const QVariant &value : current) {
        const QString id = mapValue(value).value(QStringLiteral("publicId")).toString();
        if (!id.isEmpty()) existing.insert(id);
    }
    QVariantList filtered;
    for (const QVariant &value : tracks) {
        const QVariantMap track = mapValue(value);
        if (track.isEmpty()) continue;
        if (track.contains(QStringLiteral("available")) && !track.value(QStringLiteral("available")).toBool()) {
            continue;
        }
        const QString id = track.value(QStringLiteral("publicId")).toString();
        if (id.isEmpty() || existing.contains(id)) continue;
        existing.insert(id);
        filtered.append(track);
    }
    if (filtered.isEmpty()) return true;
    if (current.isEmpty()) return applyQueueEdit(filtered, 0);
    int index = queue_->currentIndex();
    if (index < 0 || index >= current.size()) index = 0;
    QVariantList next = current;
    next.append(filtered);
    return applyQueueEdit(next, index);
}

bool MusicEngine::applyQueueEdit(const QVariantList &tracks, int currentIndex)
{
    if (queue_ == nullptr) return false;
    if (offeredQueue(IntentAction::Queue, tracks, currentIndex)) return true;
    const QString activeId = trackIdAt(activeQueueIndex_);
    const QString fadingInId = crossfadeActive_ ? trackIdAt(crossfadeTargetIndex_) : QString();
    applyingQueueEdit_ = true;
    const bool replaced = queue_->replaceQueue(tracks, currentIndex);
    applyingQueueEdit_ = false;
    if (!replaced) return false;
    reshuffle();
    if (!activeId.isEmpty()) {
        activeQueueIndex_ = trackIdAt(currentIndex) == activeId ? currentIndex : [&tracks, &activeId] {
            const auto it = std::ranges::find_if(tracks, [&activeId](const QVariant &track) {
                return track.toMap().value(QStringLiteral("publicId")).toString() == activeId;
            });
            return it == tracks.end() ? -1 : static_cast<int>(it - tracks.begin());
        }();
        // The numbers of the other entries refer to the old queue.
        for (int &index : entries_) index = -1;
        if (currentEntry_ >= 0) entries_.insert(currentEntry_, activeQueueIndex_);
        if (crossfadeActive_) {
            crossfadeTargetIndex_ = followingIndex(activeQueueIndex_);
            if (trackIdAt(crossfadeTargetIndex_) != fadingInId) {
                cancelCrossfade();
                crossfadeStartedForTrack_ = false;
            }
        }
        replanPlaylist();
    }
    emit currentTrackChanged();
    return true;
}

bool MusicEngine::removeFromQueue(int index)
{
    if (queue_ == nullptr || index < 0 || index >= queue_->queue().size()) return false;
    QVariantList tracks = queue_->queue();
    tracks.removeAt(index);
    if (tracks.isEmpty()) {
        clearQueue();
        return true;
    }
    const int current = queue_->currentIndex();
    if (index != current || playsForParty()) {
        return applyQueueEdit(tracks, std::min(index < current ? current - 1 : current, static_cast<int>(tracks.size()) - 1));
    }
    if (offeredQueue(IntentAction::Load, tracks, std::min(index, static_cast<int>(tracks.size()) - 1), true)) return true;
    const bool playing = !radioActive_ && !paused_
        && (state_ == QStringLiteral("playing") || state_ == QStringLiteral("loading"));
    if (!radioActive_) stop();
    if (!applyQueueEdit(tracks, std::min(index, static_cast<int>(tracks.size()) - 1))) return false;
    if (!playing) return true;
    const auto available = std::find_if(tracks.cbegin() + queue_->currentIndex(), tracks.cend(), isAvailable);
    const auto next = available != tracks.cend() ? available : std::ranges::find_if(std::as_const(tracks), isAvailable);
    if (next != tracks.cend()) startTrackAt(static_cast<int>(next - tracks.cbegin()));
    return true;
}

bool MusicEngine::moveInQueue(int from, int to)
{
    if (queue_ == nullptr) return false;
    QVariantList tracks = queue_->queue();
    if (from == to || from < 0 || to < 0 || from >= tracks.size() || to >= tracks.size()) return false;
    tracks.move(from, to);
    const int current = queue_->currentIndex();
    const int moved = from == current ? to
        : from < current && to >= current ? current - 1
        : from > current && to <= current ? current + 1
                                          : current;
    return applyQueueEdit(tracks, moved);
}

void MusicEngine::clearQueue()
{
    if (queue_ != nullptr && !offeredQueue(IntentAction::Queue, {}, 0)) queue_->clear();
}

bool MusicEngine::offered(IntentAction action, double value, std::optional<int> index) const
{
    if (!authority_ || radioActive_) return false;
    core::PlaybackIntent intent;
    intent.action = action;
    intent.value = value;
    if (queue_ != nullptr) {
        intent.tracks = queue_->queue();
        intent.index = index.value_or(queue_->currentIndex());
    }
    return authority_->offer(intent);
}

bool MusicEngine::offeredQueue(IntentAction action, const QVariantList &tracks, int index, bool keepState) const
{
    if (!authority_ || radioActive_) return false;
    core::PlaybackIntent intent;
    intent.action = action;
    intent.tracks = tracks;
    intent.index = index;
    intent.keepState = keepState;
    if (index >= 0 && index < tracks.size()) {
        intent.media = {
            {QStringLiteral("kind"), QStringLiteral("song")},
            {QStringLiteral("publicId"), tracks.at(index).toMap().value(QStringLiteral("publicId")).toString()},
        };
    }
    return authority_->offer(intent);
}

void MusicEngine::showQueue(const QVariantList &tracks, int index)
{
    const auto ids = [](const QVariantList &list) {
        QStringList result;
        for (const QVariant &track : list) result.append(track.toMap().value(QStringLiteral("publicId")).toString());
        return result;
    };
    const bool sameQueue = ids(queue_->queue()) == ids(tracks);
    applyingQueueEdit_ = true;
    // Another queue did not come from the playlist or album this one is named after.
    if (sameQueue) queue_->replaceQueue(tracks, index);
    else queue_->restore({}, {}, tracks, index);
    applyingQueueEdit_ = false;
    if (!sameQueue) reshuffle();
}

bool MusicEngine::startQueue(const QVariantList &tracks, int index, double position, bool paused)
{
    if (queue_ == nullptr || index < 0 || index >= tracks.size()) return false;
    showQueue(tracks, index);
    startTrackAt(index, position, paused);
    if (paused) syncQueuePlaying(false);
    // A track that goes on from another device was recorded there.
    if (position > 0) playUnrecorded_ = false;
    return true;
}

void MusicEngine::mirrorQueue(const QVariantList &tracks, int index, bool playing)
{
    if (queue_ == nullptr) return;
    queueStore_.hold();
    showQueue(tracks, index);
    syncQueuePlaying(playing);
    emit currentTrackChanged();
}

void MusicEngine::endMirror(bool keepShown)
{
    applyingQueueEdit_ = true;
    queueStore_.release(keepShown);
    applyingQueueEdit_ = false;
    if (!keepShown) reshuffle();
    if (state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")) syncQueuePlaying(false);
    emit currentTrackChanged();
}

void MusicEngine::dropStart()
{
    if (queue_ == nullptr) return;
    applyingQueueEdit_ = true;
    queue_->undoStart();
    applyingQueueEdit_ = false;
}

void MusicEngine::fail(const QString &message, const QString &reason)
{
    ++playGeneration_;
    ++prefetchGeneration_;
    releaseBackend();
    errorMessage_ = message;
    errorReason_ = reason;
    state_ = QStringLiteral("error");
    paused_ = false;
    // One that gave up keeps the position for the next play().
    if (recovery_.isWorking()) recovery_.cancel();
    updateStallTimer();
    emit stateChanged();
    emit pausedChanged();
    emit errorOccurred(message);
    updateBitPerfectState();
}

void MusicEngine::finishPlayback()
{
    cancelCrossfade();
    recovery_.cancel();
    releaseBackend();
    state_ = QStringLiteral("idle");
    paused_ = false;
    // The party still stands at the end of its track.
    position_ = playsForParty() ? duration_ : 0;
    updateStallTimer();
    emit stateChanged();
    emit pausedChanged();
    emit positionChanged();
    syncQueuePlaying(false);
    updateBitPerfectState();
    emit playbackFinished();
}

void MusicEngine::play()
{
    if (offered(IntentAction::Play)) return;
    if (paused_) {
        resume();
        return;
    }
    if (radioActive_ || queue_ == nullptr || !queue_->hasQueue()) return;
    if (state_ != QStringLiteral("idle") && state_ != QStringLiteral("error")) return;
    if (recovery_.isActive()) {
        recovery_.resume();
        return;
    }
    startTrackAt(queue_->currentIndex());
}

bool MusicEngine::playRadioStream(const QString &url, const QString &title, const QString &stationId,
                                  const QString &artworkUrl)
{
    if (url.trimmed().isEmpty()) {
        fail(QStringLiteral("The radio station has no stream URL."));
        return false;
    }
    core::PlaybackIntent intent;
    intent.action = IntentAction::Load;
    intent.title = title;
    intent.start = [self = QPointer(this), url, title, stationId, artworkUrl] {
        if (self) self->playRadioStream(url, title, stationId, artworkUrl);
    };
    if (authority_ && authority_->offer(intent)) return true;
    cancelCrossfade();
    leaveParty();
    recovery_.cancel();
    const int generation = ++playGeneration_;
    ++prefetchGeneration_;
    radioActive_ = true;
    radioStationId_ = stationId;
    radioTitle_ = title.trimmed().isEmpty() ? url : title.trimmed();
    radioArtworkUrl_ = artworkUrl;
    radioStreamUrl_ = url;
    activeQueueIndex_ = -1;
    entries_.clear();
    upcoming_.clear();
    currentEntry_ = -1;
    currentEntryLoaded_ = false;
    errorMessage_.clear();
    paused_ = false;
    position_ = 0;
    duration_ = 0;
    state_ = QStringLiteral("loading");
    emit currentTrackChanged();
    emit positionChanged();
    emit durationChanged();
    emit pausedChanged();
    emit stateChanged();
    if (!ensureMainBackend(&errorMessage_)) {
        fail(errorMessage_.isEmpty() ? QStringLiteral("The playback backend could not be initialized.")
                                     : errorMessage_);
        return false;
    }
    if (generation != playGeneration_) return false;
    readAudioDevices();
    applyProcessingGraph(true);
    if (generation != playGeneration_) return false;
    if (!mainBackend_->load(url, 0, false)) {
        fail(QStringLiteral("The radio stream could not be played."));
        return false;
    }
    entries_.insert(mainBackend_->lastEntryId(), -1);
    syncQueuePlaying(false);
    return true;
}

void MusicEngine::stopRadioStream()
{
    stop();
}

void MusicEngine::playAt(int index)
{
    if (queue_ != nullptr && offeredQueue(IntentAction::Load, queue_->queue(), index)) return;
    startTrackAt(index);
}

void MusicEngine::pause()
{
    if (offered(IntentAction::Pause)) return;
    if (paused_ || (state_ != QStringLiteral("playing") && state_ != QStringLiteral("loading"))) return;
    paused_ = true;
    state_ = QStringLiteral("paused");
    if (mainBackend_) mainBackend_->setPaused(true);
    if (crossfadeActive_ && secondaryBackend_) secondaryBackend_->setPaused(true);
    recovery_.pause();
    updateStallTimer();
    emit pausedChanged();
    emit stateChanged();
    updateBitPerfectState();
}

void MusicEngine::resume()
{
    if (offered(IntentAction::Play)) return;
    if (!paused_) return;
    paused_ = false;
    emit pausedChanged();
    if (recovery_.isActive()) {
        recovery_.resume();
        return;
    }
    state_ = radioActive_ || currentEntryLoaded_ ? QStringLiteral("playing") : QStringLiteral("loading");
    if (mainBackend_ && (radioActive_ || currentEntry_ >= 0)) mainBackend_->setPaused(false);
    if (crossfadeActive_ && secondaryBackend_) secondaryBackend_->setPaused(false);
    updateStallTimer();
    emit stateChanged();
    if (currentEntryLoaded_) recordPlay();
    updateBitPerfectState();
}

void MusicEngine::togglePause()
{
    if (offered(IntentAction::TogglePause)) return;
    if (state_ == QStringLiteral("playing") || state_ == QStringLiteral("loading")) pause();
    else play();
}

void MusicEngine::next()
{
    if (radioActive_ || queue_ == nullptr || (!queue_->hasQueue() && !playsForParty())) return;
    const int index = followingIndex(queue_->currentIndex());
    if (offered(IntentAction::Next, 0, index) || playsForParty()) return;
    if (index >= 0) startTrackAt(index);
    else if (localPlayback_) pause();
}

void MusicEngine::previous()
{
    if (radioActive_ || queue_ == nullptr || (!queue_->hasQueue() && !playsForParty())) return;
    if (offered(IntentAction::Previous, 0, previousIndex(queue_->queue(), queue_->currentIndex())) || playsForParty()) return;
    if (localPlayback_ && position_ > kRestartAfterSeconds) {
        seek(0);
        return;
    }
    // Only local playback goes from the first track to the last.
    if (!localPlayback_ && queue_->currentIndex() <= 0) return;
    const int index = previousIndex(queue_->queue(), queue_->currentIndex());
    if (index >= 0) startTrackAt(index);
}

void MusicEngine::stop()
{
    cancelCrossfade();
    ++playGeneration_;
    ++prefetchGeneration_;
    leaveRadio();
    leaveParty();
    ownTrack_.reset();
    recovery_.cancel();
    state_ = QStringLiteral("idle");
    activeQueueIndex_ = -1;
    releaseBackend();
    if (secondaryBackend_) secondaryBackend_->stop();
    updateStallTimer();
    paused_ = false;
    position_ = 0;
    duration_ = 0;
    errorMessage_.clear();
    errorReason_.clear();
    emit currentTrackChanged();
    emit positionChanged();
    emit durationChanged();
    emit pausedChanged();
    emit stateChanged();
    syncQueuePlaying(false);
    updateBitPerfectState();
}

void MusicEngine::seek(double seconds)
{
    if (std::isfinite(seconds) && offered(IntentAction::Seek, seconds)) return;
    if (currentTrackId().isEmpty() || !std::isfinite(seconds)) return;
    if (state_ == QStringLiteral("idle") || (state_ == QStringLiteral("error") && !recovery_.isActive())) return;
    const double target = duration_ > 0 ? std::clamp(seconds, 0.0, duration_) : std::max(0.0, seconds);
    cancelCrossfade();
    crossfadeStartedForTrack_ = false;
    position_ = target;
    emit positionChanged();
    if (recovery_.moveTo(target)) return;
    const QString trackId = currentTrackId();
    const bool encoded = EncodedTrackStreams::handles(urlStates_.value(trackId).url);
    // mpv finds a position in an encoded track only once the whole of it has arrived.
    if (!currentEntryLoaded_ || (encoded && !encodedStreams_.isComplete(trackId))) {
        loadCurrentTrack(target);
    } else {
        renewFilters();
        seeking_ = true;
        mainBackend_->seek(target);
    }
}

} // namespace baander::playback

#include "music_engine.moc"
