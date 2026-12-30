#include "baander/client/members/household_playback.h"

#include "baander/client/playback/playback_commands.h"

#include <utility>

namespace baander::client {

namespace {

bool isInUse(MusicState state)
{
    return state != MusicState::Idle && state != MusicState::Error;
}

bool isInUse(VideoState state)
{
    return state != VideoState::Idle && state != VideoState::Error && state != VideoState::Ended;
}

} // namespace

HouseholdPlayback::HouseholdPlayback(const Parts &parts)
    : parts_(parts)
    , player_(parts.commands, [this] { return on_; })
{
    parts_.players.videoSession.setWatchTogether(&parts_.reporter);
    parts_.sends.setPlaying([this] { return playing(); });
    for (const auto &session : parts_.sessions.all()) session->setPlayer(&player_);
    scope_.connect(parts_.sessions.started, [this](const std::string &memberId) { givePlayer(memberId); });
    scope_.connect(parts_.sessions.ended, [this](const std::string &memberId) {
        if (memberId == parts_.active.id()) followMember();
    });
    scope_.connect(parts_.active.changed, [this] {
        auto step = scope_.callback([](const auto &work) { work(); });
        // A send of a member makes them the starter only after this.
        scope_.post(parts_.loop, [this] {
            if (parts_.group.isActive() && parts_.group.starter() != parts_.active.id()) parts_.group.end();
        });
        page_ = {};
        step([this] { parts_.access.clear(); });
        step([this] { followMember(); });
    });

    scope_.connect(parts_.sends.resumed, [this](const InterruptedPlayback &earlier) { goOn(earlier.playing); });
    scope_.connect(parts_.players.music.changed, [this](const MusicChange &change) {
        if (change.state) followPlayers();
    });
    scope_.connect(parts_.players.video.changed, [this](const VideoChange &change) {
        if (change.state) followPlayers();
    });
    scope_.connect(parts_.players.videoSession.changed, [this](const VideoSessionChange &) { followPlayers(); });
    scope_.connect(parts_.coordinator.changed, [this] { followPlayers(); });
    followMember();
}

HouseholdPlayback::~HouseholdPlayback()
{
    for (const auto &session : parts_.sessions.all()) session->setPlayer(nullptr);
    parts_.players.videoSession.setWatchTogether(nullptr);
    parts_.sends.setPlaying(nullptr);
}

void HouseholdPlayback::givePlayer(const std::string &memberId)
{
    const auto session = parts_.sessions.find(memberId);
    if (!session) return;
    session->setPlayer(&player_);
    if (memberId == parts_.active.id()) followMember();
}

void HouseholdPlayback::followMember()
{
    // The coordinator uses the client of the earlier session until it has the next one.
    const auto earlier = std::exchange(session_, on_ ? parts_.sessions.find(parts_.active.id()) : nullptr);
    if (!on_) return;
    parts_.coordinator.setAccount({
        .api = session_ ? &session_->api() : nullptr,
        .socket = nullptr,
        .name = parts_.active.id(),
        .user = {},
        .local = false,
        .reports = session_ ? &session_->reports() : nullptr,
    });
}

void HouseholdPlayback::setOn(bool on)
{
    if (std::exchange(on_, on) == on) return;
    parts_.players.videoSession.setWatchTogether(on ? &parts_.reporter : nullptr);
    page_ = {};
    auto step = scope_.callback([](const auto &work) { work(); });
    step([this] { followReceiving(); });
    step([this] { parts_.access.clear(); });
    if (on) step([this] { followMember(); });
    step([this] { followPlayers(); });
}

void HouseholdPlayback::setShowsPicture(bool shows)
{
    showsPicture_ = shows;
    followReceiving();
}

void HouseholdPlayback::followReceiving()
{
    parts_.sends.setReceiving(on_ && showsPicture_);
}

// What plays

void HouseholdPlayback::followPlayers()
{
    const VideoSession &session = parts_.players.videoSession;
    const VideoPlayback &video = parts_.players.video;
    const bool isVideoOpen = on_ && parts_.coordinator.isVideoOpen();
    const bool hasTitle = !video.isPresentation()
                          && (video.state() != VideoState::Idle || session.state() == VideoSession::State::Loading
                              || session.state() == VideoSession::State::Failed);
    const std::optional<Page> earlier = title_;
    if (!isVideoOpen) title_.reset();
    else if (hasTitle) title_ = Page{.titleKind = session.request().titleKind, .titleId = session.request().titleId};

    auto step = scope_.callback([](const auto &work) { work(); });
    if (title_ != earlier) {
        step([this] {
            if (title_) parts_.access.playing(title_->titleKind, title_->titleId);
            else parts_.access.look(page_.titleKind, page_.titleId);
        });
    }
    const MusicState music = parts_.players.music.state();
    const bool isPlaying = isInUse(music) || isInUse(video.state());
    const bool isMusicOpen = on_ && !parts_.showsPagesBesideMusic && music != MusicState::Idle;
    step([this, isPlaying] { parts_.group.setPlaying(isPlaying); });
    step([this, isOpen = isVideoOpen || isMusicOpen] { parts_.sends.setPlayerOpen(isOpen); });
}

std::optional<PlayingMedia> HouseholdPlayback::playing() const
{
    const DevicePlayers &players = parts_.players;
    const VideoRequest &title = players.videoSession.request();
    const bool opens = players.videoSession.state() == VideoSession::State::Loading;
    if (opens || (isInUse(players.video.state()) && !players.video.isPresentation())) {
        return PlayingMedia{.media = videoMedia(title.videoId, title.titleKind, title.titleId),
                            .position = opens ? title.startPosition : players.video.position(),
                            .video = title};
    }
    if (!isInUse(players.music.state()) || players.music.radio()) return std::nullopt;
    if (const auto &open = players.spoken.item()) {
        return PlayingMedia{.media = spokenMedia(open->publicId), .position = players.spoken.position(), .rate = players.spoken.rate()};
    }
    const std::string song = players.music.currentTrack()["publicId"].string();
    if (song.empty()) return std::nullopt;
    return PlayingMedia{.media = Json::object({{"kind", "song"}, {"publicId", song}}),
                        .position = players.music.position(),
                        .queue = players.queue.state()};
}

void HouseholdPlayback::goOn(const PlayingMedia &earlier)
{
    if (!on_) return;
    if (earlier.media["kind"].string() == "spoken") {
        parts_.players.spoken.start(earlier.media["publicId"].string(), earlier.position, earlier.rate, false);
        return;
    }
    if (!earlier.video) {
        const QueueState &queue = earlier.queue;
        // The player keeps the name of a queue that is there already.
        parts_.players.queue.restore(queue.sourceId, queue.sourceTitle, queue.tracks, queue.currentIndex);
        parts_.players.music.startQueue(queue.tracks, queue.currentIndex, earlier.position, false);
        return;
    }
    VideoRequest request = *earlier.video;
    request.requestId.clear();
    request.startPosition = earlier.position;
    request.startPaused = false;
    playVideo(request);
}

// What a member starts and leaves

void HouseholdPlayback::beforeStart(const VideoRequest &title, std::function<void()> start)
{
    if (!on_) return start();
    parts_.access.beforeStart(title.titleKind, title.titleId, std::move(start));
}

void HouseholdPlayback::playVideo(const VideoRequest &request)
{
    beforeStart(request, scope_.callback([this, request] { parts_.coordinator.playVideo(request); }));
}

void HouseholdPlayback::look(std::string_view titleKind, std::string_view titleId)
{
    if (!on_) return;
    page_ = {.titleKind = std::string(titleKind), .titleId = std::string(titleId)};
    if (!title_) parts_.access.look(titleKind, titleId);
}

void HouseholdPlayback::beginGroup(MemberDone done)
{
    parts_.active.switchTo(parts_.group.starter(), scope_.callback([this, done = std::move(done)](const std::optional<Failure> &failure) {
        auto tell = [done, failure] {
            if (done) done(failure);
        };
        if (failure && parts_.group.starter() != parts_.active.id()) parts_.group.end();
        tell();
    }));
}

bool HouseholdPlayback::leavePlayer()
{
    // What plays for another account was never sent to a member.
    if (on_ && !parts_.sends.leavePlayer()) return false;
    parts_.coordinator.leaveVideo();
    return true;
}

bool HouseholdPlayback::enterPin(std::string_view pin)
{
    auto leave = scope_.callback([this] { parts_.coordinator.leaveVideo(); });
    if (!parts_.sends.enterPin(pin)) return false;
    leave();
    return true;
}

void HouseholdPlayback::memberPicked(std::string_view memberId)
{
    const bool wasDue = parts_.sends.duePin().has_value();
    auto leave = scope_.callback([this] {
        if (!parts_.sends.duePin()) parts_.coordinator.leaveVideo();
    });
    parts_.sends.memberPicked(memberId);
    if (wasDue) leave();
}

// The end of the app

void HouseholdPlayback::suspend(std::function<void()> done)
{
    auto step = scope_.callback([](const auto &work) { work(); });
    step([this] { parts_.sends.setReceiving(false); });
    // What the pause reports goes out over the member's connection, which ends next.
    step([this] {
        const PlaybackAuthority::Driver driver(parts_.players.authority);
        if (on_) parts_.players.video.pause();
    });
    step([this, &done] { parts_.sessions.shutDown(std::move(done)); });
}

void HouseholdPlayback::resume()
{
    followReceiving();
    parts_.sessions.start();
}

} // namespace baander::client
