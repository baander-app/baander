#include "playback/music_engine.h"

#include "core/bridge/qt_loop_host.h"
#include "playback/equalizer_chain.h"
#include "playback/media_delivery.h"

#include <utility>

namespace baander::playback {

MusicEngine::MusicEngine(QObject *parent)
    : QObject(parent)
    , playback_(core::appLoop(), player_, storage_, log_, audioSettings_.coreSettings(), audioOutputs_.coreOutputs(),
                {.player = "baander-qt", .capabilities = DestinationCapabilities::music()})
{
    setLocalPlayback(false);
    setLoudnessMeasurer(std::make_shared<FfmpegLoudnessMeasurer>());
    player_.analysis().setPlayhead([this] { return heardPosition(); });
    scope_.connect(playback_.changed, [this](const client::MusicChange &change) { show(change); });
}

MusicEngine::~MusicEngine() = default;

void MusicEngine::setApiClient(core::ApiClient *api)
{
    if (api_ == api) return;
    api_ = api;
    disconnect(apiDestroyed_);
    const auto use = [this](client::ApiClient *client) {
        playback_.setApiClient(client);
        radio_.setApiClient(client);
    };
    use(api == nullptr ? nullptr : &api->coreClient());
    if (api != nullptr) apiDestroyed_ = connect(api, &QObject::destroyed, this, [use] { use(nullptr); });
}

void MusicEngine::setQueue(core::PlaybackQueue *queue)
{
    if (queue_ == queue) return;
    queue_ = queue;
    disconnect(queueDestroyed_);
    playback_.setQueue(queue == nullptr ? nullptr : &queue->coreQueue());
    if (queue != nullptr) queueDestroyed_ = connect(queue, &QObject::destroyed, this, [this] { playback_.setQueue(nullptr); });
}

void MusicEngine::setAuthority(core::PlaybackAuthority *authority)
{
    disconnect(authorityDestroyed_);
    playback_.setAuthority(authority == nullptr ? nullptr : &authority->coreAuthority());
    if (authority != nullptr) {
        authorityDestroyed_ = connect(authority, &QObject::destroyed, this, [this] { playback_.setAuthority(nullptr); });
    }
}

void MusicEngine::setLoudnessMeasurer(std::shared_ptr<LoudnessMeasurer> measurer)
{
    playback_.setLoudnessMeter(nullptr);
    meter_ = measurer ? std::make_unique<BackgroundLoudnessMeter>(std::move(measurer)) : nullptr;
    playback_.setLoudnessMeter(meter_.get());
}

void MusicEngine::setLocalPlayback(bool local)
{
    playback_.setLocalPlayback(local, local ? "desktop" : "tv");
}

bool MusicEngine::startQueue(const QVariantList &tracks, int index, double position, bool paused)
{
    return playback_.startQueue(core::tracksToCore(tracks), index, position, paused);
}

void MusicEngine::mirrorQueue(const QVariantList &tracks, int index, bool playing)
{
    playback_.mirrorQueue(core::tracksToCore(tracks), index, playing);
}

void MusicEngine::loadPartyTrack(const QString &party, const QVariantMap &track, double position)
{
    playback_.loadPartyTrack(core::toCore(party), core::jsonToCore(QJsonObject::fromVariantMap(track)), position);
}

bool MusicEngine::insertAfterCurrent(const QVariantList &tracks)
{
    return playback_.insertAfterCurrent(core::tracksToCore(tracks));
}

bool MusicEngine::addToQueue(const QVariantList &tracks)
{
    return playback_.addToQueue(core::tracksToCore(tracks));
}

bool MusicEngine::applyQueueEdit(const QVariantList &tracks, int currentIndex)
{
    return playback_.editQueue(core::tracksToCore(tracks), currentIndex);
}

bool MusicEngine::playRadioStream(const QString &url, const QString &title, const QString &stationId, const QString &artworkUrl)
{
    return playback_.playRadio({.url = core::toCore(url), .title = core::toCore(title), .stationId = core::toCore(stationId),
                                .artworkUrl = core::toCore(artworkUrl)});
}

void MusicEngine::stopRadioStream()
{
    if (isRadioActive()) stop();
}

MusicAudioPreferences MusicEngine::audioPreferences() const
{
    return MusicAudioPreferences::fromPayload(core::objectToQt(playback_.audioPreferences().toPayload()));
}

QVariantMap MusicEngine::currentTrack() const
{
    return core::objectToQt(playback_.currentTrack()).toVariantMap();
}

QVariant MusicEngine::trackLoudnessLufs() const
{
    const auto measured = playback_.loudness(playback_.currentTrack()["publicId"].string());
    return measured ? QVariant(measured->integratedLufs) : QVariant();
}

double MusicEngine::heardPosition() const
{
    return playback_.state() == client::MusicState::Playing && positionAge_.isValid()
        ? position() + static_cast<double>(positionAge_.elapsed()) / 1000 : position();
}

void MusicEngine::show(const client::MusicChange &change)
{
    if (change.position) positionAge_.start();
    if (change.sound) {
        filterGraph_ = EqualizerChain::build(playback_.sound()).lavfi;
        player_.analysis().setAvailable(playback_.canAnalyse());
    }
    if (change.track) emit currentTrackChanged();
    if (change.position) emit positionChanged();
    if (change.duration) emit durationChanged();
    if (change.paused) emit pausedChanged();
    if (change.state) {
        if (playback_.state() != client::MusicState::Playing) player_.analysis().reset();
        emit stateChanged();
    }
    if (change.recovering) emit recoveringChanged();
    if (change.volume) emit volumeChanged();
    if (change.modes) emit playbackModesChanged();
    if (change.preferences) emit preferencesChanged();
    if (change.sound) {
        emit audioProcessingChanged();
        emit normalizationGainChanged();
    }
    if (change.exactness) emit outputModeChanged();
    if (change.crossfade) {
        emit crossfadeActiveChanged();
        emit crossfadeProgressChanged();
    }
    if (!change.resolvedTrack.empty()) emit trackReady(core::toQt(change.resolvedTrack));
    if (!change.measuredTrack.empty()) {
        emit loudnessMeasured(core::toQt(change.measuredTrack), playback_.loudness(change.measuredTrack)->integratedLufs);
    }
    if (change.preferencesLoaded) emit preferencesLoaded();
    if (change.settled) emit playbackSettled();
    if (change.finished) emit playbackFinished();
    if (change.failed) emit errorOccurred(errorMessage());
}

} // namespace baander::playback
