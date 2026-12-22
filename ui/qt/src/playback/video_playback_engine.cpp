#include "playback/video_playback_engine.h"

#include "playback/mpv_player.h"
#include "playback/stream_signer.h"

#include <QDir>
#include <QFile>
#include <QJsonArray>
#include <QJsonObject>
#include <QJsonValue>
#include <QTemporaryDir>
#include <QUuid>
#include <QUrl>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

// A start waits on the worker for its first playable segments; poll while it prepares, and
// heartbeat a loaded stream so an unregistered client's session does not expire while it plays.
constexpr int kEncodedReadyPollIntervalMs = 500;
constexpr int kEncodedReadyTimeoutMs = 90'000;
constexpr int kMaxTrackOffsetMs = 10'000;
// mpv sizes subtitles for a 720-line picture; 36 is five percent of its height.
constexpr double kSubtitleFontSize = 36.0;
const QString kFileFailed = QStringLiteral("The offline file could not be played.");
// The length a source names covers its longest track, so the picture can stop some seconds before it.
constexpr double kEndToleranceSeconds = 10.0;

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

QStringList stringList(const QVariant &value)
{
    QStringList result;
    if (value.typeId() == QMetaType::QStringList) {
        return value.toStringList();
    }
    for (const QVariant &entry : value.toList()) {
        if (entry.isValid() && !entry.toString().isEmpty()) result.append(entry.toString());
    }
    return result;
}

QString delayText(int offsetMs)
{
    return QString::number(static_cast<double>(offsetMs) / 1000.0, 'f', 3);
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
    if (request.discTitle && map.contains(QStringLiteral("titleSequence"))) {
        request.discTracks = DiscTrackSelection{
            optionalInt(map, QStringLiteral("audioStreamIndex")),
            map.value(QStringLiteral("audioLanguage")).toString(),
            optionalInt(map, QStringLiteral("subtitleStreamIndex")),
            map.value(QStringLiteral("subtitleLanguage")).toString(),
        };
    } else {
        request.audioStreamIndex = optionalInt(map, QStringLiteral("audioStreamIndex"));
        request.subtitleStreamIndex = optionalInt(map, QStringLiteral("subtitleStreamIndex"));
    }
    const QVariant quality = map.value(QStringLiteral("qualityTier"));
    if (quality.isValid() && !quality.isNull() && !quality.toString().isEmpty()) {
        request.qualityTier = quality.toString();
    }
    request.selectedSubtitleKey = map.value(QStringLiteral("selectedSubtitleKey")).toString();
    request.selectedSubtitleRevision = map.value(QStringLiteral("selectedSubtitleRevision")).toString();
    request.subtitleTitle = map.value(QStringLiteral("subtitleTitle")).toString();
    request.subtitleLanguage = map.value(QStringLiteral("subtitleLanguage")).toString();
    request.subtitleFontKeys = stringList(map.value(QStringLiteral("subtitleFontKeys")));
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
    , displayModeController_(createPlatformDisplayModeController())
    , subtitleLoader_(std::make_unique<SubtitleAssetLoader>())
{
#if defined(Q_OS_MACOS) || defined(Q_OS_WIN)
    renderMode_ = VideoRenderMode::RenderContext;
#endif
    backendFactory_ = [] { return std::make_unique<MpvPlayer>(); };
    expiryTimer_.setSingleShot(true);
    connect(&expiryTimer_, &QTimer::timeout, this, &VideoPlaybackEngine::checkDeliveryExpiry);
    encodedSignTimer_.setSingleShot(true);
    connect(&encodedSignTimer_, &QTimer::timeout, this, &VideoPlaybackEngine::pollEncodedSign);
    encodedHeartbeatTimer_.setSingleShot(false);
    connect(&encodedHeartbeatTimer_, &QTimer::timeout, this, &VideoPlaybackEngine::sendEncodedHeartbeat);
    reporter_.setClock(clock_);
    fileReporter_.setSender([this](const QString &downloadId, const QJsonObject &body,
                                   std::function<void(bool, const QString &)> done) {
        const QString action = body.value(QStringLiteral("action")).toString();
        // Until the file has loaded nothing was observed, and a skip in a film that plays on needs
        // no report of its own: the newest one replaces those before it.
        if (mediaFileLoaded_ && (action != QStringLiteral("seek") || paused_)) {
            emit fileProgressed(downloadId, body.value(QStringLiteral("positionSeconds")).toDouble(),
                                action == QStringLiteral("end") ? action : QStringLiteral("pause"));
        }
        done(true, {});
    });
}

VideoPlaybackEngine::~VideoPlaybackEngine()
{
    stopping_ = true;
    clearExpiryTimer();
    clearEncodedSignWait();
    releaseEncodedSession();
    ++sidecarSerial_;
    if (subtitleLoader_) subtitleLoader_->cancel();
    destroyRenderContext();
    if (backend_) {
        backend_->stop();
    }
    restoreRefreshRate();
}

void VideoPlaybackEngine::setApiClient(core::ApiClient *api)
{
    api_ = api;
    if (subtitleLoader_) subtitleLoader_->setApiClient(api);
}

void VideoPlaybackEngine::setSubtitleRetryPolicy(int maxAttempts, int delayMs)
{
    if (subtitleLoader_) subtitleLoader_->setRetryPolicy(maxAttempts, delayMs);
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
    if (!enabled) {
        restoreRefreshRate();
    } else if (backend_ && lastFrameRate_ > 0
               && (state_ == QStringLiteral("playing") || state_ == QStringLiteral("paused")
                   || state_ == QStringLiteral("loading"))) {
        beginRefreshRateSwitch(lastFrameRate_);
    }
}

void VideoPlaybackEngine::setVolume(double volume)
{
    if (!std::isfinite(volume)) return;
    const double clamped = std::clamp(volume, 0.0, 1.0);
    if (std::abs(volume_ - clamped) < 1e-9) return;
    volume_ = clamped;
    applyVolumeToBackend();
    emit volumeChanged();
}

void VideoPlaybackEngine::applyVolumeToBackend()
{
    if (!backend_) return;
    backend_->setPropertyString(QStringLiteral("volume"),
                                QString::number(std::clamp(volume_, 0.0, 1.0) * 100.0, 'f', 4));
}

void VideoPlaybackEngine::setRefreshRateRunner(CommandRunner runner)
{
    restoreRefreshRate();
    displayModeController_ = std::make_unique<KScreenDisplayModeController>(std::move(runner));
}

void VideoPlaybackEngine::setDisplayModeController(std::unique_ptr<DisplayModeController> controller)
{
    restoreRefreshRate();
    displayModeController_ = std::move(controller);
}

void VideoPlaybackEngine::setDisplayId(const QString &displayId)
{
    if (displayId_ == displayId) return;
    const double frameRate = lastFrameRate_;
    const bool playing = state_ == QStringLiteral("playing") || state_ == QStringLiteral("paused")
        || state_ == QStringLiteral("loading");
    restoreRefreshRate();
    displayId_ = displayId;
    applyDisplayScreen();
    if (playing && refreshRateMatchingEnabled_ && frameRate > 0) beginRefreshRateSwitch(frameRate);
}

void VideoPlaybackEngine::applyHardwareDecoding(const QMap<QString, QString> &options)
{
    // The mpv handle outlives a playback and ignores later initialization options.
    backend_->setPropertyString(QStringLiteral("hwdec"), hardwareDecoding_
        ? options.value(QStringLiteral("hwdec")) : QStringLiteral("no"));
}

void VideoPlaybackEngine::applyDisplayScreen()
{
    if (!backend_ || displayId_.isEmpty()) return;
    if (mpvOverrides_.contains(QStringLiteral("fs-screen-name"))
        || mpvOverrides_.contains(QStringLiteral("fs-screen"))) {
        return;
    }
    backend_->setPropertyString(QStringLiteral("fs-screen-name"), displayId_);
}

void VideoPlaybackEngine::setRenderMode(VideoRenderMode mode)
{
    if (renderMode_ == mode) return;
    renderMode_ = mode;
    emit renderModeChanged();
    emit informationLineChanged();
}

bool VideoPlaybackEngine::createRenderContext(mpv_render_param *params)
{
    if (renderMode_ != VideoRenderMode::RenderContext || backend_ == nullptr) return false;
    return backend_->createRenderContext(params);
}

bool VideoPlaybackEngine::renderFrame(mpv_render_param *params)
{
    if (!usesRenderContext() || backend_ == nullptr) return false;
    return backend_->renderFrame(params);
}

void VideoPlaybackEngine::reportFlip()
{
    if (backend_ != nullptr) backend_->reportFlip();
}

void VideoPlaybackEngine::destroyRenderContext()
{
    if (backend_ != nullptr) backend_->destroyRenderContext();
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
    backendPrepared_ = false;
    ownSubtitleStyle_.clear();
}

void VideoPlaybackEngine::setMpvOptionOverrides(const QMap<QString, QString> &overrides)
{
    mpvOverrides_ = overrides;
}

void VideoPlaybackEngine::setClock(std::function<QDateTime()> clock)
{
    clock_ = clock ? std::move(clock) : std::function<QDateTime()>([] { return QDateTime::currentDateTimeUtc(); });
    reporter_.setClock(clock_);
    fileReporter_.setClock(clock_);
}

void VideoPlaybackEngine::setProgressSender(ViewingProgressReporter::Sender sender)
{
    reporter_.setSender(std::move(sender));
}

void VideoPlaybackEngine::setEncodedHeartbeatIntervalMs(int milliseconds)
{
    encodedHeartbeatIntervalMs_ = std::max(1, milliseconds);
    if (encodedHeartbeatTimer_.isActive()) encodedHeartbeatTimer_.start(encodedHeartbeatIntervalMs_);
}

void VideoPlaybackEngine::connectBackend()
{
    if (!backend_ || backendConnected_) return;
    backendConnected_ = true;
    connect(backend_.get(), &MediaBackend::positionChanged, this, &VideoPlaybackEngine::onBackendPosition);
    connect(backend_.get(), &MediaBackend::durationChanged, this, &VideoPlaybackEngine::onBackendDuration);
    connect(backend_.get(), &MediaBackend::pauseChanged, this, &VideoPlaybackEngine::onBackendPause);
    connect(backend_.get(), &MediaBackend::fileLoaded, this, &VideoPlaybackEngine::onBackendFileLoaded);
    connect(backend_.get(), &MediaBackend::playbackRestarted, this, &VideoPlaybackEngine::onBackendPlaybackRestarted);
    connect(backend_.get(), &MediaBackend::tracksChanged, this, &VideoPlaybackEngine::onBackendTracks);
    connect(backend_.get(), &MediaBackend::endFile, this, &VideoPlaybackEngine::onBackendEndFile);
    connect(backend_.get(), &MediaBackend::propertyChanged, this, &VideoPlaybackEngine::onBackendProperty);
    connect(backend_.get(), &MediaBackend::clientMessage, this, &VideoPlaybackEngine::clientMessage);
    connect(backend_.get(), &MediaBackend::renderUpdate, this, &VideoPlaybackEngine::renderUpdateRequested);
}

void VideoPlaybackEngine::prepareBackend()
{
    if (!backendPrepared_) {
        backendPrepared_ = true;
        backend_->observeProperty(QStringLiteral("demuxer-cache-time"));
        backend_->observeProperty(QStringLiteral("paused-for-cache"));
    }
    applyVolumeToBackend();
    applyDisplayScreen();
    applySubtitleAppearance();
}

void VideoPlaybackEngine::clearExpiryTimer()
{
    expiryTimer_.stop();
}

void VideoPlaybackEngine::resetForPlayback()
{
    clearEncodedSignWait();
    releaseEncodedSession();
    ++generation_;
    ++negotiationSerial_;
    clearExpiryTimer();
    negotiationInFlight_ = false;
    renegotiating_ = false;
    trackSelectionPending_ = false;
    errorMessage_.clear();
    errorReason_.clear();
    setSpeed(1);
    delivery_ = MediaDelivery();
    currentUrl_.clear();
    urlExpiresAtMs_ = 0;
    position_ = 0;
    duration_ = 0;
    durationFromSource_ = false;
    mediaStart_ = 0;
    holdBackendPaused_ = false;
    paused_ = false;
    tracks_.clear();
    decoder_.clear();
    droppedFrames_ = 0;
    encodedJobIds_.clear();
    refreshObservedFromMpv_ = false;
    lastFrameRate_ = 0;
    barrenLoads_ = 0;
    presentationActive_ = false;
    presentationSequence_ = 0;
    presentationLoop_ = false;
    mediaFileLoaded_ = false;
    setBufferedUntil(0);
    clearSidecarSubtitle(false);
    if (backend_) {
        stopping_ = true;
        backend_->stop();
        stopping_ = false;
        backend_->setPropertyString(QStringLiteral("loop-file"), QStringLiteral("no"));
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
    beginWait(QStringLiteral("start"), request_.startPosition);
    emit qualityTierChanged();
    emit trackTimingChanged();

    // A reporter without an ID reports nothing. A file of this device reports with fileProgressed(), and
    // what a member watches with a party is no part of their own viewing history.
    reporter_.configure(playsLocalFile() || !request_.party.isEmpty() ? QString() : request_.videoId,
                        request_.titleKind, request_.titleId,
                        request_.sourceGeneration, api_);
    reporter_.setClock(clock_);
    fileReporter_.configure(playsLocalFile() ? request_.downloadId : QString(), request_.titleKind,
                            request_.titleId, {});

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
    const QMap<QString, QString> options = renderMode_ == VideoRenderMode::RenderContext
        ? buildRenderContextVideoMpvOptions(outputCaps_, mpvOverrides_, inputConfPath_)
        : buildVideoMpvOptions(outputCaps_, mpvOverrides_, inputConfPath_);
    QString backendError;
    if (!backend_->initialize(options, &backendError)) {
        fail(backendError.isEmpty() ? QStringLiteral("The playback backend could not be initialized.") : backendError);
        return;
    }
    prepareBackend();
    applyHardwareDecoding(options);
    state_ = QStringLiteral("negotiating");
    emit stateChanged();
    emit deliveryChanged();
    emit positionChanged();
    emit durationChanged();
    emit informationLineChanged();
    emit tracksChanged();

    if (playsLocalFile()) {
        loadUrl(request_.localFile, 0, request_.startPosition, 0.0, request_.startPaused);
        return;
    }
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

void VideoPlaybackEngine::playPresentation(const QUrl &source, bool loop, int sequence)
{
    if (source.isEmpty()) {
        emit presentationFailed(sequence);
        return;
    }
    resetForPlayback();
    endWait();
    presentationActive_ = true;
    presentationSequence_ = sequence;
    presentationLoop_ = loop;
    if (!injectedCapabilities_) outputCaps_ = detectOutputCapabilities();
    else outputCaps_ = *injectedCapabilities_;
    outputPlan_ = buildMpvOutputPlan(outputCaps_, inputConfPath_);
    if (!backend_) backend_ = backendFactory_ ? backendFactory_() : nullptr;
    if (!backend_) {
        presentationActive_ = false;
        emit presentationFailed(sequence);
        return;
    }
    connectBackend();
    const QMap<QString, QString> options = renderMode_ == VideoRenderMode::RenderContext
        ? buildRenderContextVideoMpvOptions(outputCaps_, mpvOverrides_, inputConfPath_)
        : buildVideoMpvOptions(outputCaps_, mpvOverrides_, inputConfPath_);
    QString backendError;
    if (!backend_->initialize(options, &backendError)) {
        presentationActive_ = false;
        emit presentationFailed(sequence);
        return;
    }
    prepareBackend();
    applyHardwareDecoding(options);
    backend_->setPropertyString(QStringLiteral("loop-file"), loop ? QStringLiteral("inf") : QStringLiteral("no"));
    state_ = QStringLiteral("loading");
    paused_ = false;
    emit stateChanged();
    emit pausedChanged();
    emit positionChanged();
    emit durationChanged();
    emit informationLineChanged();
    emit tracksChanged();
    const QString target = source.isLocalFile() ? source.toLocalFile() : source.toString();
    if (!backend_->load(target, 0.0, false)) {
        presentationActive_ = false;
        state_ = QStringLiteral("idle");
        backend_->stop();
        emit stateChanged();
        emit presentationFailed(sequence);
        return;
    }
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
    request.qualityTier = request_.qualityTier;
    request.selectedSubtitleKey = request_.selectedSubtitleKey;
    request.selectedSubtitleRevision = request_.selectedSubtitleRevision;
    negotiatedSubtitleOffsetMs_ = request_.subtitleOffsetMs;
    request.subtitleOffsetMs = negotiatedSubtitleOffsetMs_;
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
        fail(outcome.error.isEmpty() ? QStringLiteral("Delivery negotiation failed.") : outcome.error,
             outcome.refusalReason);
        return;
    }
    if (outcome.delivery.kind == DeliveryKind::Incompatible) {
        if (!request_.discTitle && request_.qualityTier
            && outcome.delivery.reason == QStringLiteral("requested_quality_unavailable")) {
            const QString rejected = *request_.qualityTier;
            request_.qualityTier.reset();
            emit qualityTierChanged();
            emit qualityTierFallback(rejected);
            negotiateDelivery(DeliveryPurpose::Change);
            return;
        }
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
    } else if (purpose == DeliveryPurpose::Change && backend_) {
        const double backendPosition = backend_->position();
        if (std::isfinite(backendPosition) && backendPosition >= 0) {
            position = mediaStart_ + backendPosition;
        }
        paused = paused_ || backend_->isPaused();
    }

    if (delivery_.requiresSigning()) {
        signAndLoad(delivery_, purpose, position, paused);
        return;
    }
    if (!delivery_.hasPlayableUrl()) {
        fail(QStringLiteral("The delivery answer carries no playable URL."));
        return;
    }
    durationFromSource_ = false;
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
    clearEncodedSignWait();
    releaseEncodedSession();
    encodedSeekPending_ = false;
    const int generation = generation_;
    const int serial = negotiationSerial_;
    const int operation = encodedOperationSerial_;
    EncodedSignRequest request;
    request.videoId = request_.videoId;
    request.requestId = requestId_;
    request.transport = delivery.selection ? delivery.selection->transport : QStringLiteral("hls");
    request.audioStreamIndex = request_.audioStreamIndex;
    request.selectedSubtitleKey = request_.selectedSubtitleKey;
    request.selectedSubtitleRevision = request_.selectedSubtitleRevision;
    request.subtitleOffsetMs = negotiatedSubtitleOffsetMs_;
    request.qualityTier = request_.discTitle ? std::optional<QString>(QStringLiteral("source"))
                                             : request_.qualityTier;
    request.party = request_.party;
    request.position = position;
    request.paused = paused;
    request.refresh = false;
    Q_UNUSED(purpose);
    encodedSignRequest_ = request;
    encodedWaitPosition_ = position;
    encodedWaitPaused_ = paused;
    encodedSignInFlight_ = true;
    encodedReadyDeadlineMs_ = clock_().toUTC().toMSecsSinceEpoch() + kEncodedReadyTimeoutMs;

    EncodedStreamSigner signer(api_);
    signer.sign(request, [this, generation, serial, operation, position, paused](const EncodedSignResult &result) {
        handleEncodedSignResult(result, generation, serial, operation, position, paused);
    });
}

void VideoPlaybackEngine::handleEncodedSignResult(const EncodedSignResult &result, int generation,
                                                  int serial, int operation, double position,
                                                  bool paused)
{
    if (generation != generation_ || serial != negotiationSerial_
        || operation != encodedOperationSerial_) {
        return;
    }
    encodedSignInFlight_ = false;
    if (result.ready || !result.preparationStage.isEmpty()) setWaitStage(result.preparationStage);
    const qint64 now = clock_().toUTC().toMSecsSinceEpoch();
    if (!result.ok) {
        const bool transient = result.status == 0 || result.status == 502 || result.status == 503
                            || result.status == 504;
        if (transient && encodedReadyDeadlineMs_ > 0 && now < encodedReadyDeadlineMs_) {
            scheduleEncodedSignPoll();
            return;
        }
        const QString message = result.error.isEmpty()
            ? QStringLiteral("The encoded stream could not be signed.") : result.error;
        releaseEncodedSession();
        fail(message, result.refusalReason);
        return;
    }
    if (!result.sessionId.isEmpty()) encodedSessionId_ = result.sessionId;
    if (!result.jobIds.isEmpty()) encodedJobIds_ = result.jobIds;
    if (!result.renditionSet.isEmpty()) encodedRenditionSet_ = result.renditionSet;
    if (result.statusName == QStringLiteral("cancelled")) {
        releaseEncodedSession();
        fail(QStringLiteral("Playback was cancelled."));
        return;
    }
    if (encodedSeekPending_ && !encodedSessionId_.isEmpty() && !encodedJobIds_.isEmpty()) {
        beginEncodedSeek();
        return;
    }
    if (result.ready && !result.url.isEmpty()) {
        clearEncodedSignWait();
        const double mediaStart = result.hasStartTime ? std::max(0.0, result.startTime) : 0.0;
        if (result.duration > 0) {
            durationFromSource_ = true;
            duration_ = result.duration;
            emit durationChanged();
        }
        loadUrl(result.url, result.expiresAtMs, position, mediaStart, encodedWaitPaused_);
        startEncodedHeartbeat();
        return;
    }
    if (encodedSessionId_.isEmpty() || encodedJobIds_.isEmpty()) {
        releaseEncodedSession();
        fail(QStringLiteral("The encoded stream could not be prepared."));
        return;
    }
    if (encodedReadyDeadlineMs_ > 0 && now >= encodedReadyDeadlineMs_) {
        releaseEncodedSession();
        fail(QStringLiteral("The server could not start this video in time."));
        return;
    }
    if (state_ != QStringLiteral("loading")) {
        state_ = QStringLiteral("loading");
        emit stateChanged();
    }
    scheduleEncodedSignPoll();
}

void VideoPlaybackEngine::scheduleEncodedSignPoll()
{
    if (!encodedSignRequest_ || encodedSignInFlight_) return;
    const qint64 now = clock_().toUTC().toMSecsSinceEpoch();
    if (encodedReadyDeadlineMs_ > 0 && now >= encodedReadyDeadlineMs_) {
        releaseEncodedSession();
        fail(QStringLiteral("The server could not start this video in time."));
        return;
    }
    encodedSignTimer_.start(kEncodedReadyPollIntervalMs);
}

void VideoPlaybackEngine::pollEncodedSign()
{
    if (!encodedSignRequest_ || encodedSignInFlight_ || api_ == nullptr) return;
    if (state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")
        || state_ == QStringLiteral("ended")) {
        return;
    }
    const qint64 now = clock_().toUTC().toMSecsSinceEpoch();
    if (encodedReadyDeadlineMs_ > 0 && now >= encodedReadyDeadlineMs_) {
        releaseEncodedSession();
        fail(QStringLiteral("The server could not start this video in time."));
        return;
    }
    EncodedSignRequest request = *encodedSignRequest_;
    // A server that was too busy to open a session is asked to open one again at the cursor.
    request.refresh = !encodedSessionId_.isEmpty() && !encodedJobIds_.isEmpty();
    if (!request.refresh) encodedSeekPending_ = false;
    request.jobIds = encodedJobIds_;
    request.attachedSet.clear();
    request.position = encodedWaitPosition_;
    request.paused = encodedWaitPaused_;
    const int generation = generation_;
    const int serial = negotiationSerial_;
    const int operation = ++encodedOperationSerial_;
    const double position = encodedWaitPosition_;
    const bool paused = encodedWaitPaused_;
    encodedSignInFlight_ = true;
    EncodedStreamSigner signer(api_);
    signer.sign(request, [this, generation, serial, operation, position, paused](const EncodedSignResult &result) {
        handleEncodedSignResult(result, generation, serial, operation, position, paused);
    });
}

void VideoPlaybackEngine::startEncodedHeartbeat()
{
    if (api_ == nullptr || encodedSessionId_.isEmpty() || encodedJobIds_.isEmpty()
        || !encodedSignRequest_) {
        return;
    }
    encodedHeartbeatTimer_.start(encodedHeartbeatIntervalMs_);
}

void VideoPlaybackEngine::sendEncodedHeartbeat()
{
    if (api_ == nullptr || !encodedSignRequest_ || encodedSessionId_.isEmpty()
        || encodedJobIds_.isEmpty()) {
        return;
    }
    if (state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")) {
        encodedHeartbeatTimer_.stop();
        return;
    }
    EncodedSignRequest request = *encodedSignRequest_;
    request.refresh = true;
    request.jobIds = encodedJobIds_;
    request.attachedSet.clear();
    const int generation = generation_;
    const int serial = negotiationSerial_;
    EncodedStreamSigner signer(api_);
    signer.sign(request, [this, generation, serial](const EncodedSignResult &result) {
        if (generation != generation_ || serial != negotiationSerial_) return;
        if (!result.ok) {
            if (result.ended()) {
                releaseEncodedSession();
                fail(result.error.isEmpty() ? QStringLiteral("The playback session has ended.")
                                            : result.error);
            }
            return;
        }
        if (!result.sessionId.isEmpty()) encodedSessionId_ = result.sessionId;
        if (!result.jobIds.isEmpty()) encodedJobIds_ = result.jobIds;
        if (!result.renditionSet.isEmpty()) encodedRenditionSet_ = result.renditionSet;
    });
}

void VideoPlaybackEngine::sendEncodedControl(const QString &action, double position)
{
    if (api_ == nullptr || encodedSessionId_.isEmpty()) return;
    const QString path = QStringLiteral("/api/transcode/sessions/%1/position")
                             .arg(QString::fromLatin1(QUrl::toPercentEncoding(encodedSessionId_)));
    QJsonObject body;
    body.insert(QStringLiteral("position"), std::max(0.0, position));
    body.insert(QStringLiteral("action"), action);
    api_->postJson(path, body, [](const core::ApiResponse &) {});
}

void VideoPlaybackEngine::beginEncodedSeek()
{
    if (api_ == nullptr || encodedSessionId_.isEmpty() || encodedJobIds_.isEmpty()
        || !encodedSignRequest_) {
        return;
    }
    clearEncodedSignWait();
    encodedSeekPending_ = false;
    encodedSeekControlInFlight_ = true;
    encodedSeekSentPosition_ = encodedWaitPosition_;
    encodedReadyDeadlineMs_ = clock_().toUTC().toMSecsSinceEpoch() + kEncodedReadyTimeoutMs;
    currentUrl_.clear();
    urlExpiresAtMs_ = 0;
    clearExpiryTimer();
    mediaFileLoaded_ = false;
    setBufferedUntil(0);
    // Mute the retired stream while the worker moves its generation to the target cursor.
    holdBackendPaused_ = true;
    if (backend_) backend_->setPaused(true);
    if (state_ != QStringLiteral("loading")) {
        state_ = QStringLiteral("loading");
        emit stateChanged();
    }
    const QString path = QStringLiteral("/api/transcode/sessions/%1/position")
                             .arg(QString::fromLatin1(QUrl::toPercentEncoding(encodedSessionId_)));
    QJsonObject body;
    body.insert(QStringLiteral("position"), std::max(0.0, encodedWaitPosition_));
    body.insert(QStringLiteral("action"), QStringLiteral("seek"));
    body.insert(QStringLiteral("requestId"), newRequestId());
    const int generation = generation_;
    const int serial = negotiationSerial_;
    const int operation = encodedOperationSerial_;
    api_->postJson(path, body, [this, generation, serial, operation](const core::ApiResponse &response) {
        if (generation != generation_ || serial != negotiationSerial_
            || operation != encodedOperationSerial_) {
            return;
        }
        encodedSeekControlInFlight_ = false;
        if (!response.ok) {
            releaseEncodedSession();
            fail(QStringLiteral("The playback position could not be changed."));
            return;
        }
        if (std::abs(encodedWaitPosition_ - encodedSeekSentPosition_) > 0.001) {
            beginEncodedSeek();
            return;
        }
        pollEncodedSign();
    });
}

void VideoPlaybackEngine::releaseEncodedSession()
{
    encodedHeartbeatTimer_.stop();
    encodedSeekPending_ = false;
    encodedSeekControlInFlight_ = false;
    const QString sessionId = encodedSessionId_;
    encodedSessionId_.clear();
    encodedJobIds_.clear();
    encodedRenditionSet_.clear();
    encodedSignRequest_.reset();
    if (sessionId.isEmpty() || api_ == nullptr) return;
    core::ApiRequest request;
    request.method = "DELETE";
    request.path = QStringLiteral("/api/transcode/sessions/%1")
                       .arg(QString::fromLatin1(QUrl::toPercentEncoding(sessionId)));
    api_->send(request, [](const core::ApiResponse &) {});
}

void VideoPlaybackEngine::clearEncodedSignWait()
{
    encodedSignTimer_.stop();
    ++encodedOperationSerial_;
    encodedSignInFlight_ = false;
    encodedSeekControlInFlight_ = false;
    encodedReadyDeadlineMs_ = 0;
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
    if (!wait_) beginWait(QStringLiteral("stall"));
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
    urlExpiresAtMs_ = expiresAtMs > 0 || playsLocalFile() ? expiresAtMs : signedUrlExpiresAtMs(url);
    mediaStart_ = std::max(0.0, mediaStart);
    holdBackendPaused_ = false;
    clearSidecarSubtitle();
    mediaFileLoaded_ = false;
    setBufferedUntil(0);
    scheduleExpiryCheck();
    applyVolumeToBackend();
    applyTrackTiming();
    if (request_.frameRate > 0) beginRefreshRateSwitch(request_.frameRate);
    trackSelectionPending_ = true;
    position_ = std::max(0.0, sourcePosition);
    loadedAt_ = position_;
    const double backendStart = std::max(0.0, position_ - mediaStart_);
    paused_ = paused;
    state_ = paused ? QStringLiteral("paused") : QStringLiteral("loading");
    emit stateChanged();
    emit pausedChanged();
    emit positionChanged();
    renegotiating_ = false;
    if (!backend_->load(url, backendStart, paused)) {
        fail(playsLocalFile() ? kFileFailed : QStringLiteral("mpv could not load the delivered media."));
        return;
    }
    startSubtitleForDelivery();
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
    renegotiateAtCursor(DeliveryPurpose::Expiry);
}

void VideoPlaybackEngine::renegotiateAtCursor(DeliveryPurpose purpose)
{
    double position = position_;
    if (backend_) {
        const double backendPosition = backend_->position();
        if (std::isfinite(backendPosition) && backendPosition >= 0) position = mediaStart_ + backendPosition;
    }
    const bool paused = paused_ || (backend_ && backend_->isPaused());
    beginRenegotiation(purpose, position, paused);
}

bool VideoPlaybackEngine::selectQualityTier(const QString &qualityTier)
{
    if (request_.discTitle || playsLocalFile() || presentationActive_ || renegotiating_ || negotiationInFlight_
        || state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")
        || state_ == QStringLiteral("ended")) {
        return false;
    }
    std::optional<QString> next;
    if (!qualityTier.isEmpty() && qualityTier != QStringLiteral("auto")) next = qualityTier;
    if (next == request_.qualityTier) return true;
    request_.qualityTier = next;
    emit qualityTierChanged();
    beginWait(QStringLiteral("change"), std::nullopt, QStringLiteral("quality"));
    renegotiateAtCursor(DeliveryPurpose::Change);
    return true;
}

void VideoPlaybackEngine::setSubtitleOffsetMs(int milliseconds)
{
    const int offset = std::clamp(milliseconds, -kMaxTrackOffsetMs, kMaxTrackOffsetMs);
    if (offset == request_.subtitleOffsetMs) return;
    request_.subtitleOffsetMs = offset;
    applyTrackTiming();
    emit trackTimingChanged();
    renewBurnedInSubtitle();
}

void VideoPlaybackEngine::setAudioOffsetMs(int milliseconds)
{
    const int offset = std::clamp(milliseconds, -kMaxTrackOffsetMs, kMaxTrackOffsetMs);
    if (offset == request_.audioOffsetMs) return;
    request_.audioOffsetMs = offset;
    applyTrackTiming();
    emit trackTimingChanged();
}

void VideoPlaybackEngine::applyTrackTiming()
{
    if (!backend_) return;
    backend_->setPropertyString(QStringLiteral("sub-delay"), delayText(request_.subtitleOffsetMs));
    // Delaying the sound in the player keeps the source stream; the server would have to encode it.
    backend_->setPropertyString(QStringLiteral("audio-delay"), delayText(request_.audioOffsetMs));
}

/** The picture carries a burned-in subtitle, so its new timing needs a new stream. */
void VideoPlaybackEngine::renewBurnedInSubtitle()
{
    if (delivery_.subtitleDelivery != QStringLiteral("burn-in") || !mediaFileLoaded_
        || request_.subtitleOffsetMs == negotiatedSubtitleOffsetMs_ || renegotiating_
        || negotiationInFlight_ || state_ == QStringLiteral("ended")) {
        return;
    }
    beginWait(QStringLiteral("change"), std::nullopt, QStringLiteral("subtitles"));
    renegotiateAtCursor(DeliveryPurpose::Change);
}

void VideoPlaybackEngine::setSubtitleAppearance(const QString &size, bool background)
{
    const double scale = size == QStringLiteral("small") ? 0.8 : size == QStringLiteral("large") ? 1.25 : 1.0;
    subtitleStyle_ = {
        {QStringLiteral("sub-font-size"), QString::number(kSubtitleFontSize * scale)},
        {QStringLiteral("sub-border-style"),
         background ? QStringLiteral("background-box") : QStringLiteral("outline-and-shadow")},
        {QStringLiteral("sub-back-color"),
         background ? QStringLiteral("#CC000000") : QStringLiteral("#00000000")},
    };
    applySubtitleAppearance();
}

void VideoPlaybackEngine::resetSubtitleAppearance()
{
    subtitleStyle_.clear();
    applySubtitleAppearance();
}

void VideoPlaybackEngine::applySubtitleAppearance()
{
    if (!backend_ || !backendPrepared_) return;
    if (!subtitleStyle_.isEmpty() && ownSubtitleStyle_.isEmpty()) {
        for (auto it = subtitleStyle_.cbegin(); it != subtitleStyle_.cend(); ++it) {
            ownSubtitleStyle_.insert(it.key(), backend_->propertyString(it.key()));
        }
    }
    const QMap<QString, QString> &style = subtitleStyle_.isEmpty() ? ownSubtitleStyle_ : subtitleStyle_;
    for (auto it = style.cbegin(); it != style.cend(); ++it) backend_->setPropertyString(it.key(), it.value());
}

void VideoPlaybackEngine::awaitStart(double position)
{
    beginWait(QStringLiteral("start"), std::max(0.0, position));
}

void VideoPlaybackEngine::beginWait(const QString &cause, std::optional<double> target, const QString &change)
{
    Wait next;
    next.cause = cause;
    next.change = change;
    next.target = target;
    next.startedAtMs = clock_().toUTC().toMSecsSinceEpoch();
    // The viewer has seen nothing yet, so a seek or a new negotiation continues the same start.
    if (wait_ && wait_->cause == QStringLiteral("start")
        && (cause == QStringLiteral("start") || cause == QStringLiteral("skip"))) {
        next.cause = wait_->cause;
        next.stage = wait_->stage;
        next.startedAtMs = wait_->startedAtMs;
    }
    wait_ = next;
    emit waitingChanged();
}

void VideoPlaybackEngine::setWaitStage(const QString &stage)
{
    if (!wait_ || wait_->stage == stage) return;
    wait_->stage = stage;
    emit waitingChanged();
}

void VideoPlaybackEngine::endWait()
{
    if (!wait_) return;
    wait_.reset();
    emit waitingChanged();
}

QVariantMap VideoPlaybackEngine::waiting() const
{
    if (!wait_) return {};
    QVariantMap map{
        {QStringLiteral("cause"), wait_->cause},
        {QStringLiteral("change"), wait_->change},
        {QStringLiteral("stage"), wait_->stage},
        {QStringLiteral("startedAt"), wait_->startedAtMs},
    };
    if (wait_->target) map.insert(QStringLiteral("target"), *wait_->target);
    return map;
}

void VideoPlaybackEngine::setBufferedUntil(double position)
{
    if (bufferedUntil_ == position) return;
    bufferedUntil_ = position;
    emit bufferedUntilChanged();
}

double VideoPlaybackEngine::playhead() const
{
    if (wait_ && wait_->target) return *wait_->target;
    if (!backend_ || !mediaFileLoaded_ || holdBackendPaused_ || isSettling()) return position_;
    const double at = backend_->position();
    return std::isfinite(at) && at >= 0 ? mediaStart_ + at : position_;
}

void VideoPlaybackEngine::setSpeed(double speed)
{
    if (speed_ == speed || !backend_) return;
    speed_ = speed;
    backend_->setPropertyString(QStringLiteral("speed"), QString::number(speed));
}

bool VideoPlaybackEngine::offered(core::PlaybackIntent::Action action, double value) const
{
    if (!authority_ || presentationActive_ || request_.discTitle || playsLocalFile() || request_.videoId.isEmpty()) return false;
    return authority_->offer({
        .action = action,
        .media = {{QStringLiteral("kind"), QStringLiteral("video")}, {QStringLiteral("publicId"), request_.videoId}},
        .value = value,
        .title = request_.title,
    });
}

void VideoPlaybackEngine::pause()
{
    if (offered(core::PlaybackIntent::Action::Pause)) return;
    if (!backend_ || (state_ != QStringLiteral("playing") && state_ != QStringLiteral("loading"))) return;
    if (paused_) return;
    if (!holdBackendPaused_ && mediaFileLoaded_) {
        const double at = backend_->position();
        if (std::isfinite(at) && at >= 0) position_ = mediaStart_ + at;
    }
    paused_ = true;
    if (wait_ && wait_->cause == QStringLiteral("stall")) endWait();
    state_ = QStringLiteral("paused");
    backend_->setPaused(true);
    emit pausedChanged();
    emit stateChanged();
    activeReporter().pause(position_);
    encodedWaitPosition_ = position_;
    encodedWaitPaused_ = true;
    sendEncodedControl(QStringLiteral("pause"), position_);
}

void VideoPlaybackEngine::resume()
{
    if (offered(core::PlaybackIntent::Action::Play)) return;
    if (!backend_ || !paused_) return;
    if (state_ == QStringLiteral("ended")) {
        // The title starts again. Clearing the pause first keeps the skip out of a file's queued reports.
        paused_ = false;
        moveTo(0);
        if (!renegotiating_ && !holdBackendPaused_) {
            state_ = QStringLiteral("playing");
            backend_->setPaused(false);
        }
        emit pausedChanged();
        emit stateChanged();
        return;
    }
    const bool waitingForEncodedSeek = holdBackendPaused_ && delivery_.requiresSigning();
    if (!waitingForEncodedSeek
        && (currentUrl_.isEmpty()
            || (urlExpiresAtMs_ > 0 && clock_().toUTC().toMSecsSinceEpoch() >= urlExpiresAtMs_))) {
        checkDeliveryExpiry();
        return;
    }
    paused_ = false;
    encodedWaitPosition_ = position_;
    encodedWaitPaused_ = false;
    if (waitingForEncodedSeek) {
        state_ = QStringLiteral("loading");
    } else {
        state_ = QStringLiteral("playing");
        backend_->setPaused(false);
    }
    emit pausedChanged();
    emit stateChanged();
    sendEncodedControl(QStringLiteral("resume"), position_);
}

void VideoPlaybackEngine::togglePause()
{
    if (offered(core::PlaybackIntent::Action::TogglePause)) return;
    if (paused_) resume();
    else pause();
}

void VideoPlaybackEngine::seek(double positionSeconds)
{
    if (!std::isfinite(positionSeconds) || offered(core::PlaybackIntent::Action::Seek, positionSeconds)) return;
    if (backend_) moveTo(positionSeconds);
}

void VideoPlaybackEngine::moveTo(double positionSeconds)
{
    double target = std::max(0.0, positionSeconds);
    if (duration_ > 0) target = std::min(target, duration_);
    if (!presentationActive_ && state_ == QStringLiteral("ended")) {
        state_ = QStringLiteral("paused");
        emit stateChanged();
        // Nothing renewed the URL after the end.
        if (!delivery_.requiresSigning() && urlExpiresAtMs_ > 0
            && clock_().toUTC().toMSecsSinceEpoch() >= urlExpiresAtMs_) {
            position_ = target;
            emit positionChanged();
            reporter_.seek(target);
            beginRenegotiation(DeliveryPurpose::Expiry, target, paused_);
            return;
        }
        scheduleExpiryCheck();
    }
    if (!presentationActive_ && state_ != QStringLiteral("idle") && state_ != QStringLiteral("error")
        && state_ != QStringLiteral("ended")) {
        beginWait(QStringLiteral("skip"), target);
    }
    if (!presentationActive_ && delivery_.requiresSigning()) {
        if (state_ == QStringLiteral("idle") || state_ == QStringLiteral("error")) return;
        position_ = target;
        emit positionChanged();
        activeReporter().seek(target);
        const bool paused = paused_;
        encodedWaitPosition_ = target;
        encodedWaitPaused_ = paused;
        if (encodedSessionId_.isEmpty() || encodedJobIds_.isEmpty()) {
            if (!encodedSignRequest_) {
                pendingResumePosition_ = target;
                request_.startPosition = target;
                return;
            }
            encodedSignRequest_->position = target;
            encodedSignRequest_->paused = paused;
            encodedSeekPending_ = true;
            return;
        }
        if (encodedSeekControlInFlight_) {
            if (state_ != QStringLiteral("loading")) {
                state_ = QStringLiteral("loading");
                emit stateChanged();
            }
            holdBackendPaused_ = true;
            if (backend_) backend_->setPaused(true);
            return;
        }
        beginEncodedSeek();
        return;
    }
    if (mediaStart_ > 0) target = std::max(target, mediaStart_);
    position_ = target;
    backend_->seek(std::max(0.0, target - mediaStart_));
    emit positionChanged();
    activeReporter().seek(target);
}

void VideoPlaybackEngine::seekRelative(double deltaSeconds)
{
    if (!std::isfinite(deltaSeconds)) return;
    seek(position_ + deltaSeconds);
}

void VideoPlaybackEngine::stop()
{
    // Quitting and signing out stop a file without a pause, which is what reports its position.
    if (playsLocalFile()) pause();
    clearExpiryTimer();
    clearEncodedSignWait();
    releaseEncodedSession();
    ++generation_;
    ++negotiationSerial_;
    negotiationInFlight_ = false;
    renegotiating_ = false;
    presentationActive_ = false;
    presentationSequence_ = 0;
    presentationLoop_ = false;
    mediaFileLoaded_ = false;
    holdBackendPaused_ = false;
    setSpeed(1);
    setBufferedUntil(0);
    endWait();
    clearSidecarSubtitle(false);
    if (backend_) {
        stopping_ = true;
        backend_->stop();
        stopping_ = false;
        backend_->setPropertyString(QStringLiteral("loop-file"), QStringLiteral("no"));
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

bool VideoPlaybackEngine::selectSubtitleTrack(int streamIndex, const QString &key,
                                              const QStringList &fontKeys, const QString &title,
                                              const QString &language)
{
    if (!backend_ || presentationActive_) return false;
    const QString requestedKey = key == QStringLiteral("off") ? QString() : key;
    const bool sidecar = isSidecarSubtitleKey(requestedKey);
    const int resolvedIndex = (requestedKey.isEmpty() || sidecar) ? -1 : streamIndex;
    request_.selectedSubtitleKey = requestedKey;
    request_.selectedSubtitleRevision.clear();
    request_.subtitleFontKeys = fontKeys;
    request_.subtitleTitle = title;
    request_.subtitleLanguage = language;
    request_.subtitleStreamIndex = resolvedIndex;
    delivery_.selectedSubtitleKey = requestedKey;
    if (requestedKey.isEmpty()) delivery_.subtitleDelivery = QStringLiteral("off");
    else if (!sidecar) delivery_.subtitleDelivery = QStringLiteral("independent");
    clearSidecarSubtitle();
    if (sidecar) {
        backend_->selectSubtitleTrack(-1);
        startSidecarLoad(requestedKey, fontKeys, title, language, QString());
        emit deliveryChanged();
        return true;
    }
    const bool selected = resolvedIndex < 0
        ? (backend_->selectSubtitleTrack(-1), true)
        : backend_->selectTrackByStreamIndex(QStringLiteral("sub"), resolvedIndex);
    emit deliveryChanged();
    return selected;
}

void VideoPlaybackEngine::restoreRefreshRate()
{
    if (displayModeController_ != nullptr && !activeModeId_.isEmpty()) {
        QString error;
        if (!displayModeController_->restoreOriginalMode(activeDisplayId_, &error)) {
            lastRefreshCommand_ = error;
        }
    }
    const bool hadState = !activeModeId_.isEmpty() || refreshRateSwitched_ || refreshRateHz_ > 0;
    activeDisplayId_.clear();
    activeModeId_.clear();
    activeTargetFps_ = 0;
    refreshRateSwitched_ = false;
    refreshRateHz_ = 0;
    if (hadState) {
        emit refreshRateChanged();
        emit informationLineChanged();
    }
}

void VideoPlaybackEngine::beginRefreshRateSwitch(double videoFrameRate)
{
    if (std::isfinite(videoFrameRate) && videoFrameRate > 0) lastFrameRate_ = videoFrameRate;
    if (!refreshRateMatchingEnabled_ || !std::isfinite(videoFrameRate) || videoFrameRate <= 0) return;
    if (displayModeController_ == nullptr || !displayModeController_->isSupported()) {
        lastRefreshCommand_ = QStringLiteral("Refresh-rate matching is not supported by the %1 backend.")
                                  .arg(displayModeController_ != nullptr
                                           ? displayModeController_->backendName() : QStringLiteral("display"));
        return;
    }
    if (!activeModeId_.isEmpty() || refreshRateSwitched_) {
        const double activeTarget = activeTargetFps_;
        if (activeTarget > 0 && std::abs(activeTarget - videoFrameRate) / videoFrameRate
                <= DisplayModeController::kMaxRelativeDifference + 1e-12) {
            return;
        }
        restoreRefreshRate();
    }
    const QList<DisplayMode> beforeModes = displayModeController_->availableModes(displayId_);
    QString currentId;
    for (const DisplayMode &mode : beforeModes) {
        if (mode.isCurrent) {
            currentId = mode.id;
            break;
        }
    }
    QString error;
    QString appliedId;
    if (!displayModeController_->switchToRefreshRate(displayId_, videoFrameRate,
                                                     DisplayModeController::kMaxRelativeDifference,
                                                     &appliedId, &error)) {
        lastRefreshCommand_ = error;
        return;
    }
    double targetHz = videoFrameRate;
    for (const DisplayMode &mode : beforeModes) {
        if (mode.id == appliedId) {
            targetHz = mode.refreshHz;
            break;
        }
    }
    const bool changed = !appliedId.isEmpty() && appliedId != currentId;
    if (changed) {
        activeDisplayId_ = displayId_;
        activeModeId_ = appliedId;
        activeTargetFps_ = videoFrameRate;
        refreshRateSwitched_ = true;
        lastRefreshCommand_ = appliedId;
    } else {
        activeDisplayId_.clear();
        activeModeId_.clear();
        activeTargetFps_ = 0;
        refreshRateSwitched_ = false;
        lastRefreshCommand_ = appliedId;
    }
    refreshRateHz_ = targetHz;
    emit refreshRateChanged();
    emit informationLineChanged();
}

void VideoPlaybackEngine::applyTrackSelection()
{
    if (presentationActive_) {
        trackSelectionPending_ = false;
        return;
    }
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
    const QString selectedKey = delivery_.selectedSubtitleKey.isEmpty()
        ? request_.selectedSubtitleKey : delivery_.selectedSubtitleKey;
    const bool burnIn = delivery_.subtitleDelivery == QStringLiteral("burn-in");
    const bool sidecar = isSidecarSubtitleKey(selectedKey)
        && (delivery_.subtitleDelivery.isEmpty() || delivery_.subtitleDelivery == QStringLiteral("independent"));
    if (burnIn || delivery_.subtitleDelivery == QStringLiteral("off")) {
        backend_->selectSubtitleTrack(-1);
    } else if (sidecar) {
        // The fetched sidecar selects itself once prepared; keep embedded subtitles off meanwhile.
        backend_->selectSubtitleTrack(-1);
    } else if (request_.subtitleStreamIndex) {
        const int subtitleIndex = *request_.subtitleStreamIndex;
        if (subtitleIndex < 0) backend_->selectSubtitleTrack(-1);
        else if (!backend_->selectTrackByStreamIndex(QStringLiteral("sub"), subtitleIndex)) selected = false;
    }
    if (selected) trackSelectionPending_ = false;
}

void VideoPlaybackEngine::startSubtitleForDelivery()
{
    if (!backend_ || presentationActive_) return;
    if (delivery_.subtitleDelivery == QStringLiteral("burn-in")
        || delivery_.subtitleDelivery == QStringLiteral("off")) {
        return;
    }
    const QString key = delivery_.selectedSubtitleKey.isEmpty()
        ? request_.selectedSubtitleKey : delivery_.selectedSubtitleKey;
    if (!isSidecarSubtitleKey(key)) return;
    startSidecarLoad(key, request_.subtitleFontKeys, request_.subtitleTitle, request_.subtitleLanguage,
                     request_.selectedSubtitleRevision);
}

void VideoPlaybackEngine::startSidecarLoad(const QString &key, const QStringList &fontKeys,
                                           const QString &title, const QString &language,
                                           const QString &expectedRevision, bool allowRevisionFallback)
{
    clearSidecarSubtitle();
    const int serial = ++sidecarSerial_;
    sidecarKey_ = key;
    sidecarTitle_ = title;
    sidecarLanguage_ = language;
    if (api_ == nullptr) {
        failSubtitle(QStringLiteral("No authenticated API client is available."));
        return;
    }
    if (!subtitleLoader_) subtitleLoader_ = std::make_unique<SubtitleAssetLoader>(api_, this);
    else subtitleLoader_->setApiClient(api_);
    subtitleLoader_->load(request_.videoId, key, request_.party, expectedRevision, fontKeys,
                          [this, serial, key, fontKeys, title, language, allowRevisionFallback,
                           hadExpectedRevision = !expectedRevision.isEmpty()]
                          (const SubtitleAssetBundle &bundle) {
        if (serial != sidecarSerial_ || stopping_) return;
        if (!bundle.ok) {
            if (bundle.revisionChanged && hadExpectedRevision && allowRevisionFallback) {
                // A listing or remote revision can name different bytes than the signed sidecar
                // asset; sign the current asset once more without binding it to that stale value.
                startSidecarLoad(key, fontKeys, title, language, QString(), false);
                return;
            }
            failSubtitle(bundle.error.isEmpty()
                     ? QStringLiteral("Subtitle preparation failed. Select the track to retry.")
                     : bundle.error);
            return;
        }
        auto directory = std::make_unique<QTemporaryDir>();
        if (!directory || !directory->isValid()) {
            failSubtitle(QStringLiteral("Subtitle preparation failed. Select the track to retry."));
            return;
        }
        const QString extension = bundle.format == QStringLiteral("ass")
            ? QStringLiteral(".ass") : QStringLiteral(".vtt");
        const QString path = directory->filePath(QStringLiteral("subtitle-%1%2").arg(serial).arg(extension));
        QFile subtitleFile(path);
        if (!subtitleFile.open(QIODevice::WriteOnly | QIODevice::Truncate)
            || subtitleFile.write(bundle.bytes) != bundle.bytes.size()) {
            subtitleFile.close();
            failSubtitle(QStringLiteral("Subtitle preparation failed. Select the track to retry."));
            return;
        }
        subtitleFile.close();
        QString fontsDirectory;
        if (!bundle.fonts.isEmpty()) {
            fontsDirectory = directory->filePath(QStringLiteral("fonts"));
            if (!QDir().mkpath(fontsDirectory)) {
                failSubtitle(QStringLiteral("Subtitle preparation failed. Select the track to retry."));
                return;
            }
            for (const SubtitleFontAsset &font : bundle.fonts) {
                const QString fontExtension = font.mimeType.contains(QStringLiteral("otf"), Qt::CaseInsensitive)
                    || font.mimeType.contains(QStringLiteral("opentype"), Qt::CaseInsensitive)
                    ? QStringLiteral(".otf") : QStringLiteral(".ttf");
                QFile fontFile(QDir(fontsDirectory).filePath(font.key + fontExtension));
                if (!fontFile.open(QIODevice::WriteOnly | QIODevice::Truncate)
                    || fontFile.write(font.bytes) != font.bytes.size()) {
                    fontFile.close();
                    failSubtitle(QStringLiteral("Subtitle preparation failed. Select the track to retry."));
                    return;
                }
                fontFile.close();
            }
        }
        sidecarDir_ = std::move(directory);
        sidecarPath_ = path;
        readySidecarPath_ = path;
        readySidecarFontsDir_ = fontsDirectory;
        sidecarReadyToApply_ = true;
        applyReadySidecar();
    });
}

void VideoPlaybackEngine::clearSidecarSubtitle(bool removeTracks)
{
    ++sidecarSerial_;
    if (subtitleLoader_) subtitleLoader_->cancel();
    if (removeTracks && sidecarLoaded_ && backend_) {
        backend_->removeExternalSubtitles();
    }
    sidecarLoaded_ = false;
    sidecarReadyToApply_ = false;
    sidecarKey_.clear();
    sidecarTitle_.clear();
    sidecarLanguage_.clear();
    sidecarPath_.clear();
    readySidecarPath_.clear();
    readySidecarFontsDir_.clear();
    sidecarDir_.reset();
}

void VideoPlaybackEngine::applyReadySidecar()
{
    if (!sidecarReadyToApply_ || !mediaFileLoaded_ || !backend_ || presentationActive_) return;
    if (state_ == QStringLiteral("error") || state_ == QStringLiteral("idle")
        || state_ == QStringLiteral("ended")) {
        return;
    }
    if (sidecarLoaded_) {
        backend_->removeExternalSubtitles();
        sidecarLoaded_ = false;
    }
    if (!readySidecarFontsDir_.isEmpty()) {
        backend_->setPropertyString(QStringLiteral("sub-fonts-dir"), readySidecarFontsDir_);
    }
    if (!backend_->addSubtitleFile(readySidecarPath_, sidecarTitle_, sidecarLanguage_)) {
        failSubtitle(QStringLiteral("The selected subtitle could not be loaded."));
        return;
    }
    sidecarLoaded_ = true;
    sidecarReadyToApply_ = false;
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
    if (!std::isfinite(position) || position < 0 || holdBackendPaused_) return;
    position_ = mediaStart_ + position;
    emit positionChanged();
    if (presentationActive_) return;
    const bool playing = state_ == QStringLiteral("playing") && !paused_ && backend_ && !backend_->isPaused();
    activeReporter().tick(position_, playing);
}

void VideoPlaybackEngine::onBackendDuration(double duration)
{
    if (!std::isfinite(duration) || duration < 0 || holdBackendPaused_
        || durationFromSource_) {
        return;
    }
    duration_ = mediaStart_ + duration;
    emit durationChanged();
}

void VideoPlaybackEngine::onBackendPause(bool paused)
{
    if (holdBackendPaused_ || paused_ == paused) return;
    paused_ = paused;
    if (state_ == QStringLiteral("playing") || state_ == QStringLiteral("paused")) {
        state_ = paused ? QStringLiteral("paused") : QStringLiteral("playing");
        emit stateChanged();
    }
    emit pausedChanged();
}

void VideoPlaybackEngine::onBackendFileLoaded()
{
    if (!backend_ || holdBackendPaused_) return;
    mediaFileLoaded_ = true;
    if (state_ == QStringLiteral("loading") || state_ == QStringLiteral("negotiating")) {
        state_ = paused_ ? QStringLiteral("paused") : QStringLiteral("playing");
        emit stateChanged();
    }
    const double duration = backend_->duration();
    if (!durationFromSource_ && std::isfinite(duration) && duration >= 0) {
        duration_ = duration;
        emit durationChanged();
    }
    const double position = backend_->position();
    if (std::isfinite(position) && position >= 0) {
        position_ = mediaStart_ + position;
        emit positionChanged();
    }
    applyTrackSelection();
    applyReadySidecar();
    refreshBackendDetails();
    renewBurnedInSubtitle();
}

void VideoPlaybackEngine::onBackendPlaybackRestarted()
{
    // A stream that is being replaced can still restart, and its picture is not the awaited one.
    if (!mediaFileLoaded_ || holdBackendPaused_ || renegotiating_ || negotiationInFlight_) return;
    endWait();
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
    const bool failed = reason == QStringLiteral("error");
    // Loading another file and stopping end the current one too, with reasons of their own.
    if (!failed && reason != QStringLiteral("eof")) return;
    if (stopping_ || holdBackendPaused_ || state_ == QStringLiteral("idle")
        || state_ == QStringLiteral("error") || state_ == QStringLiteral("ended")) {
        return;
    }
    if (presentationActive_) {
        if (presentationLoop_ && reason == QStringLiteral("eof")) return;
        const int endedSequence = presentationSequence_;
        if (reason == QStringLiteral("error")) {
            presentationActive_ = false;
            state_ = QStringLiteral("idle");
            if (backend_) backend_->stop();
            emit stateChanged();
            emit presentationFailed(endedSequence);
            return;
        }
        position_ = duration_ > 0 ? duration_ : position_;
        emit positionChanged();
        state_ = QStringLiteral("ended");
        paused_ = false;
        emit pausedChanged();
        emit stateChanged();
        emit presentationEnded(endedSequence);
        return;
    }
    if (playsLocalFile()) {
        if (failed) fail(kFileFailed);
        else finish(position_);
        return;
    }
    if (renegotiating_ || negotiationInFlight_) return;
    double endPosition = mediaFileLoaded_ ? mediaStart_ + backend_->position() : position_;
    if (!std::isfinite(endPosition) || endPosition < 0) endPosition = position_;
    // A connection that breaks ends the stream as well, often without an error.
    const bool early = duration_ > 0 ? endPosition < duration_ - (failed ? 0.5 : kEndToleranceSeconds) : failed;
    if (!early) {
        finish(endPosition);
        return;
    }
    barrenLoads_ = std::abs(endPosition - loadedAt_) < 1.0 ? barrenLoads_ + 1 : 0;
    if (barrenLoads_ > 1) {
        fail(QStringLiteral("The server stopped sending this video before its end."));
        return;
    }
    beginRenegotiation(delivery_.kind == DeliveryKind::Encoded ? DeliveryPurpose::EncodedEnd : DeliveryPurpose::Expiry,
                       endPosition, paused_);
}

/**
 * mpv's keep-open leaves a finished title loaded, so resume() starts it again and a skip goes on from there.
 */
void VideoPlaybackEngine::finish(double position)
{
    position_ = duration_ > 0 ? duration_ : position;
    emit positionChanged();
    activeReporter().ended(position_);
    endWait();
    state_ = QStringLiteral("ended");
    paused_ = true;
    backend_->setPaused(true);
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
    } else if (name == QStringLiteral("eof-reached")) {
        // With keep-open mpv sends no end-file event for a file that has played through.
        if (value.toBool() && mediaFileLoaded_) onBackendEndFile(QStringLiteral("eof"));
    } else if (name == QStringLiteral("demuxer-cache-time")) {
        if (holdBackendPaused_ || presentationActive_) return;
        bool known = false;
        const double until = value.toDouble(&known);
        setBufferedUntil(known && std::isfinite(until) && until > 0 ? mediaStart_ + until : 0);
    } else if (name == QStringLiteral("paused-for-cache")) {
        if (value.toBool()) {
            if (!wait_ && !paused_ && !presentationActive_ && state_ == QStringLiteral("playing")) {
                beginWait(QStringLiteral("stall"));
            }
        } else if (wait_ && wait_->cause == QStringLiteral("stall") && mediaFileLoaded_ && !renegotiating_) {
            endWait();
        }
    } else if (name == QStringLiteral("hwdec-current") || name == QStringLiteral("frame-drop-count")) {
        refreshBackendDetails();
    }
}

void VideoPlaybackEngine::failSubtitle(const QString &message)
{
    clearSidecarSubtitle();
    request_.selectedSubtitleKey.clear();
    request_.selectedSubtitleRevision.clear();
    request_.subtitleFontKeys.clear();
    request_.subtitleTitle.clear();
    request_.subtitleLanguage.clear();
    request_.subtitleStreamIndex = -1;
    delivery_.selectedSubtitleKey.clear();
    delivery_.subtitleDelivery = QStringLiteral("off");
    emit deliveryChanged();
    emit subtitleFailed(message);
}

void VideoPlaybackEngine::fail(const QString &message, const QString &reason)
{
    errorMessage_ = message;
    errorReason_ = reason;
    endWait();
    setBufferedUntil(0);
    clearEncodedSignWait();
    releaseEncodedSession();
    holdBackendPaused_ = false;
    ++negotiationSerial_;
    encodedJobIds_.clear();
    renegotiating_ = false;
    negotiationInFlight_ = false;
    ++sidecarSerial_;
    if (subtitleLoader_) subtitleLoader_->cancel();
    sidecarLoaded_ = false;
    sidecarReadyToApply_ = false;
    sidecarKey_.clear();
    sidecarPath_.clear();
    readySidecarPath_.clear();
    readySidecarFontsDir_.clear();
    sidecarDir_.reset();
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

QVariantList VideoPlaybackEngine::chapters() const
{
    return backend_ ? backend_->property(QStringLiteral("chapter-list")).toList() : QVariantList();
}

QString VideoPlaybackEngine::outputRange() const
{
    return outputPlan_.dynamicRange.isEmpty() ? outputCaps_.dynamicRange() : outputPlan_.dynamicRange;
}

QString VideoPlaybackEngine::deliveryKind() const
{
    return delivery_.valid ? deliveryKindName(delivery_.kind) : QString();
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
