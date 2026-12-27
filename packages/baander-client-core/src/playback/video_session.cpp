#include "baander/client/playback/video_session.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <tuple>
#include <utility>

namespace baander::client {

namespace {

constexpr milliseconds kSecond{1000};
/** How a playback session names the choice of no subtitles. */
constexpr const char *kNoSubtitle = "off";
constexpr const char *kAsks = "The server cannot send this video within your quality limit for metered connections. Play it anyway?";
constexpr const char *kSilent = "No sound output could be opened. Check the audio output. The sound comes back by itself.";
constexpr const char *kPreparingSubtitle = "The subtitles are being prepared. They appear when they are ready.";

/** Stream -1, because without any stream the player shows the one that the file marks as default. */
VideoSubtitle subtitlesOff()
{
    VideoSubtitle none;
    none.stream = -1;
    return none;
}

VideoSubtitle subtitleOf(const SubtitleTrack &track)
{
    return {
        .key = track.key,
        // The listing can name an older revision of a subtitle file than the server has.
        .revision = isSidecarSubtitleKey(track.key) ? std::string() : track.listingRevision,
        .stream = track.index,
        .title = track.title.empty() ? subtitleTrackLabel(track) : track.title,
        .language = track.language,
        .fontKeys = track.fontKeys,
        .codec = track.codec,
        .isText = track.isText,
    };
}

/** A film that stands upright has as many as it is wide, as in the server's names for the qualities. */
int linesOf(const QualityChoice &choice)
{
    return choice.width > 0 ? std::min(choice.width, choice.height) : choice.height;
}

template<class Track>
const Track *trackWith(const std::vector<Track> &tracks, const std::string &key)
{
    const auto found = std::ranges::find(tracks, key, &Track::key);
    return found == tracks.end() ? nullptr : &*found;
}

} // namespace

VideoSession::VideoSession(Loop &loop, VideoPlayback &video, ViewingProgress &progress)
    : loop_(loop)
    , video_(video)
    , countdownStep_(loop, [this] { countDown(); })
{
    scope_.connect(video_.changed, [this](const VideoChange &change) { videoChanged(change); });
    scope_.connect(progress.reported, [this](const ProgressReport &report) {
        if (together_ != nullptr) together_->mirror(report);
    });
}

void VideoSession::endUpdate()
{
    if (--updates_ > 0 || change_ == VideoSessionChange()) return;
    const VideoSessionChange change = std::exchange(change_, {});
    changed(change);
}

void VideoSession::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    api_ = api;
    title_.restart();
    preferences_.reset();
    if (api == nullptr) return;
    preferences_.emplace(loop_, *api);
    preferences_->watch(request_.videoId, episodeId());
    // Nothing answers what the client before was asked.
    if (state_ == State::Loading) askServer();
}

// Opening a title.

void VideoSession::open(VideoRequest request)
{
    const Update update(*this);
    Chosen chosen;
    // Playback that comes from another device names the subtitle that was chosen there.
    if (request.localFile.empty() && !request.subtitle.key.empty()) {
        chosen.subtitle = request.subtitle.key == kNoSubtitle ? std::string() : request.subtitle.key;
    }
    begin(std::move(request), std::move(chosen));
    // A party decides where its video is, so there is nothing for the viewer to start over from.
    setResumedAt(request_.party.empty() ? played_ : 0);
}

bool VideoSession::retry()
{
    if (request_.videoId.empty()) return false;
    VideoRequest request = request_;
    request.startPosition = played_;
    request.startPaused = false;
    request.qualityTier.reset();
    if (quality_ != kAutomaticQuality && !limited_) request.qualityTier = quality_;
    begin(std::move(request), chosen_);
    return true;
}

void VideoSession::begin(VideoRequest request, Chosen chosen)
{
    const Update update(*this);
    title_.restart();
    unanswered_ = 0;
    request_ = std::move(request);
    request_.startPosition = std::max(0.0, request_.startPosition);
    if (request_.titleKind.empty()) request_.titleKind = "movie";
    if (request_.title.empty()) request_.title = request_.titleId;
    chosen_ = std::move(chosen);
    played_ = request_.startPosition;

    state_ = State::Loading;
    errorMessage_.clear();
    setNotice({});
    setInformation({}, Information::Loading);
    audioKey_.clear();
    subtitleKey_ = chosen_.subtitle.value_or(std::string());
    quality_ = request_.qualityTier.value_or(std::string());
    if (quality_.empty()) quality_ = kAutomaticQuality;
    qualityMessage_.clear();
    limited_ = limitWaits_ = asksFirst_ = false;
    episode_ = {};
    setNext({});
    change_.state = change_.tracks = change_.quality = change_.intro = true;

    video_.stop();
    video_.setSubtitleOffset(request_.subtitleOffsetMs);
    video_.setAudioOffset(request_.audioOffsetMs);
    if (together_ != nullptr) {
        together_->watch({.videoId = request_.videoId, .titleKind = request_.titleKind, .titleId = request_.titleId,
                          .sourceGeneration = request_.sourceGeneration});
    }
    if (!request_.localFile.empty()) return startFile();
    if (api_ == nullptr) return fail(kNoClient);
    if (request_.videoId.empty()) return fail("No video was requested.");
    preferences_->watch(request_.videoId, episodeId());
    video_.awaitStart(request_);
    askServer();
}

void VideoSession::fail(const char *message)
{
    state_ = State::Failed;
    errorMessage_ = message;
    change_.state = true;
}

void VideoSession::askServer()
{
    const std::string episode = episodeId();
    title_.restart();
    outage_ = false;
    unanswered_ = episode.empty() ? 3 : 5;
    askInformation([this] { answered(); });
    preferences_->load(title_.callback([this](const std::expected<void, Failure> &) { answered(); }));
    ask("/api/user/settings", [this](const Json &answer) {
        const bool skips = readUserSwitch(answer, "video.auto_skip_intro").value_or(skipsIntros_);
        const bool plays = readUserSwitch(answer, "video.autoplay_next_episode").value_or(playsNextEpisode_);
        if (!ownSkipsIntros_ && std::exchange(skipsIntros_, skips) != skips) change_.settings = true;
        if (!ownPlaysNextEpisode_ && std::exchange(playsNextEpisode_, plays) != plays) change_.settings = true;
    });
    if (episode.empty()) return;
    const std::string path = "/api/tv/episodes/" + percentEncoded(episode) + "/videos/" + percentEncoded(request_.videoId);
    ask(path + "/intro-segments", [this](const Json &answer) { episode_.intros = readIntroSegments(answer); });
    ask(path + "/up-next", [this](const Json &answer) { episode_.successor = readEpisodeSuccessor(answer); });
}

void VideoSession::ask(std::string path, std::function<void(const Json &)> take)
{
    api_->send(getRequest(std::move(path)), title_.callback([this, take = std::move(take)](const ApiAnswer &answer) {
        const Update update(*this);
        if (answer.ok()) take(answer.json());
        answered();
    }));
}

void VideoSession::askInformation(std::function<void()> done)
{
    fetch(loop_, *api_, getRequest(videoPath("/playback-information")), readPlaybackInformation,
          title_.callback([this, done = std::move(done)](const std::expected<PlaybackInformation, Failure> &found) {
              const Update update(*this);
              if (found) setInformation(*found, Information::Ready);
              else {
                  outage_ = isOutage(found.error());
                  setInformation({}, Information::Failed);
              }
              done();
          }));
}

void VideoSession::answered()
{
    if (--unanswered_ > 0) return;
    // A title without its tracks and qualities would start in others than the member wants.
    if (outage_ && video_.awaitServer(scope_.callback([this] { askServer(); }))) return;
    start();
}

void VideoSession::start()
{
    const Update update(*this);
    VideoRequest request = request_;
    if (isAboveLimit(request.qualityTier.value_or(kAutomaticQuality))) {
        const QualityChoice *best = bestWithinLimit();
        if (best == nullptr) return askFirst();
        request.qualityTier = best->id;
        limited_ = true;
    }
    if (std::exchange(asksFirst_, false)) change_.quality = true;
    const AudioTrack *audio = openingAudio();
    const SubtitleTrack *subtitle = openingSubtitle();
    // The viewer can have moved or paused the title while it loaded.
    request.startPosition = request_.startPosition = played_ = video_.position();
    request.startPaused = request_.startPaused = video_.isPaused();
    if (audio != nullptr) {
        audioKey_ = audio->key;
        if (audio->index) request.audioStreamIndex = audio->index;
    }
    subtitleKey_ = subtitle != nullptr ? subtitle->key : std::string();
    request.subtitle = subtitle != nullptr ? subtitleOf(*subtitle) : subtitlesOff();
    state_ = State::Ready;
    change_.state = change_.tracks = true;
    video_.play(std::move(request));
}

void VideoSession::startFile()
{
    audioKey_ = chosen_.audio.value_or(std::string());
    subtitleKey_ = chosen_.subtitle.value_or(std::string());
    VideoRequest request = request_;
    if (!chosen_.subtitle) request.subtitle = subtitlesOff();
    state_ = State::Ready;
    video_.play(std::move(request));
}

bool VideoSession::jumpWithinDiscTitle(const VideoRequest &request)
{
    if (state_ != State::Ready || !isOpen() || !request.discTitle || !request_.discTitle || request.videoId != request_.videoId) return false;
    const Update update(*this);
    request_.discTracks = request.discTracks;
    chosen_ = {};
    applyOpeningTracks();
    video_.seek(request.startPosition);
    return true;
}

void VideoSession::startOver()
{
    const Update update(*this);
    video_.seek(0);
    setResumedAt(0);
}

void VideoSession::close()
{
    const Update update(*this);
    title_.restart();
    unanswered_ = 0;
    if (std::exchange(asksFirst_, false)) change_.quality = true;
    if (state_ == State::Loading) {
        state_ = State::Idle;
        change_.state = true;
    }
    video_.stop();
}

// What there is to choose from.

std::string VideoSession::episodeId() const
{
    // The saved tracks, the intro and the successor of an episode are the server's to tell.
    return request_.titleKind == "episode" && request_.localFile.empty() ? request_.titleId : std::string();
}

std::string VideoSession::videoPath(std::string_view route) const
{
    return Query().addPresent("party", request_.party).appendedTo("/api/videos/" + percentEncoded(request_.videoId) + std::string(route));
}

std::string VideoSession::previewPath() const
{
    return information_.preview ? videoPath("/timeline-preview") : std::string();
}

void VideoSession::setInformation(PlaybackInformation information, Information state)
{
    information_ = std::move(information);
    // The source first, then from the highest quality to the lowest.
    std::ranges::sort(information_.qualityChoices, {}, [](const QualityChoice &choice) {
        return std::tuple(choice.id != kSourceQuality, -choice.height, choice.id);
    });
    informationState_ = state;
    video_.setFileTracks(information_.audioTracks, information_.subtitleTracks);
    change_.information = change_.tracks = change_.quality = true;
}

void VideoSession::reloadInformation()
{
    if (informationState_ != Information::Failed || api_ == nullptr) return;
    const Update update(*this);
    setInformation({}, Information::Loading);
    askInformation([this] {
        // A title that has not started yet picks its tracks when it does.
        if (state_ == State::Ready && informationState_ == Information::Ready) applyOpeningTracks();
    });
}

void VideoSession::readFile()
{
    if (!video_.playsLocalFile() || !video_.contents()) return;
    const ItemContents &contents = *video_.contents();
    if (!chosen_.audio) {
        const auto playing = std::ranges::find(contents.audioTracks, contents.playingAudio, &AudioTrack::index);
        if (playing != contents.audioTracks.end()) audioKey_ = playing->key;
    }
    setInformation({.qualityChoices = {}, .audioTracks = contents.audioTracks, .subtitleTracks = contents.subtitleTracks,
                    .chapters = contents.chapters, .preview = {}}, Information::Ready);
}

const AudioTrack *VideoSession::openingAudio() const
{
    const std::vector<AudioTrack> &tracks = information_.audioTracks;
    if (chosen_.audio) {
        if (const AudioTrack *track = trackWith(tracks, *chosen_.audio)) return track;
    }
    if (request_.discTracks && request_.discTracks->audioStream) {
        if (const AudioTrack *track = discTrack(tracks, *request_.discTracks->audioStream, request_.discTracks->audioLanguage)) return track;
    }
    return chosenTrack(tracks, preferences_ ? preferences_->audio() : AudioSelection());
}

const SubtitleTrack *VideoSession::openingSubtitle() const
{
    const std::vector<SubtitleTrack> &tracks = information_.subtitleTracks;
    if (chosen_.subtitle) {
        if (chosen_.subtitle->empty()) return nullptr;
        if (const SubtitleTrack *track = trackWith(tracks, *chosen_.subtitle)) return track;
    }
    if (request_.discTracks) {
        const DiscTracks &disc = *request_.discTracks;
        if (!disc.subtitleStream) return nullptr;
        if (const SubtitleTrack *track = discTrack(tracks, *disc.subtitleStream, disc.subtitleLanguage)) return track;
    }
    return chosenTrack(tracks, preferences_ ? preferences_->subtitle() : SubtitleSelection());
}

// What the viewer chooses.

void VideoSession::applyOpeningTracks()
{
    if (const AudioTrack *audio = openingAudio(); audio != nullptr && audio->key != audioKey_) applyAudio(audio->key);
    const SubtitleTrack *subtitle = openingSubtitle();
    const std::string key = subtitle != nullptr ? subtitle->key : std::string();
    if (key != subtitleKey_) applySubtitle(key);
}

bool VideoSession::applyAudio(const std::string &key)
{
    const AudioTrack *track = trackWith(information_.audioTracks, key);
    if (track == nullptr) return false;
    audioKey_ = key;
    change_.tracks = true;
    if (track->index) {
        request_.audioStreamIndex = track->index;
        video_.selectAudio(*track->index);
    }
    return true;
}

bool VideoSession::applySubtitle(const std::string &key)
{
    const SubtitleTrack *track = trackWith(information_.subtitleTracks, key);
    if (track == nullptr && !key.empty()) return false;
    subtitleKey_ = key;
    change_.tracks = true;
    request_.subtitle = track != nullptr ? subtitleOf(*track) : subtitlesOff();
    video_.selectSubtitle(request_.subtitle);
    return true;
}

bool VideoSession::selectAudio(const std::string &key)
{
    const Update update(*this);
    if (!applyAudio(key)) return false;
    chosen_.audio = key;
    if (preferences_ && !episodeId().empty()) preferences_->saveAudio(key, saved());
    return true;
}

bool VideoSession::selectSubtitle(const std::string &key, bool remember)
{
    const Update update(*this);
    // A subtitle that cannot be shown can fail at once, so its choice is noted before.
    const std::optional<std::string> before = std::exchange(chosen_.subtitle, key);
    setNotice({});
    if (!applySubtitle(key)) {
        chosen_.subtitle = before;
        return false;
    }
    if (remember && preferences_ && !episodeId().empty()) preferences_->saveSubtitle(key, saved());
    return true;
}

SeriesTrackPreferences::Done VideoSession::saved()
{
    return scope_.callback([this](const std::expected<void, Failure> &result) {
        const Update update(*this);
        if (!result) setNotice(result.error().message);
    });
}

std::vector<QualityChoice> VideoSession::qualityOptions() const
{
    std::vector<QualityChoice> options{{.id = kAutomaticQuality, .label = "Auto"}};
    const bool sendsSource = video_.delivery() && video_.delivery()->sourceQualityAvailable;
    std::ranges::copy_if(information_.qualityChoices, std::back_inserter(options),
                         [sendsSource](const QualityChoice &choice) { return choice.id != kSourceQuality || sendsSource; });
    return options;
}

std::string VideoSession::deliveryLabel() const
{
    if (!video_.delivery()) return {};
    switch (video_.delivery()->kind) {
    case DeliveryKind::Original: return "Direct play";
    case DeliveryKind::Copy: return "Direct stream";
    case DeliveryKind::Encoded: return "Transcoding";
    case DeliveryKind::Cached: return quality_ == kAutomaticQuality || quality_ == kSourceQuality ? "Cached stream" : "Cached transcode";
    case DeliveryKind::Incompatible: break;
    }
    return {};
}

bool VideoSession::selectQuality(const std::string &quality)
{
    if (request_.discTitle) return false;
    if (!std::ranges::contains(qualityOptions(), quality, &QualityChoice::id)) return false;
    const Update update(*this);
    if (!video_.selectQuality(quality)) return false;
    quality_ = quality;
    chosen_.quality = true;
    limited_ = limitWaits_ = false;
    qualityMessage_.clear();
    change_.quality = true;
    return true;
}

bool VideoSession::isAboveLimit(const std::string &quality) const
{
    if (!limit_ || chosen_.quality || request_.discTitle || !request_.localFile.empty()) return false;
    // The server may send the source when it chooses.
    const std::string id = quality == kAutomaticQuality ? kSourceQuality : quality;
    const auto choice = std::ranges::find(information_.qualityChoices, id, &QualityChoice::id);
    return choice == information_.qualityChoices.end() || choice->height <= 0 || linesOf(*choice) > *limit_;
}

const QualityChoice *VideoSession::bestWithinLimit() const
{
    // The best comes first.
    const auto best = std::ranges::find_if(information_.qualityChoices, [this](const QualityChoice &choice) {
        return choice.id != kSourceQuality && choice.height > 0 && linesOf(choice) <= *limit_;
    });
    return best == information_.qualityChoices.end() ? nullptr : &*best;
}

void VideoSession::setQualityLimit(std::optional<int> lines)
{
    if (limit_ == lines) return;
    const Update update(*this);
    limit_ = lines;
    if (asksFirst_) start();
    else followLimit();
}

void VideoSession::followLimit()
{
    limitWaits_ = false;
    if (state_ != State::Ready || !isAboveLimit(video_.request().qualityTier.value_or(kAutomaticQuality))) return;
    const QualityChoice *best = bestWithinLimit();
    // The viewer can go back into a title that has ended.
    if (!isOpen() && video_.state() != VideoState::Negotiating) limitWaits_ = true;
    else if (best == nullptr) askFirst();
    else if (video_.selectQuality(best->id)) limited_ = true;
    else limitWaits_ = true;
}

void VideoSession::askFirst()
{
    state_ = State::Loading;
    asksFirst_ = change_.state = change_.quality = true;
    // The next episode would begin by itself.
    setNext({});
    VideoRequest title = request_;
    title.startPosition = video_.playhead();
    title.startPaused = video_.isPaused();
    video_.awaitStart(std::move(title));
}

bool VideoSession::playAnyway()
{
    if (!asksFirst_) return false;
    const Update update(*this);
    chosen_.quality = true;
    start();
    return true;
}

std::string VideoSession::question() const
{
    return asksFirst_ ? kAsks : "";
}

void VideoSession::setSubtitleOffset(int milliseconds)
{
    video_.setSubtitleOffset(milliseconds);
    request_.subtitleOffsetMs = video_.request().subtitleOffsetMs;
}

void VideoSession::setAudioOffset(int milliseconds)
{
    video_.setAudioOffset(milliseconds);
    request_.audioOffsetMs = video_.request().audioOffsetMs;
}

void VideoSession::setSkipsIntros(bool skips)
{
    const Update update(*this);
    ownSkipsIntros_ = true;
    if (std::exchange(skipsIntros_, skips) != skips) change_.settings = true;
    follow();
}

void VideoSession::setPlaysNextEpisode(bool plays)
{
    const Update update(*this);
    ownPlaysNextEpisode_ = true;
    if (std::exchange(playsNextEpisode_, plays) != plays) change_.settings = true;
    follow();
}

void VideoSession::setNotice(const std::string &notice)
{
    if (std::exchange(notice_, notice) != notice) change_.notice = true;
}

std::string VideoSession::notice() const
{
    return silent_ ? kSilent : notice_;
}

void VideoSession::dismissNotice()
{
    const Update update(*this);
    setNotice({});
}

void VideoSession::setResumedAt(double position)
{
    if (std::exchange(resumedAt_, position) != position) change_.resumed = true;
}

void VideoSession::dismissResume()
{
    const Update update(*this);
    setResumedAt(0);
}

// What the video does.

bool VideoSession::isOpen() const
{
    const VideoState state = video_.state();
    return !video_.isPresentation() && (state == VideoState::Playing || state == VideoState::Paused || state == VideoState::Loading);
}

void VideoSession::videoChanged(const VideoChange &change)
{
    const Update update(*this);
    if (change.failed && state_ == State::Loading) fail(video_.errorMessage().c_str());
    if (change.position && (isOpen() || video_.isReconnecting()) && video_.request().videoId == request_.videoId) played_ = video_.position();
    if (change.delivery) change_.quality = true;
    if (change.quality) {
        const std::string quality = video_.request().qualityTier.value_or(kAutomaticQuality);
        if (std::exchange(quality_, quality) != quality) change_.quality = true;
    }
    if (!change.refusedQuality.empty()) {
        if (!std::exchange(limited_, false)) {
            qualityMessage_ = "The chosen quality is not available for this video, so it plays in Auto quality.";
            change_.quality = true;
        }
        if (isAboveLimit(kAutomaticQuality)) askFirst();
    }
    if (change.subtitlePreparation) {
        if (video_.isPreparingSubtitle()) setNotice(kPreparingSubtitle);
        else if (notice_ == kPreparingSubtitle) setNotice({});
    }
    if (!change.subtitleFailure.empty()) {
        chosen_.subtitle.reset();
        request_.subtitle = subtitlesOff();
        subtitleKey_.clear();
        change_.tracks = true;
        setNotice(change.subtitleFailure);
    }
    if (std::exchange(silent_, video_.isSilent()) != video_.isSilent()) change_.notice = true;
    if (change.contents) readFile();
    if (limitWaits_) followLimit();
    follow();
}

void VideoSession::follow()
{
    if (state_ != State::Ready) return;
    followIntro();
    followCredits();
}

void VideoSession::followIntro()
{
    const double position = video_.position();
    const auto inside = std::ranges::find_if(episode_.intros, [&](const IntroSegment &intro) {
        return intro.end <= video_.duration() && position >= intro.start && position < intro.end;
    });
    const std::optional<IntroSegment> intro = inside == episode_.intros.end() ? std::nullopt : std::optional(*inside);
    const bool could = canSkipIntro();
    if (std::exchange(episode_.intro, intro) != intro) episode_.introSkipped = false;
    const bool skips = canSkipIntro() && skipsIntros_ && isPlaying();
    if (skips) episode_.introSkipped = true;
    if (canSkipIntro() != could) change_.intro = true;
    if (skips) video_.seek(intro->end);
}

void VideoSession::skipIntro()
{
    if (!canSkipIntro()) return;
    const Update update(*this);
    episode_.introSkipped = true;
    change_.intro = true;
    video_.seek(episode_.intro->end);
}

std::optional<NextEpisode> VideoSession::upcoming() const
{
    const std::optional<EpisodeSuccessor> &follows = episode_.successor;
    if (!playsNextEpisode_ || episode_.isDecided || !follows || !follows->creditsStartSeconds) return {};
    if (follows->sourceEpisodeId != episodeId() || follows->sourceVideoId != request_.videoId) return {};
    const double credits = *follows->creditsStartSeconds;
    const bool isOver = video_.state() == VideoState::Ended;
    if (credits < 0 || (!isOver && (credits >= video_.duration() || video_.position() < credits))) return {};
    const std::optional<ViewingItem> &item = isOver ? follows->fileEndSuccessor : follows->successor;
    if (!item) return {};
    double start = item->positionSeconds;
    if (item->videoId == request_.videoId) {
        if (!isOver && !follows->successorStartSeconds) return {};
        start = follows->successorStartSeconds.value_or(start);
    }
    return NextEpisode{.episodeId = item->titleId, .videoId = item->videoId, .title = item->title, .start = std::max(0.0, start)};
}

void VideoSession::followCredits()
{
    const std::optional<NextEpisode> next = upcoming();
    const bool runs = isPlaying() || video_.state() == VideoState::Ended;
    if (next != next_ && (!next || next_ || runs)) setNext(next);
    if (!next_) return;
    if (!runs) {
        countdownLeft_ = countdown();
        countdownStep_.stop();
    } else if (!countdownStep_.isActive()) {
        runCountdown();
    }
}

void VideoSession::setNext(std::optional<NextEpisode> next)
{
    if (next && !next_ && together_ != nullptr) together_->reportCredits(video_.position(), loop_.wallNow());
    countdownStep_.stop();
    countdownLeft_ = next ? countdownDuration_ : milliseconds(0);
    next_ = std::move(next);
    change_.countdown = true;
}

void VideoSession::runCountdown()
{
    // The viewer sees whole seconds, so a step goes to the next one.
    const milliseconds part = countdownLeft_ % kSecond;
    const milliseconds step = std::min(countdownLeft_, part > milliseconds(0) ? part : kSecond);
    countdownLeft_ -= step;
    countdownStep_.start(step);
}

void VideoSession::countDown()
{
    const Update update(*this);
    change_.countdown = true;
    if (countdownLeft_ > milliseconds(0)) runCountdown();
    else playNext();
}

void VideoSession::cancelCountdown()
{
    const Update update(*this);
    episode_.isDecided = true;
    setNext({});
}

void VideoSession::playNext()
{
    const NextEpisode next = *next_;
    episode_.isDecided = true;
    setNext({});
    auto open = title_.callback([this, next] {
        const Update update(*this);
        change_.nextEpisode = next;
        setResumedAt(0);
        VideoRequest request = request_;
        request.videoId = next.videoId;
        request.title = next.title;
        request.titleKind = "episode";
        request.titleId = next.episodeId;
        request.requestId.clear();
        request.startPosition = next.start;
        request.startPaused = false;
        request.audioStreamIndex.reset();
        request.subtitle = {};
        request.audioOffsetMs = request.subtitleOffsetMs = 0;
        request.discTitle = false;
        request.discTracks.reset();
        begin(std::move(request), {});
    });
    // The server chooses the next episode's tracks by the choices that are being saved.
    if (preferences_) preferences_->whenIdle(open);
    else open();
}

} // namespace baander::client
