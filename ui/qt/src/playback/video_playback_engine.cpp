#include "playback/video_playback_engine.h"

#include "playback/mpv_player.h"
#include "playback/stream_signer.h"

#include <QJsonValue>
#include <QUuid>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

QString newRequestId()
{
    return QUuid::createUuid().toString(QUuid::WithoutBraces);
}

double optionalDouble(const QVariantMap &map, const QString &key, double fallback = 0)
{
    const QVariant value = map.value(key);
    if (!value.isValid() || value.isNull()) return fallback;
    bool ok = false;
    const double number = value.toDouble(&ok);
    return ok && std::isfinite(number) ? number : fallback;
}

std::optional<int> optionalInt(const QVariantMap &map, const QString &key)
{
    const QVariant value = map.value(key);
    if (!value.isValid() || value.isNull()) return std::nullopt;
    bool ok = false;
    const int number = value.toInt(&ok);
    return ok ? std::optional<int>(number) : std::nullopt;
}

} // namespace

VideoPlaybackRequest VideoPlaybackRequest::fromVariantMap(const QVariantMap &map)
{
    VideoPlaybackRequest request;
    request.videoId = map.value(QStringLiteral("videoId")).toString();
    request.title = map.value(QStringLiteral("title")).toString();
    request.titleKind = map.value(QStringLiteral("titleKind")).toString();
    request.titleId = map.value(QStringLiteral("titleId")).toString();
    request.requestId = map.value(QStringLiteral("requestId")).toString();
    request.discTitle = map.value(QStringLiteral("discTitle")).toBool();
    request.startPosition = std::max(0.0, optionalDouble(map, QStringLiteral("startPosition"), 0));
    if (request.startPosition <= 0 && map.contains(QStringLiteral("positionSeconds"))) {
        request.startPosition = std::max(0.0, optionalDouble(map, QStringLiteral("positionSeconds"), 0));
    }
    request.startPaused = map.value(QStringLiteral("startPaused")).toBool();
    request.frameRate = optionalDouble(map, QStringLiteral("frameRate"), 0);
    request.audioStreamIndex = optionalInt(map, QStringLiteral("audioStreamIndex"));
    request.subtitleStreamIndex = optionalInt(map, QStringLiteral("subtitleStreamIndex"));
    const QVariant quality = map.value(QStringLiteral("qualityTier"));
    if (quality.isValid() && !quality.isNull() && !quality.toString().isEmpty()) {
        request.qualityTier = quality.toString();
    }
    request.selectedSubtitleKey = map.value(QStringLiteral("selectedSubtitleKey")).toString();
    request.selectedSubtitleRevision = map.value(QStringLiteral("selectedSubtitleRevision")).toString();
    request.subtitleOffsetMs = optionalInt(map, QStringLiteral("subtitleOffsetMs")).value_or(0);
    if (map.contains(QStringLiteral("subtitleRendererSupported"))) {
        request.subtitleRendererSupported = map.value(QStringLiteral("subtitleRendererSupported")).toBool();
    }
    request.audioOffsetMs = optionalInt(map, QStringLiteral("audioOffsetMs")).value_or(0);
    request.sourceGeneration = map.value(QStringLiteral("sourceGeneration")).toString();
    request.party = map.value(QStringLiteral("party")).toString();
    return request;
}

VideoPlaybackEngine::VideoPlaybackEngine(QObject *parent)
    : QObject(parent)
    , clock_([] { return QDateTime::currentDateTimeUtc(); })
{
    backendFactory_ = [] { return std::make_unique<MpvPlayer>(); };
    expiryTimer_.setSingleShot(true);
    connect(&expiryTimer_, &QTimer::timeout, this, &VideoPlaybackEngine::checkDeliveryExpiry);
    reporter_.setClock(clock_);
}

VideoPlaybackEngine::~VideoPlaybackEngine()
{
    stopping_ = true;
    clearExpiryTimer();
    if (backend_) {
        backend_->stop();
    }
    restoreRefreshRate();
}

void VideoPlaybackEngine::setApiClient(core::ApiClient *api)
{
    api_ = api;
}

void VideoPlaybackEngine::setOutputCapabilities(const OutputCapabilities &capabilities)
{
    injectedCapabilities_ = capabilities;
    outputCaps_ = capabilities;
    outputPlan_ = buildMpvOutputPlan(outputCaps_, inputConfPath_);
    emit informationLineChanged();
}

void VideoPlaybackEngine::setRefreshRateMatchingEnabled(bool enabled)
{
    if (refreshRateMatchingEnabled_ == enabled) return;
    refreshRateMatchingEnabled_ = enabled;
    if (!enabled) restoreRefreshRate();
}

void VideoPlaybackEngine::setRefreshRateRunner(CommandRunner runner)
{
    refreshController_.setRunner(std::move(runner));
}

void VideoPlaybackEngine::setBackendFactory(std::function<std::unique_ptr<MediaBackend>()> factory)
{
    backendFactory_ = std::move(factory);
    if (!backend_ && backendFactory_) backend_.reset();
}

void VideoPlaybackEngine::setBackend(std::unique_ptr<MediaBackend> backend)
{
    if (backend_ && backendConnected_) {
        backend_->disconnect(this);
    }
    backend_ = std::move(backend);
    backendConnected_ = false;
}

void VideoPlaybackEngine::setMpvOptionOverrides(const QMap<QString, QString> &overrides)
{
    mpvOverrides_ = overrides;
}

void VideoPlaybackEngine::setClock(std::function<QDateTime()> clock)
{
    clock_ = clock ? std::move(clock) : std::function<QDateTime()>([] { return QDateTime::currentDateTimeUtc(); });
    reporter_.setClock(clock_);
}

void VideoPlaybackEngine::setProgressSender(ViewingProgressReporter::Sender sender)
{
    reporter_.setSender(std::move(sender));
}

void VideoPlaybackEngine::connectBackend()
{
    if (!backend_ || backendConnected_) return;
    backendConnected_ = true;
    connect(backend_.get(), &MediaBackend::positionChanged, this, &VideoPlaybackEngine::onBackendPosition);
    connect(backend_.get(), &MediaBackend::durationChanged, this, &VideoPlaybackEngine::onBackendDuration);
    connect(backend_.get(), &MediaBackend::pauseChanged, this, &VideoPlaybackEngine::onBackendPause);
    connect(backend_.get(), &MediaBackend::fileLoaded, this, &VideoPlaybackEngine::onBackendFileLoaded);
    connect(backend_.get(), &MediaBackend::tracksChanged, this, &VideoPlaybackEngine::onBackendTracks);
    connect(backend_.get(), &MediaBackend::endFile, this, &VideoPlaybackEngine::onBackendEndFile);
    connect(backend_.get(), &MediaBackend::propertyChanged, this, &VideoPlaybackEngine::onBackendProperty);
    connect(backend_.get(), &MediaBackend::clientMessage, this, &VideoPlaybackEngine::clientMessage);
}

void VideoPlaybackEngine::clearExpiryTimer()
{
    expiryTimer_.stop();
}

void VideoPlaybackEngine::resetForPlayback()
{
    ++generation_;
    ++negotiationSerial_;
    clearExpiryTimer();
    negotiationInFlight_ = false;
    renegotiating_ = false;
    trackSelectionPending_ = false;
    errorMessage_.clear();
    delivery_ = MediaDelivery();
    currentUrl_.clear();
    urlExpiresAtMs_ = 0;
    position_ = 0;
    duration_ = 0;
    mediaStart_ = 0;
    paused_ = false;
    tracks_.clear();
    decoder_.clear();
    droppedFrames_ = 0;
    encodedJobIds_.clear();
    refreshObservedFromMpv_ = false;
    if (backend_) {
        stopping_ = true;
        backend_->stop();
        stopping_ = false;
    }
    restoreRefreshRate();
}

void VideoPlaybackEngine::play(const VideoPlaybackRequest &request)
{
    resetForPlayback();
    request_ = request;
    request_.startPosition = std::max(0.0, request_.startPosition);
    requestId_ = request_.requestId.isEmpty() ? newRequestId() : request_.requestId;
    request_.requestId = requestId_;

    reporter_.configure(request_.videoId, request_.titleKind, request_.titleId,
                        request_.sourceGeneration, api_);
    reporter_.setClock(clock_);

    if (!injectedCapabilities_) outputCaps_ = detectOutputCapabilities();
    else outputCaps_ = *injectedCapabilities_;
    outputPlan_ = buildMpvOutputPlan(outputCaps_, inputConfPath_);

    if (!backend_) {
        backend_ = backendFactory_ ? backendFactory_() : nullptr;
    }
    if (!backend_) {
        fail(QStringLiteral("No playback backend is available."));
        return;
    }
    connectBackend();
    const QMap<QString, QString> options = buildVideoMpvOptions(outputCaps_, mpvOverrides_, inputConfPath_);
    QString backendError;
    if (!backend_->initialize(options, &backendError)) {
        fail(backendError.isEmpty() ? QStringLiteral("The playback backend could not be initialized.") : backendError);
        return;
    }
    state_ = QStringLiteral("negotiating");
    emit stateChanged();
    emit deliveryChanged();
    emit positionChanged();
    emit durationChanged();
    emit informationLineChanged();
    emit tracksChanged();

    if (api_ == nullptr) {
        fail(QStringLiteral("No authenticated API client is available."));
        return;
    }
    pendingPurpose_ = DeliveryPurpose::Initial;
    pendingResumePosition_ = request_.startPosition;
    pendingResumePaused_ = request_.startPaused;
    negotiateDelivery(DeliveryPurpose::Initial);
}

void VideoPlaybackEngine::playVideo(const QVariantMap &map)
{
    play(VideoPlaybackRequest::fromVariantMap(map));
}

void VideoPlaybackEngine::negotiateDelivery(DeliveryPurpose purpose)
{
    if (api_ == nullptr) {
        fail(QStringLiteral("No authenticated API client is available."));
        return;
    }
    const int serial = ++negotiationSerial_;
    const int generation = generation_;
    negotiationInFlight_ = true;
    pendingPurpose_ = purpose;

    MediaDeliveryRequest request;
    request.kind = QStringLiteral("video");
    request.id = request_.videoId;
    request.requestId = requestId_;
    request.discTitle = request_.discTitle;
    request.audioStreamIndex = request_.audioStreamIndex;
    request.audioOffsetMs = request_.audioOffsetMs;
    request.qualityTier = request_.qualityTier;
    request.selectedSubtitleKey = request_.selectedSubtitleKey;
    request.selectedSubtitleRevision = request_.selectedSubtitleRevision;
    request.subtitleOffsetMs = request_.subtitleOffsetMs;
    request.subtitleRendererSupported = request_.subtitleRendererSupported;
    request.party = request_.party;

    DeliveryNegotiator negotiator(api_);
    negotiator.negotiate(request, DestinationCapabilities::tvBox(),
                         [this, serial, generation, purpose](const MediaDeliveryOutcome &outcome) {
        if (serial != negotiationSerial_ || generation != generation_) return;
        negotiationInFlight_ = false;
        handleDeliveryOutcome(purpose, outcome);
    });
}

void VideoPlaybackEngine::handleDeliveryOutcome(DeliveryPurpose purpose, const MediaDeliveryOutcome &outcome)
{
    if (!outcome.ok) {
        fail(outcome.error.isEmpty() ? QStringLiteral("Delivery negotiation failed.") : outcome.error);
        return;
    }
    if (outcome.delivery.kind == DeliveryKind::Incompatible) {
        fail(outcome.delivery.reason.isEmpty() ? QStringLiteral("incompatible") : outcome.delivery.reason);
        return;
    }
    delivery_ = outcome.delivery;
    emit deliveryChanged();

    double position = pendingResumePosition_;
    bool paused = pendingResumePaused_;
    if (purpose == DeliveryPurpose::Initial) {
        position = request_.startPosition;
        paused = request_.startPaused;
    }

    if (delivery_.requiresSigning()) {
        signAndLoad(delivery_, purpose, position, paused);
        return;
    }
    if (!delivery_.hasPlayableUrl()) {
        fail(QStringLiteral("The delivery answer carries no playable URL."));
        return;
    }
    const qint64 expiresAt = delivery_.urlExpiresAtMs().value_or(0);
    loadUrl(delivery_.url, expiresAt, position, 0.0, paused);
}

void VideoPlaybackEngine::signAndLoad(const MediaDelivery &delivery, DeliveryPurpose purpose,
                                      double position, bool paused)
{
    if (api_ == nullptr) {
        fail(QStringLiteral("No authenticated API client is available."));
        return;
    }
    const int generation = generation_;
    const int serial = negotiationSerial_;
    EncodedSignRequest request;
    request.videoId = request_.videoId;
    request.requestId = requestId_;
    request.transport = delivery.selection ? delivery.selection->transport : QStringLiteral("hls");
    request.audioStreamIndex = request_.audioStreamIndex;
    request.audioOffsetMs = request_.audioOffsetMs;
    request.selectedSubtitleKey = request_.selectedSubtitleKey;
    request.selectedSubtitleRevision = request_.selectedSubtitleRevision;
    request.subtitleOffsetMs = request_.subtitleOffsetMs;
    request.qualityTier = request_.discTitle ? std::optional<QString>(QStringLiteral("source"))
                                             : request_.qualityTier;
    request.party = request_.party;
    request.position = position;
    request.paused = paused;
    request.refresh = false;
    Q_UNUSED(purpose);

    EncodedStreamSigner signer(api_);
    signer.sign(request, [this, generation, serial, position, paused](const EncodedSignResult &result) {
        if (generation != generation_ || serial != negotiationSerial_) return;
        if (!result.ok) {
            fail(result.error.isEmpty() ? QStringLiteral("The encoded stream could not be signed.") : result.error);
            return;
        }
        if (result.url.isEmpty()) {
            fail(QStringLiteral("The server has not prepared the encoded stream yet."));
            return;
        }
        encodedJobIds_ = result.jobIds;
        const double mediaStart = result.hasStartTime ? std::max(0.0, result.startTime) : 0.0;
        if (result.duration > 0) {
            duration_ = result.duration;
            emit durationChanged();
        }
        loadUrl(result.url, result.expiresAtMs, position, mediaStart, paused);
    });
}

void VideoPlaybackEngine::beginRenegotiation(DeliveryPurpose purpose, double position, bool paused)
{
    if (renegotiating_ || negotiationInFlight_ || state_ == QStringLiteral("idle")
        || state_ == QStringLiteral("error") || state_ == QStringLiteral("ended")) {
        return;
    }
    renegotiating_ = true;
    pendingPurpose_ = purpose;
    pendingResumePosition_ = std::max(0.0, position);
    pendingResumePaused_ = paused;
    state_ = QStringLiteral("negotiating");
    emit stateChanged();
    negotiateDelivery(purpose);
}

void VideoPlaybackEngine::loadUrl(const QString &url, qint64 expiresAtMs, double sourcePosition,
                                  double mediaStart, bool paused)
{
    if (!backend_) {
        fail(QStringLiteral("No playback backend is available."));
        return;
    }
    currentUrl_ = url;
    urlExpiresAtMs_ = expiresAtMs > 0 ? expiresAtMs : signedUrlExpiresAtMs(url);
    mediaStart_ = std::max(0.0, mediaStart);
    scheduleExpiryCheck();
    if (request_.frameRate > 0) beginRefreshRateSwitch(request_.frameRate);
    trackSelectionPending_ = true;
    position_ = std::max(0.0, sourcePosition);
    const double backendStart = std::max(0.0, position_ - mediaStart_);
    paused_ = paused;
    state_ = paused ? QStringLiteral("paused") : QStringLiteral("loading");
    emit stateChanged();
    emit pausedChanged();
    emit positionChanged();
    if (!backend_->load(url, backendStart, paused)) {
        fail(QStringLiteral("mpv could not load the delivered media."));
        return;
    }
    renegotiating_ = false;
    emit informationLineChanged();
}

void VideoPlaybackEngine::scheduleExpiryCheck()
{
    clearExpiryTimer();
    if (urlExpiresAtMs_ <= 0 || currentUrl_.isEmpty()) return;
    qint64 now = clock_().toUTC().toMSecsSinceEpoch();
    qint64 delay = urlExpiresAtMs_ - now;
    if (delay < 0) delay = 0;
    if (delay > 24LL * 60 * 60 * 1000) delay = 24LL * 60 * 60 * 1000;
    expiryTimer_.start(static_cast<int>(std::min<qint64>(delay + 25, 24LL * 60 * 60 * 1000)));
}

void VideoPlaybackEngine::checkDeliveryExpiry()
{
    if (state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")
        || state_ == QStringLiteral("ended")) {
        return;
    }
    if (currentUrl_.isEmpty() || urlExpiresAtMs_ <= 0) return;
    const qint64 now = clock_().toUTC().toMSecsSinceEpoch();
    if (now < urlExpiresAtMs_) {
        scheduleExpiryCheck();
        return;
    }
    if (renegotiating_ || negotiationInFlight_) return;
    double position = position_;
    if (backend_) {
        const double backendPosition = backend_->position();
        if (std::isfinite(backendPosition) && backendPosition >= 0) position = mediaStart_ + backendPosition;
    }
    const bool paused = paused_ || (backend_ && backend_->isPaused());
    beginRenegotiation(DeliveryPurpose::Expiry, position, paused);
}

void VideoPlaybackEngine::pause()
{
    if (!backend_ || (state_ != QStringLiteral("playing") && state_ != QStringLiteral("loading"))) return;
    if (paused_) return;
    const double at = backend_->position();
    if (std::isfinite(at) && at >= 0) position_ = mediaStart_ + at;
    paused_ = true;
    state_ = QStringLiteral("paused");
    backend_->setPaused(true);
    emit pausedChanged();
    emit stateChanged();
    reporter_.pause(position_);
}

void VideoPlaybackEngine::resume()
{
    if (!backend_ || !paused_) return;
    if (currentUrl_.isEmpty() || (urlExpiresAtMs_ > 0 && clock_().toUTC().toMSecsSinceEpoch() >= urlExpiresAtMs_)) {
        checkDeliveryExpiry();
        return;
    }
    paused_ = false;
    state_ = QStringLiteral("playing");
    backend_->setPaused(false);
    emit pausedChanged();
    emit stateChanged();
}

void VideoPlaybackEngine::togglePause()
{
    if (paused_) resume();
    else pause();
}

void VideoPlaybackEngine::seek(double positionSeconds)
{
    if (!backend_ || !std::isfinite(positionSeconds)) return;
    double target = std::max(0.0, positionSeconds);
    if (duration_ > 0) target = std::min(target, duration_);
    if (mediaStart_ > 0) target = std::max(target, mediaStart_);
    position_ = target;
    backend_->seek(std::max(0.0, target - mediaStart_));
    emit positionChanged();
    reporter_.seek(target);
}

void VideoPlaybackEngine::seekRelative(double deltaSeconds)
{
    if (!std::isfinite(deltaSeconds)) return;
    seek(position_ + deltaSeconds);
}

void VideoPlaybackEngine::stop()
{
    clearExpiryTimer();
    ++generation_;
    ++negotiationSerial_;
    negotiationInFlight_ = false;
    renegotiating_ = false;
    if (backend_) {
        stopping_ = true;
        backend_->stop();
        stopping_ = false;
    }
    restoreRefreshRate();
    paused_ = false;
    state_ = QStringLiteral("idle");
    emit pausedChanged();
    emit stateChanged();
}

void VideoPlaybackEngine::retry()
{
    if (request_.videoId.isEmpty()) return;
    VideoPlaybackRequest retryRequest = request_;
    retryRequest.requestId = requestId_;
    play(retryRequest);
}

bool VideoPlaybackEngine::selectAudioTrack(int streamIndex)
{
    if (!backend_ || streamIndex < 0) return false;
    if (!backend_->selectTrackByStreamIndex(QStringLiteral("audio"), streamIndex)) return false;
    request_.audioStreamIndex = streamIndex;
    if (delivery_.selection) delivery_.selection->audioStreamIndex.reset();
    return true;
}

bool VideoPlaybackEngine::selectSubtitleTrack(int streamIndex, const QString &key)
{
    if (!backend_) return false;
    request_.subtitleStreamIndex = streamIndex;
    request_.selectedSubtitleKey = key;
    if (streamIndex < 0) {
        backend_->selectSubtitleTrack(-1);
        return true;
    }
    return backend_->selectTrackByStreamIndex(QStringLiteral("sub"), streamIndex);
}

void VideoPlaybackEngine::restoreRefreshRate()
{
    if (!activeRefreshPlan_) return;
    const RefreshRatePlan plan = *activeRefreshPlan_;
    activeRefreshPlan_.reset();
    QString error;
    if (plan.needsSwitch()) {
        if (!refreshController_.restore(plan, &error)) lastRefreshCommand_ = error;
    }
    refreshRateHz_ = 0;
    emit refreshRateChanged();
    emit informationLineChanged();
}

void VideoPlaybackEngine::beginRefreshRateSwitch(double videoFrameRate)
{
    if (!refreshRateMatchingEnabled_ || !std::isfinite(videoFrameRate) || videoFrameRate <= 0) return;
    if (activeRefreshPlan_) {
        const double active = activeRefreshPlan_->target.rateHz;
        if (active > 0 && std::abs(active - videoFrameRate) / videoFrameRate
                <= RefreshRateController::kMaxRelativeDifference + 1e-12) {
            return;
        }
        restoreRefreshRate();
    }
    QString error;
    const auto plan = refreshController_.plan(videoFrameRate, {}, &error);
    if (!plan) {
        lastRefreshCommand_ = error;
        return;
    }
    if (!plan->needsSwitch()) {
        refreshRateHz_ = plan->target.rateHz;
        emit refreshRateChanged();
        emit informationLineChanged();
        return;
    }
    if (!refreshController_.switchTo(*plan, &error)) {
        lastRefreshCommand_ = error;
        return;
    }
    activeRefreshPlan_ = plan;
    refreshRateHz_ = plan->target.rateHz;
    lastRefreshCommand_ = QStringLiteral("output.%1.mode.%2").arg(plan->outputName, plan->target.id);
    emit refreshRateChanged();
    emit informationLineChanged();
}

void VideoPlaybackEngine::applyTrackSelection()
{
    if (!trackSelectionPending_ || !backend_) return;
    bool selected = true;
    if (delivery_.selection && delivery_.selection->videoStreamIndex) {
        if (!backend_->selectTrackByStreamIndex(QStringLiteral("video"), *delivery_.selection->videoStreamIndex)) {
            selected = false;
        }
    }
    std::optional<int> audioIndex;
    if (delivery_.selection && delivery_.selection->audioStreamIndex) {
        audioIndex = delivery_.selection->audioStreamIndex;
    } else if (request_.audioStreamIndex) {
        audioIndex = request_.audioStreamIndex;
    }
    if (audioIndex) {
        if (!backend_->selectTrackByStreamIndex(QStringLiteral("audio"), *audioIndex)) selected = false;
    }
    if (request_.subtitleStreamIndex) {
        const int subtitleIndex = *request_.subtitleStreamIndex;
        if (subtitleIndex < 0) backend_->selectSubtitleTrack(-1);
        else backend_->selectTrackByStreamIndex(QStringLiteral("sub"), subtitleIndex);
    }
    if (selected) trackSelectionPending_ = false;
}

void VideoPlaybackEngine::refreshBackendDetails()
{
    if (!backend_) return;
    const QString hwdec = backend_->propertyString(QStringLiteral("hwdec-current"));
    QString decoder;
    if (!hwdec.isEmpty() && hwdec != QStringLiteral("no")) {
        decoder = hwdec;
    } else {
        for (const QVariant &entry : tracks_) {
            const QVariantMap track = entry.toMap();
            if (track.value(QStringLiteral("type")).toString() == QStringLiteral("video")) {
                decoder = track.value(QStringLiteral("decoder")).toString();
                if (decoder.isEmpty()) decoder = track.value(QStringLiteral("codec")).toString();
                break;
            }
        }
    }
    const int dropped = static_cast<int>(backend_->propertyDouble(QStringLiteral("frame-drop-count"), droppedFrames_));
    bool changed = false;
    if (decoder_ != decoder) {
        decoder_ = decoder;
        changed = true;
    }
    if (droppedFrames_ != dropped) {
        droppedFrames_ = dropped;
        changed = true;
    }
    if (changed) emit informationLineChanged();
}

void VideoPlaybackEngine::onBackendPosition(double position)
{
    if (!std::isfinite(position) || position < 0) return;
    position_ = mediaStart_ + position;
    emit positionChanged();
    const bool playing = state_ == QStringLiteral("playing") && !paused_ && backend_ && !backend_->isPaused();
    reporter_.tick(position_, playing);
}

void VideoPlaybackEngine::onBackendDuration(double duration)
{
    if (!std::isfinite(duration) || duration < 0) return;
    duration_ = mediaStart_ + duration;
    emit durationChanged();
}

void VideoPlaybackEngine::onBackendPause(bool paused)
{
    if (paused_ == paused) return;
    paused_ = paused;
    if (state_ == QStringLiteral("playing") || state_ == QStringLiteral("paused")) {
        state_ = paused ? QStringLiteral("paused") : QStringLiteral("playing");
        emit stateChanged();
    }
    emit pausedChanged();
}

void VideoPlaybackEngine::onBackendFileLoaded()
{
    if (!backend_) return;
    if (state_ == QStringLiteral("loading") || state_ == QStringLiteral("negotiating")) {
        state_ = paused_ ? QStringLiteral("paused") : QStringLiteral("playing");
        emit stateChanged();
    }
    const double duration = backend_->duration();
    if (std::isfinite(duration) && duration >= 0) {
        duration_ = duration;
        emit durationChanged();
    }
    const double position = backend_->position();
    if (std::isfinite(position) && position >= 0) {
        position_ = mediaStart_ + position;
        emit positionChanged();
    }
    applyTrackSelection();
    refreshBackendDetails();
}

void VideoPlaybackEngine::onBackendTracks(const QVariantList &tracks)
{
    tracks_ = tracks;
    emit tracksChanged();
    if (trackSelectionPending_) applyTrackSelection();
    refreshBackendDetails();
}

void VideoPlaybackEngine::onBackendEndFile(const QString &reason)
{
    if (stopping_ || state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")) return;
    double endPosition = backend_ ? mediaStart_ + backend_->position() : position_;
    if (!std::isfinite(endPosition) || endPosition < 0) endPosition = position_;
    if (duration_ > 0 && endPosition > duration_) endPosition = duration_;
    const bool premature = duration_ <= 0 || endPosition < duration_ - 0.5;
    if (delivery_.kind == DeliveryKind::Encoded && renegotiateOnEncodedEnd_ && premature
        && reason != QStringLiteral("stop") && reason != QStringLiteral("quit")) {
        beginRenegotiation(DeliveryPurpose::EncodedEnd, endPosition, paused_);
        return;
    }
    if (reason == QStringLiteral("error") && delivery_.valid && !delivery_.requiresSigning() && premature) {
        beginRenegotiation(DeliveryPurpose::Expiry, endPosition, paused_);
        return;
    }
    if (duration_ > 0) endPosition = duration_;
    position_ = endPosition;
    emit positionChanged();
    reporter_.ended(position_);
    restoreRefreshRate();
    state_ = QStringLiteral("ended");
    paused_ = false;
    emit pausedChanged();
    emit stateChanged();
    emit finished();
}

void VideoPlaybackEngine::onBackendProperty(const QString &name, const QVariant &value)
{
    if (name == QStringLiteral("estimated-vf-fps") || name == QStringLiteral("container-fps")) {
        const double fps = value.toDouble();
        if (fps > 0 && request_.frameRate <= 0 && !refreshObservedFromMpv_) {
            refreshObservedFromMpv_ = true;
            beginRefreshRateSwitch(fps);
        }
    } else if (name == QStringLiteral("hwdec-current") || name == QStringLiteral("frame-drop-count")) {
        refreshBackendDetails();
    }
}

void VideoPlaybackEngine::fail(const QString &message)
{
    errorMessage_ = message;
    renegotiating_ = false;
    negotiationInFlight_ = false;
    if (backend_) {
        stopping_ = true;
        backend_->stop();
        stopping_ = false;
    }
    restoreRefreshRate();
    state_ = QStringLiteral("error");
    emit stateChanged();
    emit errorOccurred(message);
}

QString VideoPlaybackEngine::outputRange() const
{
    return outputPlan_.dynamicRange.isEmpty() ? outputCaps_.dynamicRange() : outputPlan_.dynamicRange;
}

QString VideoPlaybackEngine::informationLine() const
{
    if (outputPlan_.dynamicRange.isEmpty() && !injectedCapabilities_) return {};
    QStringList parts;
    parts.append(informationLineHeadline(outputCaps_));
    if (!decoder_.isEmpty()) parts.append(QStringLiteral("decoder %1").arg(decoder_));
    if (refreshRateHz_ > 0) parts.append(QStringLiteral("%1 Hz").arg(refreshRateHz_, 0, 'f', 3));
    parts.append(QStringLiteral("%1 dropped frames").arg(droppedFrames_));
    return parts.join(QStringLiteral(" · "));
}

} // namespace baander::playback
