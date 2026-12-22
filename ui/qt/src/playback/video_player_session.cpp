#include "playback/video_player_session.h"

#include "core/watch_together_reporter.h"

#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonValue>
#include <QMetaObject>
#include <QUrl>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

QString encodedId(const QString &value)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(value));
}

/** A route of the video, asked for as a guest of `party` when it is not empty. */
QString videoPath(const QString &videoId, const QString &route, const QString &party)
{
    const QString path = QStringLiteral("/api/videos/") + encodedId(videoId) + route;
    return party.isEmpty() ? path : path + QStringLiteral("?party=") + encodedId(party);
}

} // namespace

VideoPlayerSession::VideoPlayerSession(QObject *parent)
    : QObject(parent)
    , preferences_(std::make_unique<SeriesTrackPreferences>())
{
    countdownTimer_.setInterval(50);
    countdownTimer_.setSingleShot(false);
    connect(&countdownTimer_, &QTimer::timeout, this, [this] {
        if (!countdownActive_ || !engine_) return;
        const QString engineState = engine_->state();
        const bool ended = engineState == QStringLiteral("ended");
        const bool playing = engineState == QStringLiteral("playing") && !engine_->paused();
        if (!ended && !playing) return;
        countdownRemainingMs_ = std::max(0, countdownRemainingMs_ - countdownTimer_.interval());
        emit countdownChanged();
        if (countdownRemainingMs_ <= 0) advanceToNextEpisode();
    });
}

VideoPlayerSession::~VideoPlayerSession() = default;

void VideoPlayerSession::setApiClient(core::ApiClient *api)
{
    api_ = api;
    if (preferences_) preferences_->setApiClient(api);
}

void VideoPlayerSession::setEngine(VideoPlaybackEngine *engine)
{
    if (engine_ == engine) return;
    if (engine_) {
        disconnect(engine_, nullptr, this, nullptr);
        disconnect(engine_->progressReporter(), nullptr, this, nullptr);
    }
    engine_ = engine;
    connectEngine();
}

void VideoPlayerSession::setWatchTogetherReporter(core::WatchTogetherReporter *reporter)
{
    watchTogetherReporter_ = reporter;
}

void VideoPlayerSession::connectEngine()
{
    if (engine_ == nullptr) return;
    connect(engine_, &VideoPlaybackEngine::positionChanged, this, &VideoPlayerSession::onEnginePosition);
    connect(engine_, &VideoPlaybackEngine::durationChanged, this, &VideoPlayerSession::onEngineState);
    connect(engine_, &VideoPlaybackEngine::pausedChanged, this, &VideoPlayerSession::onEngineState);
    connect(engine_, &VideoPlaybackEngine::stateChanged, this, &VideoPlayerSession::onEngineState);
    connect(engine_, &VideoPlaybackEngine::qualityTierChanged, this,
            [this] { syncQualityFromEngine(); });
    connect(engine_, &VideoPlaybackEngine::qualityTierFallback, this, [this](const QString &) {
        qualityMessage_ = QStringLiteral(
            "The chosen quality is not available for this video, so it plays in Auto quality.");
        syncQualityFromEngine();
        emit qualityChanged();
    });
    connect(engine_, &VideoPlaybackEngine::deliveryChanged, this, &VideoPlayerSession::qualityChanged);
    connect(engine_, &VideoPlaybackEngine::tracksChanged, this, &VideoPlayerSession::readFile);
    connect(engine_, &VideoPlaybackEngine::durationChanged, this, &VideoPlayerSession::readFile);
    connect(engine_, &VideoPlaybackEngine::subtitleFailed, this, &VideoPlayerSession::onSubtitleFailed);
    connect(engine_->progressReporter(), &ViewingProgressReporter::reportQueued, this,
            [this](const QJsonObject &body) {
        if (watchTogetherReporter_ != nullptr) watchTogetherReporter_->mirrorProgress(body);
    });
}

void VideoPlayerSession::setCountdownDurationMs(int milliseconds)
{
    countdownDurationMs_ = std::max(0, milliseconds);
}

void VideoPlayerSession::open(const VideoPlaybackRequest &request)
{
    openWith(request, std::nullopt, std::nullopt);
    // A party decides where its video is, so there is nothing for the viewer to start over from.
    setResumedAt(request.party.isEmpty() ? playedPosition_ : 0);
}

bool VideoPlayerSession::retry()
{
    if (videoId_.isEmpty()) return false;
    VideoPlaybackRequest request = baseRequest_;
    request.startPosition = playedPosition_;
    request.startPaused = false;
    if (selectedQualityKey_ == QStringLiteral("auto")) request.qualityTier.reset();
    else request.qualityTier = selectedQualityKey_;
    openWith(request, chosenAudioKey_, chosenSubtitleKey_);
    return true;
}

bool VideoPlayerSession::jumpWithinDiscTitle(const VideoPlaybackRequest &request)
{
    if (engine_ == nullptr || engine_->presentationActive() || state_ != QStringLiteral("ready")
        || !request.discTitle || !baseRequest_.discTitle || request.videoId != videoId_) {
        return false;
    }
    const QString engineState = engine_->state();
    if (engineState != QStringLiteral("playing") && engineState != QStringLiteral("paused")
        && engineState != QStringLiteral("loading")) {
        return false;
    }
    baseRequest_.discTracks = request.discTracks;
    chosenAudioKey_.reset();
    chosenSubtitleKey_.reset();
    applyOpeningTracks();
    engine_->seek(request.startPosition);
    return true;
}

void VideoPlayerSession::applyOpeningTracks()
{
    if (const auto audio = openingAudioTrack(); audio && audio->key != selectedAudioKey_) {
        applyAudioTrack(audio->key);
    }
    const auto subtitle = openingSubtitleTrack();
    const QString subtitleKey = subtitle ? subtitle->key : QStringLiteral("off");
    if (subtitleKey != selectedSubtitleKey_) applySubtitleTrack(subtitleKey);
}

void VideoPlayerSession::openWith(const VideoPlaybackRequest &request, const std::optional<QString> &audioKey,
                                  const std::optional<QString> &subtitleKey)
{
    ++generation_;
    countdownTimer_.stop();
    countdownActive_ = false;
    countdownRemainingMs_ = 0;
    countdownTitle_.clear();
    nextEpisodeId_.clear();
    nextVideoId_.clear();
    nextStartPosition_ = 0;
    countdownCancelled_ = false;
    advancing_ = false;
    activeIntroIndex_.reset();
    skippedIntroKey_.clear();
    skipIntroVisible_ = false;
    introSegments_.clear();
    successor_.reset();
    creditsStart_.reset();

    baseRequest_ = request;
    chosenAudioKey_ = audioKey;
    chosenSubtitleKey_ = subtitleKey;
    playedPosition_ = std::max(0.0, request.startPosition);
    setNotice({});
    title_ = request.title;
    videoId_ = request.videoId;
    titleKind_ = request.titleKind.isEmpty() ? QStringLiteral("movie") : request.titleKind;
    titleId_ = request.titleId;
    // The episode's saved track choices, intro and successor are the server's to tell.
    episodeId_ = titleKind_ == QStringLiteral("episode") && !playsLocalFile() ? titleId_ : QString();
    if (title_.isEmpty()) title_ = titleId_;
    if (watchTogetherReporter_ != nullptr) {
        watchTogetherReporter_->beginTitle(videoId_, titleKind_, titleId_, episodeId_);
    }

    state_ = QStringLiteral("loading");
    errorMessage_.clear();
    setInformation({}, QStringLiteral("loading"));
    audioSelection_ = AudioSelection{};
    subtitleSelection_ = SubtitleSelection{};
    audioTracksData_.clear();
    subtitleTracksData_.clear();
    qualityChoicesData_.clear();
    audioTracks_.clear();
    subtitleTracks_.clear();
    qualityChoices_.clear();
    selectedAudioKey_.clear();
    selectedSubtitleKey_ = QStringLiteral("off");
    selectedQualityKey_ = baseRequest_.qualityTier.value_or(QStringLiteral("auto"));
    if (selectedQualityKey_.isEmpty()) selectedQualityKey_ = QStringLiteral("auto");
    qualityMessage_.clear();
    subtitleStreamIndex_.reset();

    emit stateChanged();
    emit tracksChanged();
    emit qualityChanged();
    emit skipIntroChanged();
    emit countdownChanged();
    emit errorMessageChanged();

    if (engine_) {
        engine_->stop();
        engine_->setSubtitleOffsetMs(baseRequest_.subtitleOffsetMs);
        engine_->setAudioOffsetMs(baseRequest_.audioOffsetMs);
    }
    if (playsLocalFile()) {
        openFile();
        return;
    }
    if (api_ == nullptr) {
        fail(QStringLiteral("No authenticated API client is available."));
        return;
    }
    if (videoId_.isEmpty()) {
        fail(QStringLiteral("No video was requested."));
        return;
    }
    preferences_->setApiClient(api_);
    preferences_->configure(videoId_, episodeId_);
    if (engine_) engine_->awaitStart(playedPosition_);
    launchLoads(generation_);
}

void VideoPlayerSession::openFile()
{
    state_ = QStringLiteral("ready");
    emit stateChanged();
    if (engine_ == nullptr) return;
    VideoPlaybackRequest prepared = baseRequest_;
    prepared.title = title_;
    if (chosenAudioKey_) {
        prepared.audioStreamIndex = chosenAudioKey_->toInt();
        selectedAudioKey_ = *chosenAudioKey_;
    }
    selectedSubtitleKey_ = chosenSubtitleKey_.value_or(QStringLiteral("off"));
    prepared.subtitleStreamIndex = selectedSubtitleKey_ == QStringLiteral("off") ? -1 : selectedSubtitleKey_.toInt();
    engine_->play(prepared);
}

void VideoPlayerSession::readFile()
{
    if (!playsLocalFile() || !engine_->playsLocalFile()) return;
    const QVariantList tracks = engine_->tracks();
    const VideoPlaybackInformation information =
        filePlaybackInformation(tracks, engine_->chapters(), engine_->duration());
    if (!information.valid) return;
    if (chosenAudioKey_) {
        selectedAudioKey_ = *chosenAudioKey_;
    } else {
        for (const QVariant &value : tracks) {
            const QVariantMap track = value.toMap();
            if (track.value(QStringLiteral("type")).toString() == QStringLiteral("audio")
                && track.value(QStringLiteral("selected")).toBool()) {
                selectedAudioKey_ = track.value(QStringLiteral("ffIndex")).toString();
            }
        }
    }
    setInformation(information, QStringLiteral("ready"));
    rebuildTrackLists();
    emit tracksChanged();
}

void VideoPlayerSession::setInformation(const VideoPlaybackInformation &information, const QString &state)
{
    information_ = information;
    informationState_ = state;
    chapters_.clear();
    for (const PlaybackChapter &chapter : information_.chapters) {
        chapters_.append(QVariantMap{
            {QStringLiteral("start"), chapter.start},
            {QStringLiteral("end"), chapter.end},
            {QStringLiteral("title"), chapter.title},
        });
    }
    timelinePreview_.clear();
    if (information_.preview) {
        timelinePreview_ = {
            {QStringLiteral("path"),
             videoPath(videoId_, QStringLiteral("/timeline-preview"), baseRequest_.party)},
            {QStringLiteral("interval"), information_.preview->interval},
            {QStringLiteral("width"), information_.preview->width},
            {QStringLiteral("height"), information_.preview->height},
            {QStringLiteral("columns"), information_.preview->columns},
            {QStringLiteral("count"), information_.preview->count},
        };
    }
    emit informationChanged();
}

void VideoPlayerSession::loadInformation(std::function<void()> done)
{
    api_->get(videoPath(videoId_, QStringLiteral("/playback-information"), baseRequest_.party),
              [this, generation = generation_, done = std::move(done)](const core::ApiResponse &response) {
        if (generation != generation_) return;
        const VideoPlaybackInformation parsed = response.ok && response.json.isObject()
            ? parseVideoPlaybackInformation(response.json.object()) : VideoPlaybackInformation{};
        setInformation(parsed, parsed.valid ? QStringLiteral("ready") : QStringLiteral("failed"));
        done();
    });
}

void VideoPlayerSession::reloadInformation()
{
    if (informationState_ != QStringLiteral("failed") || api_ == nullptr) return;
    setInformation({}, QStringLiteral("loading"));
    loadInformation([this] {
        // A title that has not started yet picks its tracks when it does.
        if (state_ != QStringLiteral("ready") || !information_.valid) return;
        rebuildTrackLists();
        rebuildQualityChoices();
        applyOpeningTracks();
        emit tracksChanged();
        emit qualityChanged();
    });
}

void VideoPlayerSession::launchLoads(int generation)
{
    const bool isEpisode = !episodeId_.isEmpty();
    pendingLoads_ = 3 + (isEpisode ? 2 : 0);
    const auto finish = [this, generation] { completeLoad(generation); };

    loadInformation(finish);

    preferences_->load([this, generation, finish](bool ok, const QString &) {
        if (generation != generation_) return;
        if (ok) {
            audioSelection_ = preferences_->audio();
            subtitleSelection_ = preferences_->subtitle();
        }
        finish();
    });

    api_->get(QStringLiteral("/api/user/settings"), [this, generation, finish](const core::ApiResponse &response) {
        if (generation != generation_) return;
        if (response.ok && response.json.isObject()) {
            const auto autoSkip = parseUserSettingBoolean(response.json.object(), QStringLiteral("video.auto_skip_intro"));
            if (autoSkip && !autoSkipIntroExplicit_ && autoSkipIntro_ != *autoSkip) {
                autoSkipIntro_ = *autoSkip;
                emit settingsChanged();
            }
            const auto autoplay = parseUserSettingBoolean(response.json.object(),
                                                          QStringLiteral("video.autoplay_next_episode"));
            if (autoplay && !autoplayNextEpisodeExplicit_ && autoplayNextEpisode_ != *autoplay) {
                autoplayNextEpisode_ = *autoplay;
                emit settingsChanged();
            }
        }
        finish();
    });

    if (isEpisode) {
        const QString base = QStringLiteral("/api/tv/episodes/") + encodedId(episodeId_)
                             + QStringLiteral("/videos/") + encodedId(videoId_);
        api_->get(base + QStringLiteral("/intro-segments"),
                  [this, generation, finish](const core::ApiResponse &response) {
            if (generation != generation_) return;
            if (response.ok && response.json.isObject()) {
                introSegments_ = parseIntroSegments(response.json.object());
            }
            finish();
        });
        api_->get(base + QStringLiteral("/up-next"),
                  [this, generation, finish](const core::ApiResponse &response) {
            if (generation != generation_) return;
            if (response.ok && response.json.isObject()) {
                const auto parsed = parseEpisodeSuccessor(response.json.object());
                if (parsed && parsed->valid) {
                    successor_ = parsed;
                    creditsStart_ = parsed->creditsStartSeconds;
                }
            }
            finish();
        });
    }
}

void VideoPlayerSession::completeLoad(int generation)
{
    if (generation != generation_) return;
    if (pendingLoads_ > 0) --pendingLoads_;
    if (pendingLoads_ == 0) finalizeOpen();
}

void VideoPlayerSession::finalizeOpen()
{
    if (state_ != QStringLiteral("loading")) return;

    const auto audio = openingAudioTrack();
    if (audio) selectedAudioKey_ = audio->key;
    else selectedAudioKey_.clear();

    const auto subtitle = openingSubtitleTrack();
    if (subtitle) {
        selectedSubtitleKey_ = subtitle->key;
        subtitleStreamIndex_ = subtitle->index;
    } else {
        selectedSubtitleKey_ = QStringLiteral("off");
        subtitleStreamIndex_ = -1;
    }
    rebuildTrackLists();
    rebuildQualityChoices();

    state_ = QStringLiteral("ready");
    emit stateChanged();
    emit tracksChanged();
    emit qualityChanged();

    if (engine_) {
        VideoPlaybackRequest prepared = baseRequest_;
        prepared.videoId = videoId_;
        prepared.title = title_;
        prepared.titleKind = titleKind_;
        prepared.titleId = titleId_;
        if (audio && audio->index) prepared.audioStreamIndex = audio->index;
        prepared.subtitleStreamIndex = subtitleStreamIndex_;
        if (subtitle) {
            prepared.selectedSubtitleKey = subtitle->key;
            prepared.subtitleFontKeys = subtitle->fontKeys;
            prepared.subtitleTitle = subtitle->title.isEmpty() ? subtitleTrackLabel(*subtitle) : subtitle->title;
            prepared.subtitleLanguage = subtitle->language;
            // Sidecar asset revisions bind the indexed bytes, which is newer than the listing
            // revision the playback-information inventory reports; the sign grant carries it.
            prepared.selectedSubtitleRevision = subtitle->sourceKind == QStringLiteral("sidecar")
                ? QString() : subtitle->listingRevision;
        } else {
            prepared.selectedSubtitleKey.clear();
            prepared.selectedSubtitleRevision.clear();
            prepared.subtitleFontKeys.clear();
            prepared.subtitleTitle.clear();
            prepared.subtitleLanguage.clear();
        }
        engine_->play(prepared);
        updatePlaybackUi();
    }
}

std::optional<AudioTrackOption> VideoPlayerSession::openingAudioTrack() const
{
    if (chosenAudioKey_) {
        for (const AudioTrackOption &track : information_.audioTracks) {
            if (track.key == *chosenAudioKey_) return track;
        }
    }
    if (baseRequest_.discTracks && baseRequest_.discTracks->audioStream) {
        const DiscTrackSelection &disc = *baseRequest_.discTracks;
        if (const auto track = discAudioTrack(information_, *disc.audioStream, disc.audioLanguage)) return track;
    }
    return resolveAudioTrack(information_, audioSelection_);
}

std::optional<SubtitleTrackOption> VideoPlayerSession::openingSubtitleTrack() const
{
    if (chosenSubtitleKey_) {
        if (*chosenSubtitleKey_ == QStringLiteral("off")) return std::nullopt;
        for (const SubtitleTrackOption &track : information_.subtitleTracks) {
            if (track.key == *chosenSubtitleKey_) return track;
        }
    }
    if (baseRequest_.discTracks) {
        const DiscTrackSelection &disc = *baseRequest_.discTracks;
        if (!disc.subtitleStream) return std::nullopt;
        if (const auto track = discSubtitleTrack(information_, *disc.subtitleStream, disc.subtitleLanguage)) {
            return track;
        }
    }
    return resolveSubtitleTrack(information_, subtitleSelection_);
}

void VideoPlayerSession::rebuildTrackLists()
{
    audioTracks_.clear();
    for (const AudioTrackOption &track : information_.audioTracks) {
        QVariantMap map{
            {QStringLiteral("key"), track.key},
            {QStringLiteral("label"), audioTrackLabel(track)},
            {QStringLiteral("language"), track.language},
            {QStringLiteral("title"), track.title},
            {QStringLiteral("codec"), track.codec},
            {QStringLiteral("channels"), track.channels},
            {QStringLiteral("isDefault"), track.isDefault},
            {QStringLiteral("isCommentary"), track.isCommentary},
            {QStringLiteral("selected"), track.key == selectedAudioKey_},
        };
        if (track.index) map.insert(QStringLiteral("index"), *track.index);
        audioTracks_.append(map);
    }
    subtitleTracks_.clear();
    for (const SubtitleTrackOption &track : information_.subtitleTracks) {
        QVariantMap map{
            {QStringLiteral("key"), track.key},
            {QStringLiteral("label"), subtitleTrackLabel(track)},
            {QStringLiteral("language"), track.language},
            {QStringLiteral("title"), track.title},
            {QStringLiteral("codec"), track.codec},
            {QStringLiteral("sourceKind"), track.sourceKind},
            {QStringLiteral("listingRevision"), track.listingRevision},
            {QStringLiteral("isDefault"), track.isDefault},
            {QStringLiteral("isForced"), track.isForced},
            {QStringLiteral("isSdh"), track.isSdh},
            {QStringLiteral("isText"), track.isText},
            {QStringLiteral("selected"), track.key == selectedSubtitleKey_},
        };
        if (track.index) map.insert(QStringLiteral("index"), *track.index);
        subtitleTracks_.append(map);
    }
}

void VideoPlayerSession::rebuildQualityChoices()
{
    qualityChoicesData_ = information_.qualityChoices;
    // Source first, then the encode tiers from highest to lowest; the server sends them ascending.
    std::sort(qualityChoicesData_.begin(), qualityChoicesData_.end(),
              [](const QualityChoiceOption &left, const QualityChoiceOption &right) {
                  const bool leftSource = left.id == QStringLiteral("source");
                  const bool rightSource = right.id == QStringLiteral("source");
                  if (leftSource != rightSource) return leftSource;
                  if (left.height != right.height) return left.height > right.height;
                  return left.id < right.id;
              });
    qualityChoices_.clear();
    for (const QualityChoiceOption &choice : qualityChoicesData_) {
        qualityChoices_.append(QVariantMap{
            {QStringLiteral("id"), choice.id},
            {QStringLiteral("label"), choice.label},
            {QStringLiteral("width"), choice.width},
            {QStringLiteral("height"), choice.height},
        });
    }
}

void VideoPlayerSession::syncQualityFromEngine()
{
    const QString next = engine_ != nullptr && !engine_->qualityTier().isEmpty()
        ? engine_->qualityTier() : QStringLiteral("auto");
    if (selectedQualityKey_ == next) return;
    selectedQualityKey_ = next;
    emit qualityChanged();
}

bool VideoPlayerSession::sourceQualityAvailable() const
{
    return engine_ != nullptr && engine_->sourceQualityAvailable();
}

QString VideoPlayerSession::deliveryKind() const
{
    return engine_ != nullptr ? engine_->deliveryKind() : QString();
}

void VideoPlayerSession::fail(const QString &message)
{
    state_ = QStringLiteral("error");
    errorMessage_ = message;
    emit stateChanged();
    emit errorMessageChanged();
}

void VideoPlayerSession::setNotice(const QString &message)
{
    if (notice_ == message) return;
    notice_ = message;
    emit noticeChanged();
}

void VideoPlayerSession::savePreferenceError(bool ok, const QString &error)
{
    if (!ok) setNotice(error.isEmpty() ? QStringLiteral("The series choice could not be saved.") : error);
}

void VideoPlayerSession::onSubtitleFailed(const QString &message)
{
    chosenSubtitleKey_.reset();
    selectedSubtitleKey_ = QStringLiteral("off");
    subtitleStreamIndex_ = -1;
    rebuildTrackLists();
    emit tracksChanged();
    setNotice(message);
}

void VideoPlayerSession::onEnginePosition()
{
    if (engine_ != nullptr && !engine_->presentationActive() && engine_->videoId() == videoId_) {
        // A new delivery resets the engine's position before it loads, and the end is no place to
        // resume from, so only a loaded title moves the position a retry starts at.
        const QString engineState = engine_->state();
        if (engineState == QStringLiteral("playing") || engineState == QStringLiteral("paused")
            || engineState == QStringLiteral("loading")) {
            playedPosition_ = engine_->position();
        }
    }
    updatePlaybackUi();
}

void VideoPlayerSession::onEngineState()
{
    updatePlaybackUi();
}

void VideoPlayerSession::updatePlaybackUi()
{
    if (engine_ == nullptr) return;
    if (state_ == QStringLiteral("loading") || state_ == QStringLiteral("idle")
        || state_ == QStringLiteral("error")) {
        return;
    }
    const double position = engine_->position();
    const double duration = engine_->duration();
    const QString engineState = engine_->state();
    const bool playing = engineState == QStringLiteral("playing") && !engine_->paused();
    const bool running = playing || engineState == QStringLiteral("ended");
    updateIntro(position, duration, playing);
    updateCountdown(position, duration, running);
}

void VideoPlayerSession::updateIntro(double position, double duration, bool playing)
{
    std::optional<int> active;
    if (duration > 0 && std::isfinite(position)) {
        for (int i = 0; i < introSegments_.size(); ++i) {
            const IntroSegment &segment = introSegments_.at(i);
            if (segment.end <= duration && position >= segment.start && position < segment.end) {
                active = i;
                break;
            }
        }
    }
    if (active != activeIntroIndex_) {
        activeIntroIndex_ = active;
        skippedIntroKey_.clear();
    }
    if (!active) {
        setSkipIntroVisible(false);
        return;
    }
    const IntroSegment &segment = introSegments_.at(*active);
    const QString key = segmentKey(segment);
    if (skippedIntroKey_ == key) {
        setSkipIntroVisible(false);
        return;
    }
    if (autoSkipIntro_ && playing && engine_ != nullptr) {
        skippedIntroKey_ = key;
        setSkipIntroVisible(false);
        engine_->seek(segment.end);
        return;
    }
    setSkipIntroVisible(true);
}

void VideoPlayerSession::updateCountdown(double position, double duration, bool running)
{
    const bool creditsKnown = creditsStart_.has_value() && std::isfinite(*creditsStart_) && *creditsStart_ >= 0;
    if (!autoplayNextEpisode_ || countdownCancelled_ || !creditsKnown || !successor_ || !successor_->valid) {
        stopCountdown();
        return;
    }
    if (successor_->sourceEpisodeId != episodeId_ || successor_->sourceVideoId != videoId_) {
        stopCountdown();
        return;
    }
    const bool naturalEnd = engine_ && engine_->state() == QStringLiteral("ended");
    const std::optional<core::ViewingItem> &candidate = naturalEnd
        ? successor_->fileEndSuccessor : successor_->successor;
    if (!candidate) {
        stopCountdown();
        return;
    }
    if (!naturalEnd && candidate->videoId == videoId_ && !successor_->successorStartSeconds) {
        stopCountdown();
        return;
    }
    const double credits = *creditsStart_;
    const bool inCredits = duration > 0 && credits < duration && position >= credits;
    const bool eligible = inCredits || (naturalEnd && credits >= 0);
    if (!eligible) {
        stopCountdown();
        return;
    }
    if (!countdownActive_) {
        if (!running) return;
        countdownActive_ = true;
        countdownRemainingMs_ = countdownDurationMs_;
        countdownTitle_ = candidate->title;
        nextEpisodeId_ = candidate->titleId;
        nextVideoId_ = candidate->videoId;
        nextStartPosition_ = candidate->videoId == videoId_
            ? successor_->successorStartSeconds.value_or(candidate->positionSeconds)
            : candidate->positionSeconds;
        countdownTimer_.start();
        if (watchTogetherReporter_ != nullptr) watchTogetherReporter_->reportCredits(position);
        emit countdownChanged();
    } else if (countdownTitle_ != candidate->title || nextEpisodeId_ != candidate->titleId
               || nextVideoId_ != candidate->videoId) {
        countdownRemainingMs_ = countdownDurationMs_;
        countdownTitle_ = candidate->title;
        nextEpisodeId_ = candidate->titleId;
        nextVideoId_ = candidate->videoId;
        nextStartPosition_ = candidate->videoId == videoId_
            ? successor_->successorStartSeconds.value_or(candidate->positionSeconds)
            : candidate->positionSeconds;
        emit countdownChanged();
    }
    if (countdownRemainingMs_ <= 0 && running) {
        countdownRemainingMs_ = 0;
        emit countdownChanged();
        advanceToNextEpisode();
    }
}

void VideoPlayerSession::stopCountdown()
{
    const bool changed = countdownActive_ || !countdownTitle_.isEmpty() || countdownRemainingMs_ != 0;
    countdownTimer_.stop();
    countdownActive_ = false;
    countdownRemainingMs_ = 0;
    countdownTitle_.clear();
    nextEpisodeId_.clear();
    nextVideoId_.clear();
    nextStartPosition_ = 0;
    if (changed) emit countdownChanged();
}

void VideoPlayerSession::advanceToNextEpisode()
{
    if (advancing_ || nextEpisodeId_.isEmpty() || nextVideoId_.isEmpty()) return;
    advancing_ = true;
    const int generation = generation_;
    const VideoPlaybackRequest nextBase = baseRequest_;
    const QString nextId = nextEpisodeId_;
    const QString nextVideo = nextVideoId_;
    const QString nextTitle = countdownTitle_;
    const double start = std::max(0.0, nextStartPosition_);
    stopCountdown();

    const auto launch = [this, generation, nextBase, nextId, nextVideo, nextTitle, start] {
        if (generation != generation_) return;
        QMetaObject::invokeMethod(this, [this, generation, nextBase, nextId, nextVideo, nextTitle, start] {
            if (generation != generation_) return;
            advancing_ = false;
            VideoPlaybackRequest next = nextBase;
            next.videoId = nextVideo;
            next.title = nextTitle;
            next.titleKind = QStringLiteral("episode");
            next.titleId = nextId;
            next.startPosition = start;
            next.startPaused = false;
            next.requestId.clear();
            next.audioStreamIndex.reset();
            next.subtitleStreamIndex.reset();
            next.selectedSubtitleKey.clear();
            next.selectedSubtitleRevision.clear();
            next.discTitle = false;
            next.discTracks.reset();
            next.subtitleOffsetMs = 0;
            next.audioOffsetMs = 0;
            emit nextEpisodeStarted(nextId, nextVideo, nextTitle);
            setResumedAt(0);
            openWith(next, std::nullopt, std::nullopt);
        }, Qt::QueuedConnection);
    };
    if (preferences_) preferences_->whenIdle(launch);
    else launch();
}

void VideoPlayerSession::skipIntro()
{
    if (!activeIntroIndex_ || engine_ == nullptr) return;
    const IntroSegment segment = introSegments_.at(*activeIntroIndex_);
    skippedIntroKey_ = segmentKey(segment);
    setSkipIntroVisible(false);
    engine_->seek(segment.end);
}

void VideoPlayerSession::cancelCountdown()
{
    countdownCancelled_ = true;
    stopCountdown();
}

void VideoPlayerSession::startOver()
{
    if (engine_) engine_->seek(0);
    setResumedAt(0);
}

void VideoPlayerSession::setResumedAt(double position)
{
    if (resumedAt_ == position) return;
    resumedAt_ = position;
    emit resumedAtChanged();
}

void VideoPlayerSession::setSubtitleOffset(int milliseconds)
{
    if (engine_ == nullptr) return;
    engine_->setSubtitleOffsetMs(milliseconds);
    baseRequest_.subtitleOffsetMs = engine_->subtitleOffsetMs();
}

void VideoPlayerSession::setAudioOffset(int milliseconds)
{
    if (engine_ == nullptr) return;
    engine_->setAudioOffsetMs(milliseconds);
    baseRequest_.audioOffsetMs = engine_->audioOffsetMs();
}

void VideoPlayerSession::seekRelative(double deltaSeconds)
{
    if (engine_) engine_->seekRelative(deltaSeconds);
}

bool VideoPlayerSession::applyAudioTrack(const QString &key)
{
    for (const AudioTrackOption &track : information_.audioTracks) {
        if (track.key != key) continue;
        selectedAudioKey_ = key;
        if (engine_ && track.index) engine_->selectAudioTrack(*track.index);
        rebuildTrackLists();
        emit tracksChanged();
        return true;
    }
    return false;
}

bool VideoPlayerSession::selectAudioTrack(const QString &key)
{
    if (!applyAudioTrack(key)) return false;
    chosenAudioKey_ = key;
    if (preferences_ && !episodeId_.isEmpty()) {
        preferences_->saveAudio(key, [this](bool ok, const QString &error) {
            savePreferenceError(ok, error);
        });
    }
    return true;
}

bool VideoPlayerSession::applySubtitleTrack(const QString &key)
{
    if (key == QStringLiteral("off")) {
        selectedSubtitleKey_ = key;
        subtitleStreamIndex_ = -1;
        if (engine_) engine_->selectSubtitleTrack(-1, QString());
        rebuildTrackLists();
        emit tracksChanged();
        return true;
    }
    for (const SubtitleTrackOption &track : information_.subtitleTracks) {
        if (track.key != key) continue;
        selectedSubtitleKey_ = key;
        subtitleStreamIndex_ = track.index;
        if (engine_) {
            engine_->selectSubtitleTrack(track.index.value_or(-1), key, track.fontKeys,
                                         track.title.isEmpty() ? subtitleTrackLabel(track) : track.title,
                                         track.language);
        }
        rebuildTrackLists();
        emit tracksChanged();
        return true;
    }
    return false;
}

bool VideoPlayerSession::selectSubtitleTrack(const QString &key, bool remember)
{
    // Cleared first: an immediate failure of the new track reports through the notice.
    setNotice({});
    if (!applySubtitleTrack(key)) return false;
    chosenSubtitleKey_ = key;
    if (remember && preferences_ && !episodeId_.isEmpty()) {
        preferences_->saveSubtitle(key == QStringLiteral("off") ? QString() : key,
                                   [this](bool ok, const QString &error) {
            savePreferenceError(ok, error);
        });
    }
    return true;
}

bool VideoPlayerSession::selectQuality(const QString &key)
{
    if (baseRequest_.discTitle) return false;
    QString wanted = key.trimmed();
    if (wanted.isEmpty() || wanted == QStringLiteral("auto")) {
        wanted = QStringLiteral("auto");
    } else {
        bool known = false;
        for (const QualityChoiceOption &choice : information_.qualityChoices) {
            if (choice.id == wanted) {
                known = true;
                break;
            }
        }
        if (!known) return false;
        if (wanted == QStringLiteral("source") && engine_ != nullptr && !engine_->sourceQualityAvailable()) {
            return false;
        }
    }
    if (engine_ != nullptr && !engine_->selectQualityTier(wanted)) return false;
    qualityMessage_.clear();
    selectedQualityKey_ = wanted;
    emit qualityChanged();
    return true;
}

int VideoPlayerSession::countdownSeconds() const
{
    if (!countdownActive_) return 0;
    return std::max(0, (countdownRemainingMs_ + 999) / 1000);
}

void VideoPlayerSession::setAutoSkipIntro(bool enabled)
{
    autoSkipIntroExplicit_ = true;
    if (autoSkipIntro_ == enabled) return;
    autoSkipIntro_ = enabled;
    emit settingsChanged();
    updatePlaybackUi();
}

void VideoPlayerSession::setAutoplayNextEpisode(bool enabled)
{
    autoplayNextEpisodeExplicit_ = true;
    if (autoplayNextEpisode_ == enabled) return;
    autoplayNextEpisode_ = enabled;
    emit settingsChanged();
    updatePlaybackUi();
}

void VideoPlayerSession::setSkipIntroVisible(bool visible)
{
    if (skipIntroVisible_ == visible) return;
    skipIntroVisible_ = visible;
    emit skipIntroChanged();
}

QString VideoPlayerSession::segmentKey(const IntroSegment &segment)
{
    return QStringLiteral("%1:%2:%3")
        .arg(segment.episodePublicId)
        .arg(segment.start, 0, 'f', 3)
        .arg(segment.end, 0, 'f', 3);
}

} // namespace baander::playback
