#include "baander/client/playback/video_playback.h"

#include "baander/client/media/playback_information.h"
#include "baander/client/media/signed_url.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

constexpr int kMaxOffsetMs = 10'000;
/** The length a source names covers its longest track, so the picture can stop some seconds before it. */
constexpr double kEndToleranceSeconds = 10;
/** A stream that failed so close to its end has played through. */
constexpr double kFailedEndToleranceSeconds = 0.5;
/** A stream that ended this close to its start has brought nothing. */
constexpr double kProgressSeconds = 1;
/** The server refuses an address from its expiry on, and a timer may fire a moment early. */
constexpr milliseconds kExpiryMargin{25};
constexpr milliseconds kLongestExpiryWait = std::chrono::hours(24);

constexpr const char *kCannotPlay = "This device cannot play the video.";
constexpr const char *kFileCannotPlay = "The offline file could not be played.";
constexpr const char *kGaveUp = "Playback was interrupted and could not reconnect. Try again.";
constexpr const char *kBrokeOff = "The server stopped sending this video before its end.";
constexpr const char *kSubtitleCannotLoad = "The selected subtitle could not be loaded.";

constexpr const char *kDrawnIn = "burn-in";
constexpr const char *kIndependent = "independent";
constexpr const char *kNoSubtitle = "off";

double secondsOf(int offsetMs)
{
    return offsetMs / 1000.0;
}

/** The styles of these formats are lost in a renderer of plain text. */
bool isStyled(std::string_view codec)
{
    return codec == "ass" || codec == "ssa";
}

/** Another quality of the video can still play. */
bool isAboutQuality(std::string_view reason)
{
    return reason == "requested_quality_unavailable" || reason == "requested_quality_requires_encoding";
}

/** The stream with its place among those of its kind. A file beside the video has no index and does not count. */
template<class Track>
TrackChoice choiceAmong(const std::vector<Track> &tracks, TrackKind kind, int stream)
{
    TrackChoice choice{.kind = kind, .stream = stream};
    const auto found = std::ranges::find(tracks, choice.stream, &Track::index);
    if (found == tracks.end()) return choice;
    for (const Track &track : tracks) {
        if (!track.index) continue;
        ++choice.count;
        if (*track.index < stream) ++choice.place;
    }
    choice.codec = found->codec;
    choice.language = found->language;
    if constexpr (requires { found->channels; }) choice.channels = found->channels;
    return choice;
}

} // namespace

VideoRequest videoOf(std::string videoId, std::string titleKind, std::string titleId, std::string title, double start)
{
    VideoRequest request;
    request.videoId = std::move(videoId);
    request.titleKind = titleKind.empty() ? "movie" : std::move(titleKind);
    request.titleId = titleId.empty() ? request.videoId : std::move(titleId);
    request.title = title.empty() ? request.titleId : std::move(title);
    request.startPosition = std::max(0.0, start);
    return request;
}

std::string_view videoStateName(VideoState state)
{
    switch (state) {
    case VideoState::Idle: return "idle";
    case VideoState::Negotiating: return "negotiating";
    case VideoState::Loading: return "loading";
    case VideoState::Playing: return "playing";
    case VideoState::Paused: return "paused";
    case VideoState::Ended: return "ended";
    case VideoState::Error: return "error";
    }
    return "";
}

std::string_view waitCauseName(VideoWait::Cause cause)
{
    switch (cause) {
    case VideoWait::Cause::Start: return "start";
    case VideoWait::Cause::Skip: return "skip";
    case VideoWait::Cause::Change: return "change";
    case VideoWait::Cause::Stall: return "stall";
    }
    return "";
}

std::string_view waitChangeName(VideoWait::Changed changed)
{
    switch (changed) {
    case VideoWait::Changed::Nothing: return "";
    case VideoWait::Changed::Quality: return "quality";
    case VideoWait::Changed::Audio: return "audio";
    case VideoWait::Changed::Subtitles: return "subtitles";
    }
    return "";
}

VideoPlayback::VideoPlayback(Loop &loop, Player &player, ViewingProgress &progress, DestinationCapabilities capabilities,
                             std::optional<milliseconds> patience)
    : loop_(loop)
    , player_(player)
    , abilities_(player.abilities())
    , progress_(progress)
    , capabilities_(std::move(capabilities))
    , isPatient_(patience.has_value())
    , recovery_(loop, [this](std::function<void(bool)> done) {
        if (api_ == nullptr) return done(false);
        api_->checkLive(std::move(done));
    }, patience.value_or(StreamRecovery::kPatience))
    , expiry_(loop, [this] { checkExpiry(); })
    , fileProgress_(loop, [this](const ProgressReport &report, const std::function<void(bool)> &done) {
        const std::string action = report.body["action"].string();
        // Nothing was observed before the file is open. A skip in a film that plays on needs no report
        // of its own, because the newest report replaces those before it.
        if (loaded_ && (action != "seek" || paused_)) {
            change_.fileProgress = FileProgress{
                .downloadId = report.videoId, .position = report.body["positionSeconds"].number(), .ended = action == "end"};
        }
        done(true);
    })
    , encoded_(loop, sessionEvents())
{
    player_.setHandlers(handlers());
    scope_.connect(recovery_.workingChanged, [this] { const Update update(*this); change_.waiting = true; });
    scope_.connect(recovery_.loadRequested, [this](double) {
        const Update update(*this);
        if (isAwaited()) ask_();
        else askDelivery();
    });
    scope_.connect(recovery_.gaveUp, [this] { const Update update(*this); fail(kGaveUp); });
}

VideoPlayback::~VideoPlayback()
{
    player_.setHandlers({});
}

void VideoPlayback::endUpdate()
{
    if (--updates_ > 0 || change_ == VideoChange()) return;
    const VideoChange change = std::exchange(change_, {});
    changed(change);
}

PlayerHandlers VideoPlayback::handlers()
{
    const auto during = [this](auto handler) {
        return scope_.callback([this, handler](const auto &...arguments) {
            const Update update(*this);
            (this->*handler)(arguments...);
        });
    };
    const auto keep = [this](auto field) {
        return scope_.callback([this, field](ItemId id, auto value) {
            const Update update(*this);
            if (!isCurrent(id) || this->*field == value) return;
            this->*field = value;
            change_.output = true;
        });
    };
    PlayerHandlers handlers;
    handlers.started = during(&VideoPlayback::started);
    handlers.settled = during(&VideoPlayback::settled);
    handlers.ended = during(&VideoPlayback::ended);
    handlers.position = during(&VideoPlayback::moved);
    handlers.duration = during(&VideoPlayback::durationFound);
    handlers.pauseChanged = during(&VideoPlayback::pausedByPlayer);
    handlers.waitingChanged = during(&VideoPlayback::waitingChanged);
    handlers.buffered = during(&VideoPlayback::bufferedTo);
    handlers.contentsChanged = during(&VideoPlayback::contentsFound);
    handlers.frameRate = keep(&VideoPlayback::frameRate_);
    handlers.hdrChanged = keep(&VideoPlayback::hdr_);
    handlers.passthroughChanged = keep(&VideoPlayback::passthrough_);
    handlers.silentChanged = keep(&VideoPlayback::silent_);
    return handlers;
}

EncodedSession::Events VideoPlayback::sessionEvents()
{
    return {
        .ready = [this](const SignedStream &stream) { const Update update(*this); streamReady(stream); },
        .preparing = [this](const std::string &stage) {
            // The delivery that is asked for replaces this session.
            if (asking_) return;
            const Update update(*this);
            if (!stage.empty()) setStage(stage);
            if (encoded_.isRunning() && state_ == VideoState::Negotiating) setState(VideoState::Loading);
        },
        .expired = [this](const Failure &failure, bool proven) { const Update update(*this); sessionExpired(failure, proven); },
        .failed = [this](const Failure &failure, bool outage) { const Update update(*this); requestFailed(failure, outage); },
        .released = [this] { const Update update(*this); change_.released = true; },
    };
}

void VideoPlayback::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    const Update update(*this);
    api_ = api;
    delivering_.restart();
    encoded_.setApiClient(api);
    subtitles_.reset();
    if (api == nullptr) return;
    subtitles_.emplace(loop_, *api);
    // Nothing answers what the client before was asked, and its encoded session has nobody to keep it.
    if (!asking_ && !hasLostSession()) return;
    asking_ = renewing_ = false;
    renew();
}

void VideoPlayback::setAuthority(PlaybackAuthority *authority)
{
    authority_ = authority == nullptr ? &nobody_ : authority;
}

void VideoPlayback::setFileTracks(std::vector<AudioTrack> audio, std::vector<SubtitleTrack> subtitles)
{
    fileAudio_ = std::move(audio);
    fileSubtitles_ = std::move(subtitles);
}

// What the viewer asks for.

void VideoPlayback::play(VideoRequest request)
{
    const Update update(*this);
    begin();
    request_ = std::move(request);
    request_.startPosition = std::max(0.0, request_.startPosition);
    if (request_.requestId.empty()) request_.requestId = loop_.uuid();
    next_ = {request_.startPosition, request_.startPaused};
    streamStart_ = next_.position;
    setPosition(next_.position);
    waitFor(VideoWait::Cause::Start, next_.position);
    change_.quality = change_.timing = change_.delivery = change_.duration = change_.contents = change_.output = true;

    // What a member watches with a party is no part of their own history.
    const bool isOwn = !playsLocalFile() && request_.party.empty();
    progress_.watch({.videoId = isOwn ? request_.videoId : std::string(), .titleKind = request_.titleKind,
                     .titleId = request_.titleId, .sourceGeneration = request_.sourceGeneration});
    fileProgress_.watch({.videoId = playsLocalFile() ? request_.downloadId : std::string(), .titleKind = request_.titleKind,
                         .titleId = request_.titleId, .sourceGeneration = {}});

    if (const auto ready = player_.prepare(); !ready) return fail(ready.error().empty() ? kCannotPlay : ready.error());
    setState(VideoState::Negotiating);
    if (playsLocalFile()) load(request_.localFile, {}, 0);
    else askDelivery();
}

void VideoPlayback::awaitStart(VideoRequest title)
{
    const Update update(*this);
    // Nobody pauses what waits from here on, so the server learns now how far it was watched.
    if (isActive() && seen_ && !paused_) report("pause", isShown() ? shownPosition() : position_);
    begin();
    request_ = std::move(title);
    setState(VideoState::Idle);
    setPosition(std::max(0.0, request_.startPosition));
    setPaused(request_.startPaused);
    waitFor(VideoWait::Cause::Start, position_);
    change_.delivery = change_.duration = change_.contents = true;
}

bool VideoPlayback::awaitServer(std::function<void()> ask)
{
    if (!waits() || !isAwaited()) return false;
    const Update update(*this);
    ask_ = std::move(ask);
    waitForServer();
    return true;
}

void VideoPlayback::playPresentation(const std::string &source, bool loops, int number)
{
    const Update update(*this);
    if (source.empty()) {
        change_.failedPresentation = number;
        return;
    }
    begin();
    endWait();
    setPosition(0);
    setPaused(false);
    change_.delivery = change_.duration = change_.contents = change_.output = true;
    presentation_ = {number, loops};
    if (!player_.prepare()) return presentationOver(true);
    setState(VideoState::Loading);
    item_ = ++lastItem_;
    if (!player_.open({.id = item_, .url = source, .loops = loops, .staysAtEnd = true, .isVideo = true}, false)) presentationOver(true);
}

void VideoPlayback::pause()
{
    if (offered(PlaybackIntent::Action::Pause)) return;
    const Update update(*this);
    pauseHere();
}

void VideoPlayback::resume()
{
    if (offered(PlaybackIntent::Action::Play)) return;
    const Update update(*this);
    goOn();
}

void VideoPlayback::togglePause()
{
    if (offered(PlaybackIntent::Action::TogglePause)) return;
    const Update update(*this);
    if (paused_) goOn();
    else pauseHere();
}

void VideoPlayback::seek(double seconds)
{
    if (!std::isfinite(seconds) || offered(PlaybackIntent::Action::Seek, seconds)) return;
    const Update update(*this);
    moveTo(seconds);
}

void VideoPlayback::seekRelative(double seconds)
{
    seek(position_ + seconds);
}

void VideoPlayback::stop()
{
    const Update update(*this);
    // Quitting and signing out stop a file without a pause, which is what reports its position.
    if (playsLocalFile()) pauseHere();
    close();
    setSpeed(1);
    endWait();
    presentation_.reset();
    setPaused(false);
    setState(VideoState::Idle);
}

void VideoPlayback::reportPlace()
{
    // A file of this device keeps its place here, and stop() stores it.
    if (isActive() && !presentation_) progress_.leave(playhead(), now());
}

void VideoPlayback::retry()
{
    if (!request_.videoId.empty()) play(request_);
}

bool VideoPlayback::offered(PlaybackIntent::Action action, double value) const
{
    authority_->steer();
    if (presentation_ || request_.discTitle || playsLocalFile() || request_.videoId.empty()) return false;
    return authority_->offer({
        .action = action,
        .media = Json::object({{"kind", "video"}, {"publicId", request_.videoId}}),
        .tracks = {},
        .value = value,
        .title = request_.title,
        .start = {},
    });
}

void VideoPlayback::pauseHere()
{
    if (paused_) return;
    const bool waited = recovery_.pause();
    if (isAwaited()) return setPaused(true);
    if (!isActive()) return;
    if (isShown()) setPosition(shownPosition());
    setPaused(true);
    if (isBuffering() || waited) endWait();
    if (state_ != VideoState::Negotiating || waited) setState(VideoState::Paused);
    player_.setPaused(item_, true);
    if (seen_) report("pause", position_);
    if (!asking_) encoded_.setPaused(true, renewing_ ? next_.position : position_);
}

void VideoPlayback::goOn()
{
    if (!paused_) return;
    if (isAwaited()) {
        setPaused(false);
        recovery_.resume();
        return;
    }
    if (state_ == VideoState::Idle || state_ == VideoState::Error) return;
    setPaused(false);
    if (recovery_.isActive()) {
        if (seen_) waitFor(VideoWait::Cause::Stall);
        else waitFor(VideoWait::Cause::Start, position_);
        setState(VideoState::Negotiating);
        recovery_.resume();
        return;
    }
    if (state_ == VideoState::Ended) moveTo(0);
    else if (hasExpired()) renew();
    if (!isPreparing()) player_.setPaused(item_, false);
    if (state_ == VideoState::Paused) setState(isPreparing() || renewing_ ? VideoState::Loading : VideoState::Playing);
    if (!asking_) encoded_.setPaused(false, renewing_ ? next_.position : position_);
}

void VideoPlayback::moveTo(double seconds)
{
    double target = std::max(0.0, seconds);
    if (duration_ > 0) target = std::min(target, duration_);
    if (presentation_) {
        if (!loaded_) return;
        setPosition(target);
        return player_.seek(item_, target);
    }
    if (isAwaited()) {
        setPosition(target);
        return waitFor(VideoWait::Cause::Skip, target);
    }
    const bool isOver = state_ == VideoState::Ended;
    if (isOver) setState(VideoState::Paused);
    if (!isActive()) return;
    setPosition(target);
    next_.position = target;
    waitFor(VideoWait::Cause::Skip, target);
    report("seek", target);
    if (asking_) return hold();
    if (recovery_.isActive()) {
        hold();
        // Nobody asks for a paused video by itself, and its picture has to move.
        if (!recovery_.isWorking()) recovery_.resume();
        return;
    }
    // Nothing kept the stream up to date after the end.
    if (hasLostSession() || (isOver && (!loaded_ || hasExpired() || outdated() != VideoWait::Changed::Nothing))) {
        hold();
        return renew();
    }
    if (isEncoded()) {
        encoded_.moveTo(target, paused_);
        hold();
        if (encoded_.isRunning()) setState(VideoState::Loading);
        return;
    }
    if (isOver) scheduleExpiryCheck();
    // A player takes no seek before it has opened the item, so started() makes this one.
    if (loaded_) player_.seek(item_, target);
}

// The stream.

void VideoPlayback::begin()
{
    close();
    setSpeed(1);
    presentation_.reset();
    delivery_.reset();
    errorMessage_.clear();
    errorReason_.clear();
    contents_.reset();
    notFound_.clear();
    frameRate_ = 0;
    hdr_ = passthrough_ = false;
    duration_ = 0;
    durationKnown_ = false;
    mediaStart_ = 0;
    paused_ = false;
    seen_ = fileRefused_ = false;
    barrenStreams_ = 0;
}

void VideoPlayback::close()
{
    delivering_.restart();
    recovery_.cancel();
    encoded_.release();
    expiry_.stop();
    expires_.reset();
    clearSubtitle();
    if (item_ != 0) player_.close(std::exchange(item_, 0));
    asking_ = renewing_ = held_ = loaded_ = tracksPending_ = tracksRead_ = false;
    if (std::exchange(silent_, false)) change_.output = true;
    setBuffered(0);
}

void VideoPlayback::askDelivery()
{
    if (api_ == nullptr) return fail(kNoClient);
    asking_ = true;
    delivering_.restart();
    // The server can begin a copy with its answer, and it ends every session of a request with any of them. So the
    // session of another choice ends before.
    if (choices() != asked_) encoded_.release();
    encoded_.afterEnd(request_.requestId, delivering_.callback([this] { negotiate(); }));
}

VideoPlayback::Asked VideoPlayback::choices() const
{
    return {
        .audio = request_.audioStreamIndex,
        .audioOffsetMs = request_.audioOffsetMs,
        .subtitleKey = request_.subtitle.key,
        .subtitleOffsetMs = request_.subtitleOffsetMs,
        .qualityTier = request_.qualityTier,
        .inFile = findsTracks(),
        .fileRefused = fileRefused_,
    };
}

void VideoPlayback::negotiate()
{
    asked_ = choices();
    capabilities_.selectsTracksInFile = asked_.inFile;
    const DeliveryRequest request{
        .id = request_.videoId,
        .requestId = request_.requestId,
        .discTitle = request_.discTitle,
        .audioStreamIndex = request_.audioStreamIndex,
        // Delaying the sound in the player keeps the source stream, which the server would have to encode.
        .audioOffsetMs = abilities_.audioDelay ? 0 : request_.audioOffsetMs,
        .qualityTier = request_.qualityTier,
        .selectedSubtitleKey = request_.subtitle.key,
        .selectedSubtitleRevision = request_.subtitle.revision,
        .subtitleOffsetMs = request_.subtitleOffsetMs,
        .subtitleRendererSupported = request_.subtitleRendererSupported && rendersSubtitle(),
        .sourcePlaybackFailed = fileRefused_,
        .party = request_.party,
    };
    auto take = delivering_.callback([this](const std::expected<Delivery, Failure> &answer, bool &taken) {
        taken = true;
        const Update update(*this);
        asking_ = false;
        if (answer) deliver(*answer);
        else requestFailed(answer.error(), isOutage(answer.error()));
    });
    negotiateDelivery(loop_, *api_, request, capabilities_,
                      scope_.callback([this, take, requestId = request_.requestId](const std::expected<Delivery, Failure> &answer) mutable {
        bool taken = false;
        take(answer, taken);
        if (!taken && answer) encoded_.abandon(answer->sessionId, requestId);
    }));
}

void VideoPlayback::requestFailed(const Failure &failure, bool outage)
{
    if (outage && waits()) waitForServer();
    else fail(failure.message, failure.reason);
}

void VideoPlayback::waitForServer()
{
    if (!isAwaited()) {
        renewing_ = true;
        // What broke off before says nothing of the streams that come after the outage.
        barrenStreams_ = 0;
        if (!wait_) waitFor(VideoWait::Cause::Stall);
        setState(VideoState::Negotiating);
    }
    recovery_.interrupted(StreamRecovery::Cause::Stall, position_);
    if (!next_.paused) return;
    recovery_.pause();
    setPaused(true);
    if (isAwaited()) return;
    endWait();
    setState(VideoState::Paused);
}

void VideoPlayback::deliver(const Delivery &delivery)
{
    recovery_.cancel();
    if (delivery.kind == DeliveryKind::Incompatible) {
        if (request_.discTitle || !request_.qualityTier || !isAboutQuality(delivery.reason)) {
            return fail(incompatibilityText(delivery.reason), delivery.reason);
        }
        change_.refusedQuality = *std::exchange(request_.qualityTier, {});
        change_.quality = true;
        return askDelivery();
    }
    // The answer names tracks that the viewer has left meanwhile.
    if (asked_.audio != request_.audioStreamIndex || asked_.subtitleKey != request_.subtitle.key) {
        encoded_.abandon(delivery.sessionId, request_.requestId);
        return askDelivery();
    }
    delivery_ = delivery;
    change_.delivery = true;
    if (isShown()) next_.position = shownPosition();
    if (isEncoded()) return openSession();
    encoded_.release();
    durationKnown_ = false;
    load(delivery.url, signedUrlExpiry(delivery.url), 0);
}

void VideoPlayback::openSession()
{
    // The server draws whatever subtitle a session names, also one that this player shows itself.
    const bool isDrawn = delivery_->subtitleDelivery == kDrawnIn;
    encoded_.open({
        .videoId = request_.videoId,
        .requestId = request_.requestId,
        .transport = delivery_->selection ? delivery_->selection->transport : "hls",
        .audioStreamIndex = asked_.audio,
        .audioOffsetMs = abilities_.audioDelay ? 0 : asked_.audioOffsetMs,
        .selectedSubtitleKey = isDrawn ? request_.subtitle.key : std::string(),
        .selectedSubtitleRevision = isDrawn ? request_.subtitle.revision : std::string(),
        .subtitleOffsetMs = isDrawn ? asked_.subtitleOffsetMs : 0,
        .qualityTier = request_.discTitle ? "source" : request_.qualityTier,
        .party = request_.party,
        .position = next_.position,
        .paused = next_.paused,
        .jobIds = delivery_->jobId.empty() ? std::vector<std::string>() : std::vector{delivery_->jobId},
        .attachedSet = {},
    }, delivery_->sessionId);
}

void VideoPlayback::streamReady(const SignedStream &stream)
{
    if (asking_) return;
    setStage(stream.preparationStage);
    if (stream.duration > 0) {
        durationKnown_ = true;
        duration_ = stream.duration;
        change_.duration = true;
    }
    load(stream.url, stream.expiresAt, std::max(0.0, stream.startTime.value_or(0)));
}

void VideoPlayback::sessionExpired(const Failure &failure, bool proven)
{
    // After the end the stream is renewed when the viewer goes back, and the delivery that is asked for
    // has its own session.
    if (!isActive() || asking_) return;
    const double position = isShown() ? shownPosition() : next_.position;
    if (proven) barrenStreams_ = 0;
    else if (gainedNothing(position)) return fail(failure.message, failure.reason);
    next_.position = position;
    renewing_ = false;
    renew();
}

void VideoPlayback::load(const std::string &url, std::optional<WallTime> expires, double mediaStart)
{
    expires_ = expires;
    scheduleExpiryCheck();
    clearSubtitle();
    held_ = loaded_ = renewing_ = tracksRead_ = false;
    mediaStart_ = mediaStart;
    streamStart_ = next_.position;
    tracksPending_ = true;
    setPosition(next_.position);
    setPaused(next_.paused);
    setBuffered(0);
    setState(paused_ ? VideoState::Paused : VideoState::Loading);
    item_ = ++lastItem_;
    const PlayerItem item{.id = item_, .url = url, .start = std::max(0.0, position_ - mediaStart_),
                          .frameRate = request_.frameRate, .staysAtEnd = true, .isVideo = true};
    if (const auto opened = player_.open(item, paused_); !opened) {
        return fail(playsLocalFile() ? kFileCannotPlay : opened.error().empty() ? kCannotPlay : opened.error());
    }
    applyTiming();
    if (!delivery_ || !abilities_.subtitles || delivery_->subtitleDelivery == kDrawnIn || delivery_->subtitleDelivery == kNoSubtitle) return;
    if (comesAsFile()) loadSubtitle(request_.subtitle.key, !request_.subtitle.revision.empty());
}

void VideoPlayback::renew()
{
    if (isRenewing() || !isActive()) return;
    renewing_ = true;
    if (!wait_) waitFor(VideoWait::Cause::Stall);
    setState(VideoState::Negotiating);
    askDelivery();
}

bool VideoPlayback::drawsSubtitle() const
{
    return !abilities_.subtitles || (delivery_ && delivery_->subtitleDelivery == kDrawnIn);
}

bool VideoPlayback::rendersSubtitle() const
{
    return abilities_.subtitles && (abilities_.styledSubtitles || !isStyled(request_.subtitle.codec));
}

bool VideoPlayback::needsDrawing() const
{
    if (!request_.subtitle.isText) return !playsFileTracks();
    return !rendersSubtitle() && !playsLocalFile();
}

bool VideoPlayback::findsTracks() const
{
    const auto isLost = [this](const std::optional<int> &stream) { return stream && notFound_.contains(*stream); };
    return abilities_.trackSelection && !isLost(request_.audioStreamIndex) && !isLost(request_.subtitle.stream);
}

bool VideoPlayback::comesAsFile() const
{
    const VideoSubtitle &subtitle = request_.subtitle;
    if (isSidecarSubtitleKey(subtitle.key)) return true;
    const bool isReadInFile = playsFileTracks() && (abilities_.styledSubtitles || playsLocalFile());
    return !subtitle.key.empty() && subtitle.isText && !isReadInFile;
}

VideoWait::Changed VideoPlayback::outdated() const
{
    using enum VideoWait::Changed;
    if (!delivery_) return Nothing;
    if (asked_.inFile && !findsTracks()) return notFound_.contains(request_.audioStreamIndex.value_or(-1)) ? Audio : Subtitles;
    const std::optional<int> chosenByServer = delivery_->selection ? delivery_->selection->audioStreamIndex : std::nullopt;
    const std::optional<int> audio = asked_.audio ? asked_.audio : chosenByServer;
    if (!playsFileTracks() && request_.audioStreamIndex && audio != request_.audioStreamIndex) return Audio;
    if (!abilities_.audioDelay && asked_.audioOffsetMs != request_.audioOffsetMs) return Audio;
    if (!drawsSubtitle() && !needsDrawing()) return Nothing;
    const std::string &key = request_.subtitle.key;
    if (asked_.subtitleKey != key) return Subtitles;
    return !key.empty() && asked_.subtitleOffsetMs != request_.subtitleOffsetMs ? Subtitles : Nothing;
}

void VideoPlayback::renewOutdated()
{
    const VideoWait::Changed what = outdated();
    if (what == VideoWait::Changed::Nothing || !isShown() || isRenewing() || !isActive()) return;
    waitFor(VideoWait::Cause::Change, {}, what);
    renew();
}

bool VideoPlayback::gainedNothing(double position)
{
    barrenStreams_ = std::abs(position - streamStart_) < kProgressSeconds ? barrenStreams_ + 1 : 0;
    streamStart_ = position;
    return barrenStreams_ > 1;
}

void VideoPlayback::hold()
{
    held_ = true;
    loaded_ = false;
    expires_.reset();
    expiry_.stop();
    setBuffered(0);
    player_.setPaused(item_, true);
}

void VideoPlayback::finish(double position)
{
    setPosition(duration_ > 0 ? duration_ : position);
    report("end", position_);
    endWait();
    setPaused(true);
    setState(VideoState::Ended);
    player_.setPaused(item_, true);
    change_.finished = true;
}

void VideoPlayback::fail(const std::string &message, const std::string &reason)
{
    errorMessage_ = message;
    errorReason_ = reason;
    close();
    endWait();
    setState(VideoState::Error);
    change_.failed = true;
}

void VideoPlayback::presentationOver(bool failed)
{
    if (failed) {
        change_.failedPresentation = presentation_->number;
        presentation_.reset();
        close();
        return setState(VideoState::Idle);
    }
    change_.endedPresentation = presentation_->number;
    if (duration_ > 0) setPosition(duration_);
    setPaused(false);
    setState(VideoState::Ended);
}

void VideoPlayback::networkChanged()
{
    const Update update(*this);
    if (!isPatient_) return;
    // A stream that the server still prepares is polled, each time with a new request.
    if (wait_ && !isPreparing() && !isRenewing() && !playsLocalFile()) renew();
    else recovery_.networkChanged();
}

void VideoPlayback::scheduleExpiryCheck()
{
    expiry_.stop();
    if (expires_) expiry_.start(std::clamp(*expires_ - now() + kExpiryMargin, kExpiryMargin, kLongestExpiryWait));
}

void VideoPlayback::checkExpiry()
{
    if (!isActive() || !expires_) return;
    const Update update(*this);
    if (hasExpired()) renew();
    else scheduleExpiryCheck();
}

// What the player reports.

void VideoPlayback::started(ItemId id)
{
    if (!isCurrent(id)) return;
    loaded_ = true;
    if (state_ == VideoState::Loading) setState(paused_ ? VideoState::Paused : VideoState::Playing);
    if (presentation_) return setPosition(shownPosition());
    const bool hasMoved = next_.position != streamStart_;
    if (hasMoved) {
        streamStart_ = next_.position;
        player_.seek(item_, streamStart_ - mediaStart_);
    }
    setPosition(hasMoved ? streamStart_ : shownPosition());
    seen_ = true;
    selectTracks();
    showSubtitle();
    renewOutdated();
}

void VideoPlayback::settled(ItemId id)
{
    // A stream that is being replaced can still settle, and its picture is not the awaited one.
    if (isCurrent(id) && loaded_ && !isRenewing()) endWait();
}

void VideoPlayback::ended(ItemId id, PlayerEnd end)
{
    if (!isCurrent(id) || !isActive()) return;
    const bool failed = end != PlayerEnd::Finished;
    if (presentation_) return presentationOver(failed);
    if (playsLocalFile()) return failed ? fail(kFileCannotPlay) : finish(position_);
    const bool wasOpen = loaded_;
    // A player has no position for an item that failed.
    const double position = failed || !loaded_ ? position_ : shownPosition();
    if (failed) loaded_ = false;
    if (isRenewing()) {
        next_.position = position;
        return;
    }
    // A connection that breaks ends the stream as well, often without an error.
    const bool early = duration_ > 0 ? position < duration_ - (failed ? kFailedEndToleranceSeconds : kEndToleranceSeconds) : failed;
    if (!early) return finish(position);
    if (gainedNothing(position)) {
        if (wasOpen || fileRefused_ || !delivery_ || delivery_->kind == DeliveryKind::Encoded) return fail(kBrokeOff);
        // What the device told the server of its player can miss what this one file needs.
        fileRefused_ = true;
    }
    next_.position = position;
    renew();
}

void VideoPlayback::moved(ItemId id, double position)
{
    if (!isCurrent(id) || !loaded_) return;
    setPosition(mediaStart_ + position);
    if (presentation_) return;
    (playsLocalFile() ? fileProgress_ : progress_).tick(position_, state_ == VideoState::Playing, now());
}

void VideoPlayback::durationFound(ItemId id, double duration)
{
    if (!isCurrent(id) || durationKnown_) return;
    duration_ = mediaStart_ + duration;
    change_.duration = true;
}

void VideoPlayback::pausedByPlayer(ItemId id, bool paused)
{
    if (!isCurrent(id) || paused_ == paused) return;
    setPaused(paused);
    if (state_ == VideoState::Playing || state_ == VideoState::Paused) setState(paused ? VideoState::Paused : VideoState::Playing);
}

void VideoPlayback::waitingChanged(ItemId id, bool waiting)
{
    if (!isCurrent(id) || presentation_) return;
    if (!waiting && isBuffering() && loaded_ && !isRenewing()) endWait();
    if (waiting && !wait_ && state_ == VideoState::Playing) waitFor(VideoWait::Cause::Stall);
}

void VideoPlayback::bufferedTo(ItemId id, double position)
{
    if (isCurrent(id) && !presentation_) setBuffered(position > 0 ? mediaStart_ + position : 0);
}

void VideoPlayback::contentsFound(ItemId id, const ItemContents &contents)
{
    if (!isCurrent(id)) return;
    contents_ = contents;
    // A player can report a file before it has read the tracks.
    tracksRead_ = !contents.audioTracks.empty() || !contents.subtitleTracks.empty();
    change_.contents = true;
    selectTracks();
    renewOutdated();
}

// Quality, tracks and their timing.

bool VideoPlayback::selectQuality(const std::string &tier)
{
    // No request is on its way that could be answered with another quality.
    const bool isHeldUp = recovery_.isActive() && !asking_;
    if (request_.discTitle || playsLocalFile() || presentation_ || (isRenewing() && !isHeldUp) || !isActive()) return false;
    const auto next = tier.empty() || tier == "auto" ? std::nullopt : std::optional(tier);
    if (next == request_.qualityTier) return true;
    const Update update(*this);
    request_.qualityTier = next;
    change_.quality = true;
    if (isHeldUp) return true;
    waitFor(VideoWait::Cause::Change, {}, VideoWait::Changed::Quality);
    renew();
    return true;
}

bool VideoPlayback::selectAudio(int stream)
{
    if (stream < 0) return false;
    const Update update(*this);
    const std::optional<int> before = std::exchange(request_.audioStreamIndex, stream);
    if (playsFileTracks()) {
        // Before the file is open the choice waits for started().
        if (!isShown()) tracksPending_ = true;
        else if (!selectTrack(TrackKind::Audio, stream) && findsTracks()) {
            request_.audioStreamIndex = before;
            return false;
        }
        if (delivery_ && delivery_->selection) delivery_->selection->audioStreamIndex.reset();
    }
    renewOutdated();
    return true;
}

bool VideoPlayback::selectSubtitle(VideoSubtitle subtitle)
{
    if (presentation_ || (!abilities_.subtitles && playsLocalFile())) return false;
    const Update update(*this);
    const bool drawn = drawsSubtitle();
    request_.subtitle = std::move(subtitle);
    request_.subtitle.revision.clear();
    if (request_.subtitle.key.empty() || isSidecarSubtitleKey(request_.subtitle.key)) request_.subtitle.stream = -1;
    if (drawn || needsDrawing()) {
        renewOutdated();
        return true;
    }
    if (delivery_) {
        delivery_->selectedSubtitleKey = request_.subtitle.key;
        if (request_.subtitle.key.empty()) delivery_->subtitleDelivery = kNoSubtitle;
        else if (!isSidecarSubtitleKey(request_.subtitle.key)) delivery_->subtitleDelivery = kIndependent;
    }
    change_.delivery = true;
    clearSubtitle();
    const int stream = comesAsFile() ? -1 : request_.subtitle.stream.value_or(-1);
    if (stream >= 0) {
        if (selectTrack(TrackKind::Subtitle, stream)) return true;
        renewOutdated();
        return !findsTracks();
    }
    hideFileSubtitles();
    if (comesAsFile()) loadSubtitle(request_.subtitle.key, false);
    return true;
}

void VideoPlayback::setSubtitleOffset(int milliseconds)
{
    const int offset = std::clamp(milliseconds, -kMaxOffsetMs, kMaxOffsetMs);
    if (offset == request_.subtitleOffsetMs) return;
    const Update update(*this);
    request_.subtitleOffsetMs = offset;
    change_.timing = true;
    applyTiming();
    renewOutdated();
}

void VideoPlayback::setAudioOffset(int milliseconds)
{
    const int offset = std::clamp(milliseconds, -kMaxOffsetMs, kMaxOffsetMs);
    if (offset == request_.audioOffsetMs) return;
    const Update update(*this);
    request_.audioOffsetMs = offset;
    change_.timing = true;
    applyTiming();
    renewOutdated();
}

void VideoPlayback::applyTiming()
{
    // A subtitle file counts from the beginning of the video, and the player from that of the stream.
    if (abilities_.subtitles) player_.setSubtitleDelay(item_, secondsOf(request_.subtitleOffsetMs) - mediaStart_);
    if (abilities_.audioDelay) player_.setAudioDelay(item_, secondsOf(request_.audioOffsetMs));
}

void VideoPlayback::setVolume(double volume)
{
    if (!std::isfinite(volume)) return;
    const double clamped = std::clamp(volume, 0.0, 1.0);
    if (volume_ == clamped) return;
    const Update update(*this);
    volume_ = clamped;
    change_.volume = true;
    player_.setVolume(volume_);
}

void VideoPlayback::setSpeed(double speed)
{
    if (speed_ == speed) return;
    speed_ = speed;
    player_.setSpeed(speed);
}

bool VideoPlayback::selectTrack(TrackKind kind, int stream)
{
    TrackChoice choice{.kind = kind, .stream = stream};
    if (kind == TrackKind::Audio) choice = choiceAmong(fileAudio_, kind, stream);
    else if (kind == TrackKind::Subtitle) choice = choiceAmong(fileSubtitles_, kind, stream);
    if (player_.selectTrack(item_, choice)) return true;
    const bool isServed = kind == TrackKind::Audio || (kind == TrackKind::Subtitle && !request_.subtitle.isText);
    if (tracksRead_ && isServed && !playsLocalFile()) notFound_.insert(stream);
    return false;
}

void VideoPlayback::selectTracks()
{
    if (!tracksPending_) return;
    bool found = true;
    const auto select = [this, &found](TrackKind kind, int stream) {
        if (!selectTrack(kind, stream)) found = false;
    };
    const std::optional<StreamSelection> selection = delivery_ ? delivery_->selection : std::nullopt;
    if (playsFileTracks()) {
        if (selection && selection->videoStreamIndex) select(TrackKind::Video, *selection->videoStreamIndex);
        const auto audio = selection && selection->audioStreamIndex ? selection->audioStreamIndex : request_.audioStreamIndex;
        if (audio) select(TrackKind::Audio, *audio);
    }
    if (abilities_.subtitles && !subtitleFileShown_) {
        const std::string how = delivery_ ? delivery_->subtitleDelivery : std::string();
        const std::optional<int> stream = request_.subtitle.stream;
        // A subtitle file selects itself once it is there. Until then the file's own subtitles stay off.
        if (how == kDrawnIn || how == kNoSubtitle || comesAsFile()) hideFileSubtitles();
        else if (stream && *stream < 0) hideFileSubtitles();
        else if (stream) select(TrackKind::Subtitle, *stream);
    }
    tracksPending_ = !found;
}

void VideoPlayback::loadSubtitle(const std::string &key, bool bound)
{
    clearSubtitle();
    if (!subtitles_) return failSubtitle(kNoClient);
    subtitles_->load(
        {.videoId = request_.videoId, .key = key, .party = request_.party,
         .revision = bound ? request_.subtitle.revision : std::string(), .fontKeys = request_.subtitle.fontKeys},
        [this, key, bound](const std::expected<SubtitleAssets, Failure> &assets) {
            const Update update(*this);
            setPreparingSubtitle(false);
            if (assets) {
                subtitleFile_ = {.bytes = assets->bytes, .format = assets->format, .title = request_.subtitle.title,
                                 .language = request_.subtitle.language, .fonts = assets->fonts};
                showSubtitle();
            } else if (bound && assets.error().code == kSubtitleChanged) {
                // The listing can name another revision than the file has now.
                loadSubtitle(key, false);
            } else {
                failSubtitle(assets.error().message);
            }
        },
        [this] {
            const Update update(*this);
            setPreparingSubtitle(true);
        });
}

void VideoPlayback::showSubtitle()
{
    if (!subtitleFile_ || !loaded_) return;
    const SubtitleFile file = *std::exchange(subtitleFile_, {});
    subtitleFileShown_ = player_.showSubtitleFile(item_, file);
    if (!subtitleFileShown_) failSubtitle(kSubtitleCannotLoad);
}

void VideoPlayback::clearSubtitle()
{
    if (subtitles_) subtitles_->cancel();
    setPreparingSubtitle(false);
    subtitleFile_.reset();
    subtitleFileShown_ = false;
    if (abilities_.subtitles) player_.hideSubtitleFile(item_);
}

void VideoPlayback::failSubtitle(const std::string &message)
{
    clearSubtitle();
    request_.subtitle = {.key = {}, .revision = {}, .stream = -1, .title = {}, .language = {}, .fontKeys = {}};
    if (delivery_) {
        delivery_->selectedSubtitleKey.clear();
        delivery_->subtitleDelivery = kNoSubtitle;
    }
    change_.delivery = true;
    change_.subtitleFailure = message;
}

void VideoPlayback::setPreparingSubtitle(bool preparing)
{
    if (std::exchange(preparingSubtitle_, preparing) != preparing) change_.subtitlePreparation = true;
}

// What the listeners see.

double VideoPlayback::playhead() const
{
    if (wait_ && wait_->target) return *wait_->target;
    return isShown() && !isSettling() ? shownPosition() : position_;
}

void VideoPlayback::setState(VideoState state)
{
    state_ = state;
    change_.state = true;
}

void VideoPlayback::setPosition(double position)
{
    position_ = position;
    change_.position = true;
}

void VideoPlayback::setPaused(bool paused)
{
    paused_ = paused;
    next_.paused = paused;
    change_.paused = true;
}

void VideoPlayback::setBuffered(double position)
{
    if (bufferedUntil_ == position) return;
    bufferedUntil_ = position;
    change_.buffered = true;
}

void VideoPlayback::waitFor(VideoWait::Cause cause, std::optional<double> target, VideoWait::Changed what)
{
    VideoWait next{.cause = cause, .changed = what, .stage = {}, .target = target, .since = now()};
    // The viewer has seen nothing yet, so a skip or a new request continues the same start.
    if (wait_ && wait_->cause == VideoWait::Cause::Start && (cause == VideoWait::Cause::Start || cause == VideoWait::Cause::Skip)) {
        next.cause = VideoWait::Cause::Start;
        next.stage = wait_->stage;
        next.since = wait_->since;
    }
    wait_ = std::move(next);
    change_.waiting = true;
}

void VideoPlayback::setStage(const std::string &stage)
{
    if (!wait_ || wait_->stage == stage) return;
    wait_->stage = stage;
    change_.waiting = true;
}

void VideoPlayback::endWait()
{
    if (!wait_) return;
    wait_.reset();
    change_.waiting = true;
}

void VideoPlayback::report(std::string_view action, double position)
{
    (playsLocalFile() ? fileProgress_ : progress_).report(action, position, now());
}

} // namespace baander::client
