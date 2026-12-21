#include "playback/music_engine.h"

#include "playback/media_delivery.h"
#include "playback/mpv_player.h"

#include <QJsonDocument>
#include <QJsonObject>
#include <QMetaObject>
#include <QTimer>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

constexpr int kCrossfadeTimerMs = 20;
constexpr int kPrefetchAhead = 2;

QString topologyKey(const FilterGraph &graph)
{
    if (!graph.liveVolumeControllable) return graph.lavfi;
    const qsizetype comma = graph.lavfi.indexOf(QLatin1Char(','));
    return QStringLiteral("volume=*") + (comma >= 0 ? graph.lavfi.mid(comma) : QString());
}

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

void MusicEngine::setAudioOutput(const QString &ao, const QString &device)
{
    audioOutputAo_ = ao;
    audioOutputDevice_ = device;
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

void MusicEngine::setAudioPreferences(const MusicAudioPreferences &preferences)
{
    if (audioPreferences_ == preferences) return;
    audioPreferences_ = preferences;
    emit preferencesChanged();
    applyOutputMode();
    applyProcessingGraph(false, true);
    emit normalizationGainChanged();
    updateBitPerfectState();
}

void MusicEngine::setPlayerPreferences(const PlayerPreferences &preferences)
{
    if (playerPreferences_ == preferences) return;
    const bool crossfadeWasEnabled = playerPreferences_.crossfadeEnabled;
    playerPreferences_ = preferences;
    emit preferencesChanged();
    if (!playerPreferences_.crossfadeEnabled && crossfadeWasEnabled) {
        cancelCrossfade();
    }
    applyOutputMode();
    applyProcessingGraph(false, true);
    updateBitPerfectState();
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
    api_->get(QStringLiteral("/api/user/player-preferences/"), [self](const core::ApiResponse &response) {
        if (!self) return;
        self->onPlayerPreferencesResponse(response);
    });
}

bool MusicEngine::applyAudioPreferencesPayload(const QVariantMap &payload)
{
    if (payload.isEmpty()) return false;
    setAudioPreferences(MusicAudioPreferences::fromPayload(QJsonObject::fromVariantMap(payload)));
    return true;
}

void MusicEngine::onAudioPreferencesResponse(const core::ApiResponse &response)
{
    audioPreferencesLoaded_ = true;
    if (response.ok && response.status == 200 && response.json.isObject()) {
        const QJsonObject payload = response.json.object().value(QStringLiteral("payload")).toObject();
        setAudioPreferences(MusicAudioPreferences::fromPayload(payload));
    }
    if (audioPreferencesLoaded_ && playerPreferencesLoaded_) emit preferencesLoaded();
}

void MusicEngine::onPlayerPreferencesResponse(const core::ApiResponse &response)
{
    playerPreferencesLoaded_ = true;
    if (response.ok && response.status == 200 && response.json.isObject()) {
        const QJsonObject payload = response.json.object().value(QStringLiteral("payload")).toObject();
        setPlayerPreferences(PlayerPreferences::fromPayload(payload));
    }
    if (audioPreferencesLoaded_ && playerPreferencesLoaded_) emit preferencesLoaded();
}

QString MusicEngine::currentTrackId() const
{
    if (radioActive_ || queue_ == nullptr || activeQueueIndex_ < 0) return {};
    const QVariantList tracks = queue_->queue();
    if (activeQueueIndex_ >= tracks.size()) return {};
    return tracks.at(activeQueueIndex_).toMap().value(QStringLiteral("publicId")).toString();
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
        radio.insert(QStringLiteral("isRadio"), true);
        radio.insert(QStringLiteral("stationId"), radioStationId_);
        return radio;
    }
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

FilterGraph MusicEngine::graphForTrack(int index, double sampleRate) const
{
    const std::optional<LoudnessMeasurement> measurement =
        [&]() -> std::optional<LoudnessMeasurement> {
            if (queue_ == nullptr || index < 0) return std::nullopt;
            const QVariantList tracks = queue_->queue();
            if (index >= tracks.size()) return std::nullopt;
            const QString id = tracks.at(index).toMap().value(QStringLiteral("publicId")).toString();
            if (id.isEmpty()) return std::nullopt;
            return loudnessCache_.measurement(id);
        }();
    double rate = sampleRate;
    if (measurement && measurement->sampleRate > 0) rate = measurement->sampleRate;
    return EqualizerChain::build(audioPreferences_, measurement, rate, playbackVolumePercent());
}

FilterGraph MusicEngine::currentGraph() const
{
    double rate = sampleRate_;
    if (queue_ != nullptr && activeQueueIndex_ >= 0) {
        const QVariantList tracks = queue_->queue();
        if (activeQueueIndex_ < tracks.size()) {
            const QString id = tracks.at(activeQueueIndex_).toMap().value(QStringLiteral("publicId")).toString();
            if (!id.isEmpty()) {
                if (const auto measurement = loudnessCache_.measurement(id); measurement && measurement->sampleRate > 0) {
                    rate = measurement->sampleRate;
                }
            }
        }
    }
    return graphForTrack(activeQueueIndex_, rate);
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
    options.insert(QStringLiteral("gapless-audio"), bitPerfect ? QStringLiteral("weak") : QStringLiteral("yes"));
    options.insert(QStringLiteral("audio-exclusive"), bitPerfect ? QStringLiteral("yes") : QStringLiteral("no"));
    options.insert(QStringLiteral("replaygain"), QStringLiteral("no"));
    options.insert(QStringLiteral("mute"), QStringLiteral("no"));
    options.insert(QStringLiteral("volume"), QString::number(playbackVolumePercent(), 'f', 4));
    if (!audioOutputAo_.isEmpty()) options.insert(QStringLiteral("ao"), audioOutputAo_);
    if (!audioOutputDevice_.isEmpty()) options.insert(QStringLiteral("audio-device"), audioOutputDevice_);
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
        QString backendError;
        if (!backend->initialize(options, &backendError)) {
            if (error != nullptr) {
                *error = backendError.isEmpty() ? QStringLiteral("The playback backend could not be initialized.") : backendError;
            }
            return false;
        }
        initializedBackends_.insert(backend);
        connectBackend(backend);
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
    const bool bitPerfect = !processingRequested();
    if (!initializeBackend(mainBackend_.get(), musicOptions(bitPerfect), error)) return false;
    setBackendVolume(mainBackend_.get(), playbackVolumePercent());
    const FilterGraph graph = currentGraph();
    if (bitPerfect) {
        appliedMpvFilter_.clear();
        appliedTopology_ = QString();
        appliedVolume_ = 1;
    } else {
        appliedMpvFilter_ = graph.mpvAudioFilter;
        appliedTopology_ = topologyKey(graph);
        appliedVolume_ = graph.volumeLinear;
    }
    audioExclusiveApplied_ = bitPerfect;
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
    connect(backend, &MediaBackend::fileLoaded, this,
            [this, backend] { onBackendFileLoaded(backend); });
    connect(backend, &MediaBackend::endFile, this,
            [this, backend](const QString &reason) { onBackendEndFile(backend, reason); });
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

void MusicEngine::applyProcessingGraph(bool forceProperty, bool allowCommand)
{
    const FilterGraph graph = currentGraph();
    normalizationGainDb_ = graph.normalizationGainDb;
    filterGraph_ = processingRequested() ? graph.lavfi : QString();
    emit audioProcessingChanged();
    emit normalizationGainChanged();

    if (!mainBackend_ || !initializedBackends_.contains(mainBackend_.get())) {
        updateBitPerfectState();
        return;
    }

    if (processingRequested()) {
        if (audioExclusiveApplied_) {
            mainBackend_->setPropertyString(QStringLiteral("audio-exclusive"), QStringLiteral("no"));
            mainBackend_->setPropertyString(QStringLiteral("gapless-audio"), QStringLiteral("yes"));
            audioExclusiveApplied_ = false;
        }
        const QString topology = topologyKey(graph);
        const bool sameTopology = !appliedMpvFilter_.isEmpty() && topology == appliedTopology_;
        if (!forceProperty && sameTopology && allowCommand && graph.liveVolumeControllable
            && std::abs(graph.volumeLinear - appliedVolume_) > 1e-9) {
            const bool updated = mainBackend_->command({
                QStringLiteral("af-command"), QStringLiteral("baander"), QStringLiteral("volume"),
                EqualizerChain::formatNumber(graph.volumeLinear), QStringLiteral("volume"),
            });
            if (updated) {
                appliedVolume_ = graph.volumeLinear;
                appliedMpvFilter_ = graph.mpvAudioFilter;
            } else {
                mainBackend_->setPropertyString(QStringLiteral("af"), graph.mpvAudioFilter);
                appliedMpvFilter_ = graph.mpvAudioFilter;
                appliedTopology_ = topology;
                appliedVolume_ = graph.volumeLinear;
            }
        } else if (forceProperty || graph.mpvAudioFilter != appliedMpvFilter_) {
            mainBackend_->setPropertyString(QStringLiteral("af"), graph.mpvAudioFilter);
            appliedMpvFilter_ = graph.mpvAudioFilter;
            appliedTopology_ = topology;
            appliedVolume_ = graph.volumeLinear;
        }
    } else {
        if (!audioExclusiveApplied_) {
            mainBackend_->setPropertyString(QStringLiteral("audio-exclusive"), QStringLiteral("yes"));
            mainBackend_->setPropertyString(QStringLiteral("gapless-audio"), QStringLiteral("weak"));
            audioExclusiveApplied_ = true;
        }
        if (!appliedMpvFilter_.isEmpty()) {
            mainBackend_->setPropertyString(QStringLiteral("af"), QString());
            appliedMpvFilter_.clear();
            appliedTopology_.clear();
            appliedVolume_ = 1.0;
        }
    }
    updateBitPerfectState();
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
    startTrackAt(0, 0, false);
}

void MusicEngine::onQueueChanged()
{
    if (applyingQueueEdit_) return;
    if (queue_ == nullptr || radioActive_) return;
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
    if (radioActive_ || syncingFromEngine_ || pendingPlaylistStart_ || queue_ == nullptr || !queue_->hasQueue()) return;
    const int index = queue_->currentIndex();
    if (index == activeQueueIndex_ && state_ != QStringLiteral("idle")
        && state_ != QStringLiteral("error")) {
        return;
    }
    startTrackAt(index, 0, !queue_->isPlaying());
}

void MusicEngine::onQueuePlayingChanged()
{
    if (applyingQueueEdit_) return;
    if (radioActive_ || syncingFromEngine_ || pendingPlaylistStart_ || queue_ == nullptr || !queue_->hasQueue()) return;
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

void MusicEngine::ensureUrlResolved(const QString &trackId,
                                    std::function<void(const QString &url, const QString &error)> callback)
{
    if (trackId.isEmpty()) {
        callback({}, QStringLiteral("The track has no public id."));
        return;
    }
    UrlState &state = urlStates_[trackId];
    if (!state.url.isEmpty()) {
        callback(state.url, {});
        return;
    }
    if (!state.error.isEmpty() && !state.resolving) {
        // Retry a failed lookup when the track is tried again.
        state.error.clear();
    }
    state.waiters.append(std::move(callback));
    if (state.resolving) return;
    state.resolving = true;
    if (api_ == nullptr) {
        state.resolving = false;
        state.error = QStringLiteral("No authenticated API client is available.");
        const auto waiters = std::move(state.waiters);
        state.waiters.clear();
        for (const auto &waiter : waiters) waiter({}, state.error);
        return;
    }
    MediaDeliveryRequest request;
    request.kind = QStringLiteral("track");
    request.id = trackId;
    DeliveryNegotiator negotiator(api_);
    QPointer<MusicEngine> self(this);
    negotiator.negotiate(request, DestinationCapabilities::tvBox(),
                         [self, trackId](const MediaDeliveryOutcome &outcome) {
        if (!self) return;
        auto it = self->urlStates_.find(trackId);
        if (it == self->urlStates_.end()) return;
        UrlState &entry = it.value();
        entry.resolving = false;
        QString url;
        QString error;
        if (!outcome.ok) {
            error = outcome.error.isEmpty() ? QStringLiteral("Track delivery failed.") : outcome.error;
        } else if (outcome.delivery.kind == DeliveryKind::Incompatible) {
            error = outcome.delivery.reason.isEmpty() ? QStringLiteral("This track is incompatible.")
                                                      : outcome.delivery.reason;
        } else if (outcome.delivery.kind == DeliveryKind::Encoded) {
            error = QStringLiteral("This track needs transcoding that the box does not play.");
        } else if (!outcome.delivery.hasPlayableUrl()) {
            error = QStringLiteral("The delivery answer carries no playable URL.");
        } else {
            url = outcome.delivery.url;
        }
        if (url.isEmpty()) {
            entry.error = error;
        } else {
            entry.url = url;
            entry.error.clear();
            emit self->trackReady(trackId);
        }
        const auto waiters = std::move(entry.waiters);
        entry.waiters.clear();
        for (const auto &waiter : waiters) waiter(url, error);
    });
}

void MusicEngine::requestMeasurementFor(int index)
{
    if (queue_ == nullptr || index < 0) return;
    const QVariantList tracks = queue_->queue();
    if (index >= tracks.size()) return;
    const QString trackId = tracks.at(index).toMap().value(QStringLiteral("publicId")).toString();
    if (trackId.isEmpty() || loudnessCache_.measurement(trackId)) return;
    ensureUrlResolved(trackId, [this, trackId](const QString &url, const QString &error) {
        if (url.isEmpty()) {
            Q_UNUSED(error);
            return;
        }
        requestMeasurement(trackId, url);
    });
}

void MusicEngine::requestMeasurement(const QString &trackId, const QString &url)
{
    if (trackId.isEmpty() || url.isEmpty() || !measurer_) return;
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
    if (measurement.sampleRate > 0 && measurement.sampleRate != sampleRate_) {
        sampleRate_ = measurement.sampleRate;
        applyProcessingGraph(false, true);
    } else {
        applyProcessingGraph(false, true);
    }
}

void MusicEngine::startTrackAt(int index, double startSeconds, bool paused)
{
    if (queue_ == nullptr) return;
    const QVariantList tracks = queue_->queue();
    if (index < 0 || index >= tracks.size()) return;
    cancelCrossfade();
    if (radioActive_) {
        radioActive_ = false;
        radioStationId_.clear();
        radioTitle_.clear();
        radioStreamUrl_.clear();
    }
    const int generation = ++playGeneration_;
    ++prefetchGeneration_;
    activeQueueIndex_ = index;
    crossfadeStartedForTrack_ = false;
    errorMessage_.clear();
    position_ = std::max(0.0, startSeconds);
    duration_ = 0;
    paused_ = paused;
    state_ = QStringLiteral("loading");
    mpvQueueIndices_.clear();
    nextFileLoadedSlot_ = 0;
    currentMpvSlot_ = 0;
    emit currentTrackChanged();
    emit positionChanged();
    emit durationChanged();
    emit pausedChanged();
    emit stateChanged();

    const QString trackId = tracks.at(index).toMap().value(QStringLiteral("publicId")).toString();
    if (trackId.isEmpty()) {
        fail(QStringLiteral("The queued track has no public id."));
        return;
    }
    sampleRate_ = 48000;
    if (const auto measurement = loudnessCache_.measurement(trackId); measurement && measurement->sampleRate > 0) {
        sampleRate_ = measurement->sampleRate;
    }
    ensureUrlResolved(trackId, [this, generation, index, trackId, startSeconds, paused](
                                   const QString &url, const QString &error) {
        if (generation != playGeneration_) return;
        if (url.isEmpty()) {
            fail(error.isEmpty() ? QStringLiteral("The track could not be resolved.") : error);
            return;
        }
        const QVariantList currentTracks = queue_ != nullptr ? queue_->queue() : QVariantList{};
        if (!playerPreferences_.crossfadeEnabled && index + 1 < currentTracks.size()) {
            const QString nextId = currentTracks.value(index + 1).toMap().value(QStringLiteral("publicId")).toString();
            if (!nextId.isEmpty()) {
                ensureUrlResolved(nextId, [this, generation, index, trackId, url, startSeconds, paused](
                                              const QString &, const QString &) {
                    if (generation != playGeneration_) return;
                    loadResolvedTrack(generation, index, trackId, url, startSeconds, paused);
                });
                return;
            }
        }
        loadResolvedTrack(generation, index, trackId, url, startSeconds, paused);
    });
}

void MusicEngine::loadResolvedTrack(int generation, int index, const QString &trackId,
                                    const QString &url, double startSeconds, bool paused)
{
    if (generation != playGeneration_) return;
    if (!ensureMainBackend(&errorMessage_)) {
        fail(errorMessage_.isEmpty() ? QStringLiteral("The playback backend could not be initialized.") : errorMessage_);
        return;
    }
    if (generation != playGeneration_) return;
    const int queueIndex = [this, index, trackId]() {
        if (queue_ != nullptr && activeQueueIndex_ >= 0 && activeQueueIndex_ < queue_->queue().size()) {
            const QString activeId = queue_->queue().at(activeQueueIndex_).toMap()
                                         .value(QStringLiteral("publicId")).toString();
            if (activeId == trackId) return activeQueueIndex_;
        }
        return index;
    }();
    mpvQueueIndices_ = {queueIndex};
    nextFileLoadedSlot_ = 0;
    currentMpvSlot_ = 0;
    sampleRate_ = 48000;
    if (const auto measurement = loudnessCache_.measurement(trackId); measurement && measurement->sampleRate > 0) {
        sampleRate_ = measurement->sampleRate;
    }
    applyOutputMode();
    applyProcessingGraph(true, false);
    if (generation != playGeneration_) return;
    const bool gapless = !playerPreferences_.crossfadeEnabled;
    if (gapless) {
        // Hold playback until the resolved next entries are in mpv's playlist so short
        // tracks cannot end before the prefetched entry arrives.
        if (!mainBackend_->load(url, startSeconds, true)) {
            fail(QStringLiteral("mpv could not load the track."));
            return;
        }
        requestMeasurement(trackId, url);
        prefetchFrom(queueIndex);
        if (!paused) mainBackend_->setPaused(false);
        return;
    }
    if (!mainBackend_->load(url, startSeconds, paused)) {
        fail(QStringLiteral("mpv could not load the track."));
        return;
    }
    requestMeasurement(trackId, url);
    prefetchFrom(queueIndex);
}

void MusicEngine::prefetchFrom(int index)
{
    if (queue_ == nullptr || index < 0) return;
    const QVariantList tracks = queue_->queue();
    const int generation = prefetchGeneration_;
    const bool crossfade = playerPreferences_.crossfadeEnabled;
    requestMeasurementFor(index);
    for (int ahead = 1; ahead <= kPrefetchAhead; ++ahead) {
        const int nextIndex = index + ahead;
        if (nextIndex >= tracks.size()) break;
        const QString trackId = tracks.at(nextIndex).toMap().value(QStringLiteral("publicId")).toString();
        if (trackId.isEmpty()) continue;
        requestMeasurementFor(nextIndex);
        if (crossfade) continue;
        ensureUrlResolved(trackId, [this, generation, index, nextIndex, trackId](const QString &url,
                                                                                 const QString &error) {
            Q_UNUSED(error);
            if (url.isEmpty() || generation != prefetchGeneration_) return;
            if (playerPreferences_.crossfadeEnabled) return;
            if (activeQueueIndex_ != index || state_ == QStringLiteral("idle")
                || state_ == QStringLiteral("error")) {
                return;
            }
            if (!mpvQueueIndices_.contains(nextIndex)) {
                appendToMpvPlaylist(nextIndex, url);
            }
        });
    }
}

void MusicEngine::appendToMpvPlaylist(int queueIndex, const QString &url)
{
    if (!mainBackend_ || url.isEmpty()) return;
    if (mainBackend_->command({QStringLiteral("loadfile"), url, QStringLiteral("append"),
                               QStringLiteral("-1"), loadfileOptions(0)})) {
        mpvQueueIndices_.append(queueIndex);
    }
}

void MusicEngine::onBackendPosition(MediaBackend *backend, double position)
{
    if (backend != mainBackend_.get()) return;
    if (!std::isfinite(position)) return;
    position_ = std::max(0.0, position);
    emit positionChanged();
    maybeStartCrossfade();
}

void MusicEngine::onBackendDuration(MediaBackend *backend, double duration)
{
    if (backend != mainBackend_.get()) return;
    if (!std::isfinite(duration)) return;
    duration_ = std::max(0.0, duration);
    emit durationChanged();
    maybeStartCrossfade();
}

void MusicEngine::onBackendPause(MediaBackend *backend, bool paused)
{
    if (backend != mainBackend_.get()) return;
    if (paused_ == paused) return;
    paused_ = paused;
    if (state_ == QStringLiteral("playing") || state_ == QStringLiteral("paused") || state_ == QStringLiteral("loading")) {
        state_ = paused ? QStringLiteral("paused") : QStringLiteral("playing");
        emit stateChanged();
    }
    emit pausedChanged();
    updateBitPerfectState();
}

void MusicEngine::onBackendFileLoaded(MediaBackend *backend)
{
    if (backend != mainBackend_.get()) return;
    if (radioActive_) {
        nextFileLoadedSlot_ = 1;
        currentMpvSlot_ = 0;
        paused_ = backend->isPaused();
        state_ = paused_ ? QStringLiteral("paused") : QStringLiteral("playing");
        emit stateChanged();
        emit pausedChanged();
        updateBitPerfectState();
        return;
    }
    int slot = -1;
    const QVariant posValue = backendProperty(QStringLiteral("playlist-pos"));
    if (posValue.isValid()) {
        bool ok = false;
        const int parsed = posValue.toInt(&ok);
        if (ok && parsed >= 0) slot = parsed;
    }
    if (slot < 0 || slot >= mpvQueueIndices_.size()) slot = nextFileLoadedSlot_;
    if (slot < 0 || slot >= mpvQueueIndices_.size()) slot = 0;
    nextFileLoadedSlot_ = slot + 1;
    currentMpvSlot_ = slot;
    const int queueIndex = mpvQueueIndices_.at(slot);
    if (queueIndex != activeQueueIndex_) {
        activeQueueIndex_ = queueIndex;
        crossfadeStartedForTrack_ = false;
        syncQueueIndex(queueIndex);
        position_ = 0;
        emit positionChanged();
        emit currentTrackChanged();
        const QString trackId = currentTrackId();
        if (const auto measurement = loudnessCache_.measurement(trackId); measurement && measurement->sampleRate > 0) {
            sampleRate_ = measurement->sampleRate;
        }
        applyProcessingGraph(false, true);
        requestMeasurementFor(queueIndex);
        prefetchFrom(queueIndex);
        emit normalizationGainChanged();
    }
    if (state_ == QStringLiteral("error")) return;
    const bool nowPaused = paused_ || backend->isPaused();
    paused_ = nowPaused;
    state_ = nowPaused ? QStringLiteral("paused") : QStringLiteral("playing");
    emit stateChanged();
    emit pausedChanged();
    updateBitPerfectState();
}

void MusicEngine::onBackendEndFile(MediaBackend *backend, const QString &reason)
{
    if (backend != mainBackend_.get()) return;
    if (radioActive_) {
        if (state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")) return;
        if (reason == QStringLiteral("stop") && state_ == QStringLiteral("loading")) return;
        fail(reason == QStringLiteral("error") ? QStringLiteral("The radio stream could not be played.")
                                               : QStringLiteral("The radio stream ended."));
        return;
    }
    if (crossfadeActive_ || state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")) return;
    if (reason == QStringLiteral("error")) {
        fail(QStringLiteral("The track could not be played."));
        return;
    }
    if (reason == QStringLiteral("stop") && state_ == QStringLiteral("loading")) return;
    if (currentMpvSlot_ + 1 < mpvQueueIndices_.size()) {
        // The next track is already in mpv's playlist; fileLoaded advances the queue.
        return;
    }
    if (activeQueueIndex_ >= 0 && queue_ != nullptr) {
        const int nextIndex = activeQueueIndex_ + 1;
        if (nextIndex < queue_->queue().size()) {
            startTrackAt(nextIndex, 0, false);
            return;
        }
    }
    finishPlayback();
}

void MusicEngine::onBackendProperty(MediaBackend *backend, const QString &name, const QVariant &value)
{
    if (backend != mainBackend_.get()) return;
    propertyCache_.insert(name, value);
    if (name == QStringLiteral("audio-params")) {
        const QVariantMap map = mapValue(value);
        const double rate = numberFromMap(map, {QStringLiteral("samplerate"), QStringLiteral("sample-rate")});
        if (rate >= 8000 && rate <= 384000 && std::abs(rate - sampleRate_) > 0.5
            && !loudnessCache_.measurement(currentTrackId())) {
            sampleRate_ = rate;
            if (processingRequested()) applyProcessingGraph(false, true);
        }
    }
    if (name == QStringLiteral("audio-params") || name == QStringLiteral("audio-out-params")
        || name == QStringLiteral("volume") || name == QStringLiteral("mute")
        || name == QStringLiteral("replaygain") || name == QStringLiteral("audio-exclusive")) {
        updateBitPerfectState();
    }
}

void MusicEngine::maybeStartCrossfade()
{
    if (!playerPreferences_.crossfadeEnabled || crossfadeActive_ || crossfadeStartedForTrack_
        || state_ != QStringLiteral("playing") || duration_ <= 0 || activeQueueIndex_ < 0
        || queue_ == nullptr) {
        return;
    }
    const double fade = std::min(playerPreferences_.crossfadeDuration, duration_);
    if (fade <= 0) return;
    const double remaining = duration_ - position_;
    if (remaining > fade + 1e-6) return;
    const int nextIndex = activeQueueIndex_ + 1;
    if (nextIndex >= queue_->queue().size()) return;
    const QString trackId = queue_->queue().at(nextIndex).toMap().value(QStringLiteral("publicId")).toString();
    if (trackId.isEmpty()) return;
    crossfadeStartedForTrack_ = true;
    const int generation = playGeneration_;
    ensureUrlResolved(trackId, [this, generation, nextIndex](const QString &url, const QString &error) {
        Q_UNUSED(error);
        if (generation != playGeneration_ || !crossfadeStartedForTrack_) return;
        if (url.isEmpty() || !playerPreferences_.crossfadeEnabled) {
            crossfadeStartedForTrack_ = false;
            return;
        }
        startCrossfade(nextIndex, url);
    });
}

void MusicEngine::startCrossfade(int nextIndex, const QString &url)
{
    if (!playerPreferences_.crossfadeEnabled) {
        crossfadeStartedForTrack_ = false;
        return;
    }
    if (activeQueueIndex_ != nextIndex - 1 || state_ != QStringLiteral("playing")) return;
    if (crossfadeActive_) return;
    if (!ensureSecondaryBackend(&errorMessage_)) {
        crossfadeStartedForTrack_ = false;
        return;
    }
    const FilterGraph targetGraph = graphForTrack(nextIndex, sampleRate_);
    const QString targetTopology = topologyKey(targetGraph);
    const QString targetFilter = targetGraph.mpvAudioFilter;
    QMap<QString, QString> options = musicOptions(false);
    options.insert(QStringLiteral("audio-exclusive"), QStringLiteral("no"));
    options.insert(QStringLiteral("af"), targetFilter);
    if (!initializedBackends_.contains(secondaryBackend_.get())) {
        if (!initializeBackend(secondaryBackend_.get(), options, &errorMessage_)) {
            crossfadeStartedForTrack_ = false;
            return;
        }
    }
    secondaryBackend_->setPropertyString(QStringLiteral("audio-exclusive"), QStringLiteral("no"));
    secondaryBackend_->setPropertyString(QStringLiteral("af"), targetFilter);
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
    crossfadeTargetTopology_ = targetTopology;
    crossfadeTargetFilter_ = targetFilter;
    crossfadeTargetVolume_ = targetGraph.volumeLinear;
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
    mpvQueueIndices_ = {activeQueueIndex_};
    currentMpvSlot_ = 0;
    nextFileLoadedSlot_ = 1;
    position_ = 0;
    duration_ = 0;
    paused_ = false;
    state_ = QStringLiteral("playing");
    appliedTopology_ = crossfadeTargetTopology_;
    appliedMpvFilter_ = crossfadeTargetFilter_;
    appliedVolume_ = crossfadeTargetVolume_;
    audioExclusiveApplied_ = false;
    syncQueueIndex(activeQueueIndex_);
    emit currentTrackChanged();
    emit positionChanged();
    emit durationChanged();
    emit pausedChanged();
    emit stateChanged();
    emit crossfadeActiveChanged();
    emit crossfadeProgressChanged();
    applyProcessingGraph(false, true);
    const QString trackId = currentTrackId();
    const QString resolved = urlStates_.value(trackId).url;
    if (!resolved.isEmpty()) requestMeasurement(trackId, resolved);
    prefetchFrom(activeQueueIndex_);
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
    if (!std::isfinite(volume)) return;
    const double clamped = std::clamp(volume, 0.0, 1.0);
    if (std::abs(playbackVolume_ - clamped) < 1e-9) return;
    playbackVolume_ = clamped;
    if (crossfadeActive_) applyCrossfadeVolumes(crossfadeProgress_);
    else if (mainBackend_) setBackendVolume(mainBackend_.get(), playbackVolumePercent());
    emit volumeChanged();
    if (audioPreferences_.loudnessContourEnabled) applyProcessingGraph(false, true);
    updateBitPerfectState();
}

void MusicEngine::setBackendVolume(MediaBackend *backend, double volume)
{
    if (backend == nullptr) return;
    const double clamped = std::clamp(volume, 0.0, 100.0);
    backend->setPropertyString(QStringLiteral("volume"), QString::number(clamped, 'f', 4));
}

void MusicEngine::trimPlaylistToCurrentTrack()
{
    if (!mainBackend_ || mpvQueueIndices_.isEmpty()) {
        mpvQueueIndices_.clear();
        currentMpvSlot_ = 0;
        nextFileLoadedSlot_ = 0;
        return;
    }
    const int count = mpvQueueIndices_.size();
    int current = std::clamp(currentMpvSlot_, 0, count - 1);
    for (int slot = count - 1; slot > current; --slot) {
        mainBackend_->command({QStringLiteral("playlist-remove"), QString::number(slot)});
    }
    for (int slot = current - 1; slot >= 0; --slot) {
        mainBackend_->command({QStringLiteral("playlist-remove"), QString::number(slot)});
    }
    mpvQueueIndices_ = {mpvQueueIndices_.value(current)};
    currentMpvSlot_ = 0;
    nextFileLoadedSlot_ = 1;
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
    const QVariantList oldTracks = queue_->queue();
    QString activeId;
    if (activeQueueIndex_ >= 0 && activeQueueIndex_ < oldTracks.size()) {
        activeId = oldTracks.at(activeQueueIndex_).toMap().value(QStringLiteral("publicId")).toString();
    }
    applyingQueueEdit_ = true;
    const bool replaced = queue_->replaceQueue(tracks, currentIndex);
    applyingQueueEdit_ = false;
    if (!replaced) return false;

    const bool activePlayback = !activeId.isEmpty() && state_ != QStringLiteral("idle")
                                && state_ != QStringLiteral("error");
    if (!activePlayback) {
        emit currentTrackChanged();
        return true;
    }

    int newIndex = -1;
    if (currentIndex >= 0 && currentIndex < tracks.size()
        && tracks.at(currentIndex).toMap().value(QStringLiteral("publicId")).toString() == activeId) {
        newIndex = currentIndex;
    } else {
        for (int i = 0; i < tracks.size(); ++i) {
            if (tracks.at(i).toMap().value(QStringLiteral("publicId")).toString() == activeId) {
                newIndex = i;
                break;
            }
        }
    }

    ++prefetchGeneration_;
    if (mpvQueueIndices_.isEmpty()) {
        activeQueueIndex_ = newIndex;
        emit currentTrackChanged();
        return true;
    }
    trimPlaylistToCurrentTrack();
    if (newIndex >= 0) {
        activeQueueIndex_ = newIndex;
        mpvQueueIndices_ = {newIndex};
        emit currentTrackChanged();
        prefetchFrom(activeQueueIndex_);
    } else {
        activeQueueIndex_ = -1;
        mpvQueueIndices_ = {-1};
        emit currentTrackChanged();
    }
    return true;
}

void MusicEngine::fail(const QString &message)
{
    errorMessage_ = message;
    state_ = QStringLiteral("error");
    paused_ = false;
    emit stateChanged();
    emit pausedChanged();
    emit errorOccurred(message);
    updateBitPerfectState();
}

void MusicEngine::finishPlayback()
{
    cancelCrossfade();
    state_ = QStringLiteral("idle");
    paused_ = false;
    position_ = 0;
    emit stateChanged();
    emit pausedChanged();
    emit positionChanged();
    syncQueuePlaying(false);
    updateBitPerfectState();
    emit playbackFinished();
}

void MusicEngine::play()
{
    if (radioActive_) {
        if (paused_) resume();
        return;
    }
    if (queue_ == nullptr || !queue_->hasQueue()) return;
    const int index = queue_->currentIndex() >= 0 && queue_->currentIndex() < queue_->queue().size()
        ? queue_->currentIndex() : 0;
    startTrackAt(index, 0, false);
}

bool MusicEngine::playRadioStream(const QString &url, const QString &title, const QString &stationId)
{
    if (url.trimmed().isEmpty()) {
        fail(QStringLiteral("The radio station has no stream URL."));
        return false;
    }
    cancelCrossfade();
    const int generation = ++playGeneration_;
    ++prefetchGeneration_;
    radioActive_ = true;
    radioStationId_ = stationId;
    radioTitle_ = title.trimmed().isEmpty() ? url : title.trimmed();
    radioStreamUrl_ = url;
    activeQueueIndex_ = -1;
    mpvQueueIndices_.clear();
    currentMpvSlot_ = 0;
    nextFileLoadedSlot_ = 0;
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
    applyOutputMode();
    applyProcessingGraph(true, false);
    if (generation != playGeneration_) return false;
    if (!mainBackend_->load(url, 0, false)) {
        fail(QStringLiteral("The radio stream could not be played."));
        return false;
    }
    syncQueuePlaying(false);
    return true;
}

void MusicEngine::stopRadioStream()
{
    if (!radioActive_) {
        stop();
        return;
    }
    radioActive_ = false;
    radioStationId_.clear();
    radioTitle_.clear();
    radioStreamUrl_.clear();
    stop();
}

void MusicEngine::playAt(int index)
{
    if (queue_ == nullptr || !queue_->hasQueue()) return;
    if (index < 0 || index >= queue_->queue().size()) return;
    if (radioActive_) {
        radioActive_ = false;
        radioStationId_.clear();
        radioTitle_.clear();
        radioStreamUrl_.clear();
    }
    if (queue_->currentIndex() == index) {
        startTrackAt(index, 0, false);
        return;
    }
    queue_->playAt(index);
}

void MusicEngine::pause()
{
    if (!mainBackend_ || paused_) return;
    if (state_ != QStringLiteral("playing") && state_ != QStringLiteral("loading")) return;
    paused_ = true;
    state_ = QStringLiteral("paused");
    mainBackend_->setPaused(true);
    if (crossfadeActive_ && secondaryBackend_) secondaryBackend_->setPaused(true);
    emit pausedChanged();
    emit stateChanged();
    updateBitPerfectState();
}

void MusicEngine::resume()
{
    if (!mainBackend_ || !paused_) return;
    paused_ = false;
    state_ = QStringLiteral("playing");
    mainBackend_->setPaused(false);
    if (crossfadeActive_ && secondaryBackend_) secondaryBackend_->setPaused(false);
    emit pausedChanged();
    emit stateChanged();
    updateBitPerfectState();
}

void MusicEngine::togglePause()
{
    if (paused_) resume();
    else pause();
}

void MusicEngine::next()
{
    if (radioActive_ || queue_ == nullptr || !queue_->hasQueue()) return;
    if (queue_->currentIndex() + 1 < queue_->queue().size()) {
        queue_->next();
    }
}

void MusicEngine::previous()
{
    if (radioActive_ || queue_ == nullptr || !queue_->hasQueue()) return;
    if (queue_->currentIndex() > 0) queue_->previous();
}

void MusicEngine::stop()
{
    cancelCrossfade();
    ++playGeneration_;
    ++prefetchGeneration_;
    radioActive_ = false;
    radioStationId_.clear();
    radioTitle_.clear();
    radioStreamUrl_.clear();
    state_ = QStringLiteral("idle");
    activeQueueIndex_ = -1;
    mpvQueueIndices_.clear();
    syncingFromEngine_ = true;
    if (mainBackend_) mainBackend_->stop();
    if (secondaryBackend_) secondaryBackend_->stop();
    syncingFromEngine_ = false;
    paused_ = false;
    position_ = 0;
    duration_ = 0;
    errorMessage_.clear();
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
    if (radioActive_ || !mainBackend_ || !std::isfinite(seconds)) return;
    const double target = duration_ > 0 ? std::clamp(seconds, 0.0, duration_) : std::max(0.0, seconds);
    position_ = target;
    mainBackend_->seek(target);
    emit positionChanged();
}

} // namespace baander::playback

#include "music_engine.moc"
