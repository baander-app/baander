#include "playback/video_playback_engine.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <utility>

namespace baander::playback {

namespace {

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

client::VideoRequest VideoPlaybackRequest::toCore() const
{
    client::VideoRequest converted{
        .videoId = core::toCore(videoId),
        .title = core::toCore(title),
        .titleKind = core::toCore(titleKind),
        .titleId = core::toCore(titleId),
        .sourceGeneration = core::toCore(sourceGeneration),
        .requestId = core::toCore(requestId),
        .discTitle = discTitle,
        .discTracks = {},
        .startPosition = startPosition,
        .startPaused = startPaused,
        .frameRate = frameRate,
        .qualityTier = qualityTier.transform(core::toCore),
        .audioStreamIndex = audioStreamIndex,
        .subtitle = {
            .key = core::toCore(selectedSubtitleKey),
            .revision = core::toCore(selectedSubtitleRevision),
            .stream = subtitleStreamIndex,
            .title = core::toCore(subtitleTitle),
            .language = core::toCore(subtitleLanguage),
            .fontKeys = core::listToCore(subtitleFontKeys),
        },
        .audioOffsetMs = audioOffsetMs,
        .subtitleOffsetMs = subtitleOffsetMs,
        .subtitleRendererSupported = subtitleRendererSupported,
        .party = core::toCore(party),
        .localFile = core::toCore(localFile),
        .downloadId = core::toCore(downloadId),
    };
    if (discTracks) {
        converted.discTracks = client::DiscTracks{
            .audioStream = discTracks->audioStream,
            .audioLanguage = core::toCore(discTracks->audioLanguage),
            .subtitleStream = discTracks->subtitleStream,
            .subtitleLanguage = core::toCore(discTracks->subtitleLanguage),
        };
    }
    return converted;
}

VideoPlaybackEngine::VideoPlaybackEngine(QObject *parent)
    : QObject(parent)
    , displayModeController_(createPlatformDisplayModeController())
    , player_([this] { return mpvOptions(); })
    , video_(core::appLoop(), player_, reporter_.coreProgress(), DestinationCapabilities::tvBox())
{
#if defined(Q_OS_MACOS) || defined(Q_OS_WIN)
    setNativeWindowPossible(false);
#endif
    connect(&player_, &MpvVideoPlayer::opening, this, &VideoPlaybackEngine::beginRefreshRateSwitch);
    connect(&player_, &MpvVideoPlayer::frameRateFound, this, &VideoPlaybackEngine::beginRefreshRateSwitch);
    connect(&player_, &MpvVideoPlayer::closed, this, [this] {
        frameRate_ = 0;
        restoreRefreshRate();
    });
    connect(&player_, &MpvVideoPlayer::tracksChanged, this, &VideoPlaybackEngine::tracksChanged);
    connect(&player_, &MpvVideoPlayer::statisticsChanged, this, &VideoPlaybackEngine::informationLineChanged);
    connect(this, &VideoPlaybackEngine::informationLineChanged, this, [this] {
        // A player that has closed its film knows no decoder.
        if (!player_.decoder().isEmpty()) lastInformationLine_ = informationLine();
    });
    connect(&player_, &MpvVideoPlayer::clientMessage, this, &VideoPlaybackEngine::clientMessage);
    connect(&player_, &MpvVideoPlayer::renderUpdateRequested, this, &VideoPlaybackEngine::renderUpdateRequested);
    connect(&player_, &MpvVideoPlayer::prepared, this, &VideoPlaybackEngine::renderUpdateRequested);
    scope_.connect(video_.changed, [this](const client::VideoChange &change) { videoChanged(change); });
}

VideoPlaybackEngine::~VideoPlaybackEngine()
{
    scope_.restart();
    destroyRenderContext();
    video_.stop();
}

void VideoPlaybackEngine::setApiClient(core::ApiClient *api)
{
    disconnect(apiDestroyed_);
    reporter_.setApiClient(api);
    video_.setApiClient(api == nullptr ? nullptr : &api->coreClient());
    if (api != nullptr) apiDestroyed_ = connect(api, &QObject::destroyed, this, [this] { setApiClient(nullptr); });
}

void VideoPlaybackEngine::setAuthority(core::PlaybackAuthority *authority)
{
    disconnect(authorityDestroyed_);
    video_.setAuthority(authority == nullptr ? nullptr : &authority->coreAuthority());
    if (authority != nullptr) {
        authorityDestroyed_ = connect(authority, &QObject::destroyed, this, [this] { video_.setAuthority(nullptr); });
    }
}

// What plays.

void VideoPlaybackEngine::play(const VideoPlaybackRequest &request)
{
    video_.play(request.toCore());
}

void VideoPlaybackEngine::playVideo(const QVariantMap &map)
{
    play(VideoPlaybackRequest::fromVariantMap(map));
}

void VideoPlaybackEngine::playPresentation(const QUrl &source, bool loop, int sequence)
{
    video_.playPresentation(core::toCore(source.isLocalFile() ? source.toLocalFile() : source.toString()), loop, sequence);
}

void VideoPlaybackEngine::pause()
{
    video_.pause();
}

void VideoPlaybackEngine::resume()
{
    video_.resume();
}

void VideoPlaybackEngine::togglePause()
{
    video_.togglePause();
}

void VideoPlaybackEngine::seek(double positionSeconds)
{
    video_.seek(positionSeconds);
}

void VideoPlaybackEngine::seekRelative(double deltaSeconds)
{
    video_.seekRelative(deltaSeconds);
}

void VideoPlaybackEngine::stop()
{
    video_.stop();
}

void VideoPlaybackEngine::checkDeliveryExpiry()
{
    video_.checkExpiry();
}

void VideoPlaybackEngine::retry()
{
    video_.retry();
}

bool VideoPlaybackEngine::selectQualityTier(const QString &qualityTier)
{
    return video_.selectQuality(core::toCore(qualityTier));
}

bool VideoPlaybackEngine::selectAudioTrack(int streamIndex)
{
    return video_.selectAudio(streamIndex);
}

bool VideoPlaybackEngine::selectSubtitleTrack(int streamIndex, const QString &key, const QStringList &fontKeys,
                                              const QString &title, const QString &language)
{
    return video_.selectSubtitle({
        .key = key == QStringLiteral("off") ? std::string() : core::toCore(key),
        .revision = {},
        .stream = streamIndex,
        .title = core::toCore(title),
        .language = core::toCore(language),
        .fontKeys = core::listToCore(fontKeys),
    });
}

void VideoPlaybackEngine::setVolume(double volume)
{
    video_.setVolume(volume);
}

void VideoPlaybackEngine::setSpeed(double speed)
{
    video_.setSpeed(speed);
}

void VideoPlaybackEngine::setSubtitleOffsetMs(int milliseconds)
{
    video_.setSubtitleOffset(milliseconds);
}

void VideoPlaybackEngine::setAudioOffsetMs(int milliseconds)
{
    video_.setAudioOffset(milliseconds);
}

void VideoPlaybackEngine::videoChanged(const client::VideoChange &change)
{
    if (change.state) emit stateChanged();
    if (change.paused) emit pausedChanged();
    if (change.quality) emit qualityTierChanged();
    if (change.timing) emit trackTimingChanged();
    if (change.delivery) emit deliveryChanged();
    if (change.duration) emit durationChanged();
    if (change.position) emit positionChanged();
    if (change.buffered) emit bufferedUntilChanged();
    if (change.waiting) emit waitingChanged();
    if (change.volume) emit volumeChanged();
    if (change.output) emit informationLineChanged();
    if (change.fileProgress) {
        emit fileProgressed(core::toQt(change.fileProgress->downloadId), change.fileProgress->position,
                            change.fileProgress->ended ? QStringLiteral("end") : QStringLiteral("pause"));
    }
    if (!change.subtitleFailure.empty()) emit subtitleFailed(core::toQt(change.subtitleFailure));
    if (change.failed) emit errorOccurred(errorMessage());
    if (change.finished) emit finished();
    if (change.endedPresentation) emit presentationEnded(*change.endedPresentation);
    if (change.failedPresentation) emit presentationFailed(*change.failedPresentation);
    if (change.released) emit released();
}

QString VideoPlaybackEngine::deliveryKind() const
{
    return video_.delivery() ? deliveryKindName(video_.delivery()->kind) : QString();
}

QVariantMap VideoPlaybackEngine::waiting() const
{
    const std::optional<client::VideoWait> &wait = video_.waiting();
    if (!wait) return {};
    QVariantMap map{
        {QStringLiteral("cause"), core::toQt(client::waitCauseName(wait->cause))},
        {QStringLiteral("change"), core::toQt(client::waitChangeName(wait->changed))},
        {QStringLiteral("stage"), core::toQt(wait->stage)},
        {QStringLiteral("startedAt"), static_cast<qint64>(wait->since.time_since_epoch().count())},
    };
    if (wait->target) map.insert(QStringLiteral("target"), *wait->target);
    return map;
}

// mpv and its picture.

QMap<QString, QString> VideoPlaybackEngine::mpvOptions()
{
    outputCaps_ = injectedCapabilities_ ? *injectedCapabilities_ : detectOutputCapabilities();
    emit informationLineChanged();
    QMap<QString, QString> options = usesRenderContext()
        ? buildRenderContextVideoMpvOptions(*outputCaps_, mpvOverrides_, inputConfPath_)
        : buildVideoMpvOptions(*outputCaps_, mpvOverrides_, inputConfPath_);
    if (output_ == Output::None) options.insert(QStringLiteral("vo"), QStringLiteral("null"));
    if (!hardwareDecoding_) options.insert(QStringLiteral("hwdec"), QStringLiteral("no"));
    if (choosesScreen()) options.insert(QStringLiteral("fs-screen-name"), displayId_);
    return options;
}

void VideoPlaybackEngine::setOutputCapabilities(const OutputCapabilities &capabilities)
{
    injectedCapabilities_ = capabilities;
    outputCaps_ = capabilities;
    emit informationLineChanged();
}

void VideoPlaybackEngine::setNativeWindowPossible(bool possible)
{
    if (nativeWindowPossible_ == possible) return;
    nativeWindowPossible_ = possible;
    const VideoRenderMode before = renderMode_;
    if (!possible) setRenderMode(VideoRenderMode::RenderContext);
    if (renderMode_ == before) emit renderModeChanged();
}

void VideoPlaybackEngine::setRenderMode(VideoRenderMode mode)
{
    if (!nativeWindowPossible_) mode = VideoRenderMode::RenderContext;
    if (renderMode_ == mode) return;
    renderMode_ = mode;
    updateOutput();
    emit renderModeChanged();
    emit informationLineChanged();
}

void VideoPlaybackEngine::setRenderContextReady(bool ready)
{
    if (ready && !usesRenderContext()) return;
    if (renderContextReady_ != ready) {
        renderContextReady_ = ready;
        updateOutput();
    }
    if (!ready) emit renderContextLeft();
}

void VideoPlaybackEngine::updateOutput()
{
    if (usesRenderContext()) return setOutput(renderContextReady_ ? Output::RenderContext : Output::None);
    if (output_ == Output::NativeWindow) return;
    // Freeing a context that mpv still draws into would end the video track.
    setOutput(Output::None);
    renderContextReady_ = false;
    emit renderContextLeft();
    setOutput(Output::NativeWindow);
}

void VideoPlaybackEngine::setOutput(Output output)
{
    if (output_ == output) return;
    output_ = output;
    player_.changeOutput();
}

bool VideoPlaybackEngine::createRenderContext(mpv_render_param *params)
{
    return wantsRenderContext() && player_.backend()->createRenderContext(params);
}

bool VideoPlaybackEngine::renderFrame(mpv_render_param *params)
{
    return player_.backend() != nullptr && player_.backend()->renderFrame(params);
}

void VideoPlaybackEngine::reportFlip()
{
    if (player_.backend() != nullptr) player_.backend()->reportFlip();
}

void VideoPlaybackEngine::destroyRenderContext()
{
    if (player_.backend() == nullptr) return;
    // A window that is destroyed takes its context along before anything else hears of it.
    if (output_ == Output::RenderContext) player_.backend()->setPropertyString(QStringLiteral("vo"), QStringLiteral("null"));
    player_.backend()->destroyRenderContext();
}

bool VideoPlaybackEngine::showsHdr() const
{
    return !usesRenderContext() && outputCaps_ && outputCaps_->hdrAvailable() && video_.isHdr();
}

QString VideoPlaybackEngine::outputRange() const
{
    return showsHdr() ? QStringLiteral("HDR") : QStringLiteral("SDR");
}

QString VideoPlaybackEngine::informationLine() const
{
    if (!outputCaps_) return {};
    QStringList parts;
    // The render context has eight bits in the colours of the window, whatever the screen can show.
    parts.append(usesRenderContext() ? outputRange() : informationLineHeadline(*outputCaps_, showsHdr()));
    if (!player_.decoder().isEmpty()) parts.append(QStringLiteral("decoder %1").arg(player_.decoder()));
    if (refreshRateHz_ > 0) parts.append(QStringLiteral("%1 Hz").arg(refreshRateHz_, 0, 'f', 3));
    parts.append(QStringLiteral("%1 dropped frames").arg(player_.droppedFrames()));
    return parts.join(QStringLiteral(" · "));
}

// The display.

void VideoPlaybackEngine::setFillsScreen(bool fills)
{
    if (fillsScreen_ == fills) return;
    fillsScreen_ = fills;
    if (fills) beginRefreshRateSwitch(frameRate_);
    else restoreRefreshRate();
    emit fillsScreenChanged();
}

void VideoPlaybackEngine::setRefreshRateMatchingEnabled(bool enabled)
{
    if (refreshRateMatchingEnabled_ == enabled) return;
    refreshRateMatchingEnabled_ = enabled;
    if (enabled) beginRefreshRateSwitch(frameRate_);
    else restoreRefreshRate();
}

void VideoPlaybackEngine::setRefreshRateRunner(CommandRunner runner)
{
    restoreRefreshRate();
    displayModeController_ = std::make_unique<KScreenDisplayModeController>(std::move(runner));
}

bool VideoPlaybackEngine::choosesScreen() const
{
    return !displayId_.isEmpty() && !mpvOverrides_.contains(QStringLiteral("fs-screen-name"))
        && !mpvOverrides_.contains(QStringLiteral("fs-screen"));
}

void VideoPlaybackEngine::setDisplayId(const QString &displayId)
{
    if (displayId_ == displayId) return;
    restoreRefreshRate();
    displayId_ = displayId;
    if (choosesScreen()) player_.setScreen(displayId_);
    beginRefreshRateSwitch(frameRate_);
}

void VideoPlaybackEngine::restoreRefreshRate()
{
    QString error;
    if (displayModeController_ != nullptr && !activeModeId_.isEmpty()) {
        displayModeController_->restoreOriginalMode(activeDisplayId_, &error);
    }
    const bool hadState = !activeModeId_.isEmpty() || refreshRateHz_ > 0;
    activeDisplayId_.clear();
    activeModeId_.clear();
    activeTargetFps_ = 0;
    refreshRateHz_ = 0;
    if (hadState) {
        emit refreshRateChanged();
        emit informationLineChanged();
    }
}

void VideoPlaybackEngine::beginRefreshRateSwitch(double videoFrameRate)
{
    if (!std::isfinite(videoFrameRate) || videoFrameRate <= 0) return;
    frameRate_ = videoFrameRate;
    if (!fillsScreen_ || !refreshRateMatchingEnabled_ || displayModeController_ == nullptr || !displayModeController_->isSupported()) return;
    if (!activeModeId_.isEmpty()) {
        if (std::abs(activeTargetFps_ - videoFrameRate) / videoFrameRate <= DisplayModeController::kMaxRelativeDifference + 1e-12) return;
        restoreRefreshRate();
    }
    const QList<DisplayMode> modes = displayModeController_->availableModes(displayId_);
    QString error;
    QString appliedId;
    if (!displayModeController_->switchToRefreshRate(displayId_, videoFrameRate, DisplayModeController::kMaxRelativeDifference,
                                                     &appliedId, &error)) {
        return;
    }
    const auto applied = std::ranges::find(modes, appliedId, &DisplayMode::id);
    if (!appliedId.isEmpty() && (applied == modes.cend() || !applied->isCurrent)) {
        activeDisplayId_ = displayId_;
        activeModeId_ = appliedId;
        activeTargetFps_ = videoFrameRate;
    }
    refreshRateHz_ = applied == modes.cend() ? videoFrameRate : applied->refreshHz;
    emit refreshRateChanged();
    emit informationLineChanged();
}

} // namespace baander::playback
