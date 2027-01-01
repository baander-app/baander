#include "baander/client/playback/now_playing.h"

#include "baander/client/library/music.h"
#include "baander/client/playback/playback_commands.h"
#include "baander/client/playback/video_title.h"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

/** Positions of a running player arrive late by up to about a second. */
constexpr double kJumpSeconds = 1.5;

bool isActive(MusicState state)
{
    return state == MusicState::Playing || state == MusicState::Loading;
}

bool isActive(VideoState state)
{
    return state == VideoState::Playing || state == VideoState::Loading || state == VideoState::Negotiating;
}

std::string publicIdOf(const Json &track)
{
    return track["publicId"].string();
}

} // namespace

std::string_view nameOf(PlayingItem::Kind kind)
{
    switch (kind) {
    case PlayingItem::Kind::None: break;
    case PlayingItem::Kind::Song: return "song";
    case PlayingItem::Kind::Station: return "station";
    case PlayingItem::Kind::Video: return "video";
    case PlayingItem::Kind::Spoken: return "spoken";
    }
    return {};
}

Json toJson(const PlayingItem &item)
{
    return Json::object({
        {"kind", nameOf(item.kind)},
        {"id", item.id},
        {"title", item.title},
        {"subtitle", item.subtitle},
        {"album", item.album},
        {"chapter", item.chapter},
        {"chapterIndex", item.chapterIndex},
        {"episode", item.episode},
        {"chapterStart", item.chapterStart},
        {"chapterLength", item.chapterLength},
        {"artworkUrl", item.artworkUrl},
        {"remote", item.remote},
        {"live", item.live},
        {"playing", item.playing},
        {"waiting", item.waiting},
        {"reconnecting", item.reconnecting},
        {"preparing", item.preparing},
        {"message", item.message},
        {"duration", item.duration},
        {"volume", item.volume},
        {"rate", item.rate},
        {"canSkip", item.canSkip},
        {"canSeek", item.canSeek},
    });
}

NowPlaying::NowPlaying(Loop &loop, const DevicePlayers &players, const PlaybackCoordinator::Parts &parts, PlaybackCoordinator &coordinator)
    : loop_(loop)
    , players_(players)
    , parts_(parts)
    , coordinator_(coordinator)
    , spoken_(loop, players, parts, coordinator)
    , lastPositionAt_(loop.now())
{
    const auto soon = [this] { refreshSoon(); };
    scope_.connect(players_.music.changed, [this](const MusicChange &change) {
        if (change.position) followPosition();
        if (change.state || change.track || change.duration || change.volume || change.paused || change.waiting || change.recovering) refreshSoon();
    });
    scope_.connect(players_.queue.changed, [this](const QueueChange &change) {
        followQueue(change);
        refreshSoon();
    });
    scope_.connect(players_.radio.changed, soon);
    scope_.connect(spoken_.changed, soon);
    scope_.connect(players_.video.changed, [this](const VideoChange &change) {
        if (change.position) followPosition();
        if (change.state || change.duration || change.volume || change.paused || change.waiting) refreshSoon();
    });
    scope_.connect(players_.videoSession.changed, [this](const VideoSessionChange &) { refreshSoon(); });
    scope_.connect(players_.authority.ownerChanged, soon);
    scope_.connect(players_.authority.partyControlChanged, soon);
    scope_.connect(parts_.session.changed, soon);
    scope_.connect(parts_.session.positionChanged, [this] { followPosition(); });
    scope_.connect(parts_.session.failed, [this](const std::string &) { followRefusal(); });
    scope_.connect(parts_.party.changed, soon);
    scope_.connect(coordinator_.changed, soon);
    refresh();
}

bool NowPlaying::isRemote() const
{
    return parts_.session.isRemote() && !parts_.party.playsHere() && !players_.music.radio();
}

bool NowPlaying::isVideoHere() const
{
    return coordinator_.isVideoOpen() && !isRemote();
}

const AwaitedEpisode *NowPlaying::awaited() const
{
    const std::optional<AwaitedEpisode> &episode = spoken_.getting();
    return episode && !parts_.party.playsHere() ? &*episode : nullptr;
}

bool NowPlaying::steersStart() const
{
    return spoken_.isStarting() && (!spoken_.getting() || awaited() != nullptr);
}

double NowPlaying::position() const
{
    if (awaited() != nullptr) return 0;
    if (isRemote()) return std::max(0.0, parts_.session.position());
    if (isVideoHere()) return std::max(0.0, players_.video.position());
    return std::max(0.0, players_.spoken.item() ? players_.spoken.position() : players_.music.position());
}

PlayingItem NowPlaying::controlsItem() const
{
    PlayingItem item = item_;
    if (item.chapter.empty()) return item;
    item.id += "#" + std::to_string(item.chapterIndex);
    item.album = std::exchange(item.title, item.chapter);
    item.duration = item.chapterLength;
    return item;
}

double NowPlaying::controlsPosition() const
{
    return item_.chapter.empty() ? position() : std::clamp(position() - item_.chapterStart, 0.0, item_.chapterLength);
}

void NowPlaying::seekControls(double seconds)
{
    if (std::isfinite(seconds)) seek(item_.chapter.empty() ? seconds : item_.chapterStart + std::clamp(seconds, 0.0, item_.chapterLength));
}

PlayingItem NowPlaying::readAwaited(const AwaitedEpisode &episode) const
{
    PlayingItem item;
    item.kind = PlayingItem::Kind::Spoken;
    item.id = episode.publicId;
    item.title = episode.title;
    item.subtitle = episode.show;
    item.episode = true;
    item.artworkUrl = episode.coverUrl;
    item.remote = isRemote();
    item.playing = !episode.hasFailed() && !spoken_.isStartPaused();
    item.preparing = !episode.hasFailed();
    item.message = episode.failure;
    item.volume = item.remote ? parts_.session.volume().value_or(1) : players_.music.volume();
    return item;
}

PlayingItem NowPlaying::read() const
{
    if (const AwaitedEpisode *episode = awaited()) return readAwaited(*episode);
    PlayingItem item;
    if (isRemote()) readRemote(item);
    else if (isVideoHere()) readVideo(item);
    else readMusic(item);
    if (item.kind == PlayingItem::Kind::None) return {};

    const bool hasControl = players_.authority.hasControl();
    const SpokenItem *book = spoken_.item();
    item.canSkip = hasControl && (item.kind == PlayingItem::Kind::Song || (book != nullptr && book->chapters.size() > 1));
    // The menu of a disc loops through scenes that have no place to seek to.
    const bool isMenu = item.kind == PlayingItem::Kind::Video && !item.remote && players_.video.isPresentation();
    item.canSeek = hasControl && item.duration > 0 && !isMenu;
    if (std::string artwork = parts_.party.artworkPath(); !artwork.empty()) item.artworkUrl = std::move(artwork);
    return item;
}

void NowPlaying::readMusic(PlayingItem &item) const
{
    const MusicPlayback &music = players_.music;
    if (music.radio()) readStation(item);
    else if (players_.spoken.item()) readSpoken(item);
    else readSong(item);
    item.waiting = item.waiting || music.isBuffering();
    item.reconnecting = music.isRecovering();
    item.message = music.errorMessage();
}

void NowPlaying::readSong(PlayingItem &item) const
{
    // Nothing is loaded after a start or a stop, but the queue still has its place.
    const Json loaded = players_.music.currentTrack();
    const Json &track = loaded.empty() ? players_.queue.currentTrack() : loaded;
    if (track.empty()) return;
    item.kind = PlayingItem::Kind::Song;
    item.id = track["publicId"].string();
    item.title = track["title"].string();
    item.subtitle = track["artistName"].string();
    item.album = track["albumName"].string();
    item.artworkUrl = artworkOf(track);
    item.playing = isActive(players_.music.state());
    item.duration = players_.music.duration() > 0 ? players_.music.duration() : track["length"].number();
    item.volume = players_.music.volume();
}

void NowPlaying::readStation(PlayingItem &item) const
{
    const RadioStream &stream = *players_.music.radio();
    const Json &station = players_.radio.station();
    item.kind = PlayingItem::Kind::Station;
    item.id = "radio:" + stream.stationId;
    item.title = stream.title;
    if (station["publicId"].string() == stream.stationId) item.subtitle = station["placeText"].string();
    if (item.subtitle.empty()) item.subtitle = "Radio";
    item.album = "Live radio";
    item.artworkUrl = stream.artworkUrl;
    item.live = true;
    item.playing = isActive(players_.music.state());
    item.volume = players_.music.volume();
}

void NowPlaying::readVideo(PlayingItem &item) const
{
    const VideoPlayback &video = players_.video;
    item.kind = PlayingItem::Kind::Video;
    item.id = "video:" + video.request().videoId;
    item.title = coordinator_.videoTitle().empty() ? "Video" : coordinator_.videoTitle();
    item.subtitle = "Video";
    item.artworkUrl = videoArtwork_;
    item.playing = isActive(video.state());
    item.waiting = video.waiting().has_value();
    item.reconnecting = video.isReconnecting();
    item.duration = video.duration();
    item.volume = video.volume();
}

void NowPlaying::readSpoken(PlayingItem &item) const
{
    item.kind = PlayingItem::Kind::Spoken;
    item.title = "Spoken audio";
    item.rate = spoken_.rate();
    item.playing = spoken_.isPlaying();
    item.waiting = spoken_.isResuming();
    item.preparing = !isRemote() && players_.spoken.isPreparing();
    item.volume = players_.music.volume();
    const SpokenItem *open = spoken_.item();
    if (open == nullptr) return;
    const SpokenItem::Span chapter = open->chapterAt(spoken_.position());
    item.id = open->publicId;
    item.episode = open->isEpisode();
    if (!open->title.empty()) item.title = open->title;
    item.subtitle = open->byline;
    item.artworkUrl = open->coverUrl;
    item.duration = open->duration;
    item.chapter = chapter.name;
    item.chapterIndex = chapter.index;
    item.chapterStart = chapter.start;
    item.chapterLength = chapter.length();
}

void NowPlaying::readRemote(PlayingItem &item) const
{
    const PlaybackSessionClient &session = parts_.session;
    if (session.remoteKind() == "video") {
        item.kind = PlayingItem::Kind::Video;
        item.id = "video:" + session.videoTitle();
        item.title = session.videoTitle().empty() ? "Video" : session.videoTitle();
        item.subtitle = "Video";
        item.artworkUrl = session.videoArtworkUrl();
    } else if (session.remoteKind() == "spoken") {
        readSpoken(item);
    } else {
        readSong(item);
    }
    item.remote = true;
    item.playing = session.isPlaying() || item.waiting;
    item.duration = session.duration();
    item.volume = session.volume().value_or(1);
}

void NowPlaying::refreshSoon()
{
    if (std::exchange(refreshing_, true)) return;
    scope_.post(loop_, [this] { refresh(); });
}

void NowPlaying::refresh()
{
    refreshing_ = false;
    if (cleared_ && !coordinator_.isSameAccount(cleared_->account)) cleared_.reset();
    askArtwork();
    PlayingItem item = read();
    const bool canUndo = canUndoClear();
    const bool isNew = item != item_ || canUndo != toldUndo_;
    // Until now it went on as the item before says.
    lastPosition_ = expectedPosition();
    lastPositionAt_ = loop_.now();
    item_ = std::move(item);
    toldUndo_ = canUndo;
    auto tell = scope_.callback([this] { changed(); });
    auto tellJump = scope_.callback([this] { jumped(); });
    followPosition();
    const bool jumps = std::exchange(jumps_, false);
    if (isNew) tell();
    if (jumps) tellJump();
}

void NowPlaying::askArtwork()
{
    const VideoRequest &request = players_.videoSession.request();
    if (!isVideoHere() || coordinator_.showsParty() || request.videoId == artworkVideo_) return;
    artworkVideo_ = request.videoId;
    videoArtwork_.clear();
    artworkAnswer_.restart();
    readVideoTitle(loop_, coordinator_.account().api, videoMedia(request.videoId, request.titleKind, request.titleId),
                   artworkAnswer_.callback([this](const VideoTitle &title) {
                       videoArtwork_ = title.artworkUrl;
                       refreshSoon();
                   }));
}

double NowPlaying::expectedPosition() const
{
    return lastPosition_ + std::chrono::duration<double>(loop_.now() - lastPositionAt_).count() * item_.pace();
}

void NowPlaying::followPosition()
{
    const double expected = expectedPosition();
    lastPosition_ = position();
    lastPositionAt_ = loop_.now();
    const SpokenItem *open = spoken_.item();
    const bool isOtherChapter = open != nullptr && open->chapterAt(lastPosition_).index != item_.chapterIndex;
    if (isOtherChapter) refreshSoon();
    const bool isJump = std::abs(lastPosition_ - expected) > kJumpSeconds;
    auto tell = scope_.callback([this] { positionChanged(); });
    if (isJump && isOtherChapter) jumps_ = true;
    else if (isJump) jumped();
    tell();
}

void NowPlaying::play()
{
    if (awaited() != nullptr && spoken_.tryAgain()) return;
    if (steersStart()) spoken_.playStart();
    else if (isVideoHere()) players_.video.resume();
    else if (spoken_.item() != nullptr) spoken_.play();
    else if (players_.radio.state() == RadioPlayer::State::Failed) togglePause();
    else players_.music.play();
}

void NowPlaying::pause()
{
    if (steersStart()) spoken_.pauseStart();
    else spoken_.pausePresent();
}

void NowPlaying::togglePause()
{
    if (awaited() != nullptr && spoken_.tryAgain()) return;
    if (steersStart()) return spoken_.isStartPaused() ? play() : pause();
    if (isVideoHere()) return players_.video.togglePause();
    if (spoken_.item() != nullptr) return spoken_.togglePause();
    // A station whose streams have all failed has nothing to resume.
    if (players_.radio.state() != RadioPlayer::State::Failed) return players_.music.togglePause();
    // The station was playable before, and a new failure shows in the radio's state.
    [[maybe_unused]] const auto started = players_.radio.play(players_.radio.station());
}

void NowPlaying::next()
{
    if (!item_.canSkip) return;
    if (spoken_.item() != nullptr) spoken_.nextChapter();
    else players_.music.next();
}

void NowPlaying::previous()
{
    // A book without chapters goes back to its beginning.
    if (spoken_.item() != nullptr) {
        if (item_.canSeek) spoken_.previousChapter();
    } else if (item_.canSkip) {
        players_.music.previous();
    }
}

void NowPlaying::seek(double seconds)
{
    if (!item_.canSeek || !std::isfinite(seconds)) return;
    const double target = std::clamp(seconds, 0.0, item_.duration);
    if (isVideoHere()) players_.video.seek(target);
    else if (spoken_.item() != nullptr) spoken_.seek(target);
    else players_.music.seek(target);
}

void NowPlaying::seekBy(double seconds)
{
    if (isVideoHere() || spoken_.item() == nullptr) seek(position() + seconds);
    else if (item_.canSeek) spoken_.skip(seconds);
}

void NowPlaying::setVolume(double volume)
{
    if (!isVideoHere()) players_.music.setVolume(volume);
    else if (!players_.music.deviceSetsVolume()) players_.video.setVolume(volume);
}

void NowPlaying::clearQueue()
{
    if (players_.queue.state().tracks.empty()) return;
    // The second of two clears finds the other device stopped already.
    if (cleared_ && cleared_->stage == ClearedQueue::Stage::Clearing) return players_.music.clearQueue();
    QueueSnapshot before = players_.music.snapshotQueue();
    if (isRemote()) {
        before.loaded = parts_.session.remoteKind() == "song";
        before.paused = !parts_.session.isPlaying();
        before.position = parts_.session.position();
    }
    cleared_ = {.before = std::move(before), .account = coordinator_.account()};
    players_.music.clearQueue();
}

void NowPlaying::followQueue(const QueueChange &change)
{
    if (!cleared_ || !change.tracks) return;
    const Json::Array &tracks = players_.queue.state().tracks;
    const bool isClearing = cleared_->stage == ClearedQueue::Stage::Clearing;
    if (tracks.empty()) {
        if (isClearing) cleared_->stage = ClearedQueue::Stage::Empty;
        return;
    }
    // While the other device has yet to empty its queue, the same tracks may be shown again.
    if (!isClearing || !std::ranges::equal(tracks, cleared_->before.queue.tracks, {}, publicIdOf, publicIdOf)) cleared_.reset();
}

void NowPlaying::followRefusal()
{
    if (!cleared_) return;
    if (cleared_->stage == ClearedQueue::Stage::Clearing) cleared_.reset();
    else cleared_->stage = ClearedQueue::Stage::Empty;
    refreshSoon();
}

bool NowPlaying::isMusicWaiting() const
{
    if (parts_.party.playsHere() || players_.music.radio() || awaited() != nullptr) return true;
    if (!isRemote() && players_.spoken.item()) return true;
    if (isRemote()) return !parts_.session.isStopped() && (parts_.session.remoteKind() == "video" || parts_.session.remoteKind() == "spoken");
    return isVideoHere();
}

bool NowPlaying::canUndoClear() const
{
    return cleared_ && cleared_->stage == ClearedQueue::Stage::Empty && coordinator_.isSameAccount(cleared_->account);
}

bool NowPlaying::undoClearQueue()
{
    if (!canUndoClear()) return false;
    // The queue that comes back ends the offer, so this keeps its own copy.
    const QueueSnapshot before = cleared_->before;
    cleared_->stage = ClearedQueue::Stage::Undoing;
    refreshSoon();
    players_.music.restoreQueue(before, !isMusicWaiting());
    return true;
}

} // namespace baander::client
