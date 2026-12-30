#include "baander/client/playback/playback_coordinator.h"

#include <utility>

namespace baander::client {

void sendProgress(const PlaybackAccount &account, const ProgressReport &report, std::function<void(bool taken)> done)
{
    if (account.reports == nullptr) return sendProgress(account.api, report, std::move(done));
    account.reports->add({.path = progressPath(report.videoId), .body = report.body});
    done(true);
}

PlaybackCoordinator::PlaybackCoordinator(Loop &loop, const DevicePlayers &players, const Parts &parts, DiscMenus discMenus)
    : loop_(loop)
    , players_(players)
    , parts_(parts)
    , discMenus_(std::move(discMenus))
{
    followPlayers();
    followSession();
    followParty();
}

void PlaybackCoordinator::endUpdate()
{
    if (--updates_ > 0 || told_ == shown_) return;
    told_ = shown_;
    changed();
}

// What the players tell

void PlaybackCoordinator::followPlayers()
{
    scope_.connect(parts_.commands.musicStarted, [this] {
        const Update update(*this);
        closeDisc();
        shown_.open = false;
    });
    scope_.connect(parts_.commands.videoStarted, [this](const std::string &title) {
        const Update update(*this);
        closeDisc();
        shown_ = {.open = true, .title = title, .error = {}};
    });
    scope_.connect(parts_.commands.stopped, [this] {
        const Update update(*this);
        shown_.open = false;
        shown_.error.clear();
    });

    scope_.connect(players_.queue.changed, [this](const QueueChange &change) {
        if (!change.tracks) return;
        players_.songs.remember(players_.queue.state().tracks);
        parts_.session.localQueueChanged();
    });
    scope_.connect(players_.music.changed, [this](const MusicChange &change) {
        const MusicState state = players_.music.state();
        const bool plays = state == MusicState::Loading || state == MusicState::Playing;
        auto tell = scope_.callback([this, change] {
            if (change.state || change.track) parts_.session.localPlaybackChanged();
            if (change.position) parts_.session.localPositionChanged();
        });
        // Music that starts ends the video, as a video ends the music. A party's song has ended it before.
        if (change.state && plays && shown_.open && !showsParty()) closeVideo();
        tell();
    });
    // The music tells of its state, and this of another item and another rate.
    scope_.connect(players_.spoken.changed, [this] { parts_.session.localPlaybackChanged(); });
    scope_.connect(players_.video.changed, [this](const VideoChange &change) {
        auto tell = scope_.callback([this, change] {
            if (change.state || change.timing) parts_.session.localPlaybackChanged();
            if (change.position) parts_.session.localPositionChanged();
        });
        {
            const Update update(*this);
            const VideoState state = players_.video.state();
            if (change.failed || (change.state && state == VideoState::Error)) shown_.error = players_.video.errorMessage();
            else if (change.state && state != VideoState::Idle && state != VideoState::Ended) shown_.error.clear();
        }
        tell();
    });
    scope_.connect(players_.videoSession.changed, [this](const VideoSessionChange &change) {
        auto tell = scope_.callback([this, change] {
            if (change.state || change.tracks) parts_.session.localPlaybackChanged();
        });
        {
            const Update update(*this);
            if (players_.videoSession.state() == VideoSession::State::Failed) shown_.error = players_.videoSession.errorMessage();
            if (change.nextEpisode) shown_.title = change.nextEpisode->title;
        }
        tell();
    });
}

void PlaybackCoordinator::followSession()
{
    PlaybackSessionClient &session = parts_.session;
    scope_.connect(session.mirrorRequested, [this](const Json::Array &tracks, int index, bool playing) {
        players_.music.mirrorQueue(tracks, index, playing);
    });
    scope_.connect(session.mirrorEnded, [this](bool keepShown) { players_.music.endMirror(keepShown); });
    scope_.connect(session.releaseRequested, [this] { parts_.commands.stop([](const PlaybackOutcome &) {}); });
    scope_.connect(session.playRequested, [this](const PlaybackIntent &intent) { play(intent); });
}

void PlaybackCoordinator::followParty()
{
    scope_.connect(parts_.party.changed, [this] { showParty(); });
    scope_.connect(parts_.partyPlayer.changed, [this] { showParty(); });
    scope_.connect(parts_.partyPlayer.videoDismissed, [this] { closeVideo(); });
    scope_.connect(parts_.party.pendingStartChanged, [this] {
        if (parts_.party.pendingStart()) players_.music.dropStart();
    });
    // Another device may still have the account's session.
    scope_.connect(parts_.party.playRequested, [this](const PlaybackIntent &intent) {
        if (!players_.authority.offer(intent)) play(intent);
    });
}

// Closing the player steps out of a watch party, so while this device follows one it is open.
void PlaybackCoordinator::showParty()
{
    if (parts_.party.mode() != PartyMode::Following || !showsParty()) return;
    const Update update(*this);
    shown_.title = parts_.partyPlayer.title();
    shown_.open = true;
}

// The account

bool PlaybackCoordinator::isSameAccount(const PlaybackAccount &account) const
{
    if (account_.local != account.local) return false;
    const bool named = !account_.name.empty() && !account.name.empty();
    // Without either there is nobody to compare.
    return named ? account_.name == account.name : account_.api != nullptr && account_.api == account.api;
}

void PlaybackCoordinator::setAccount(PlaybackAccount account)
{
    if (account_ == account) return;
    const Update update(*this);
    const bool same = isSameAccount(account);
    if (same && account.local) {
        // The account keeps its own queue, so the session gives back the one it showed first.
        leaveAccount();
    } else if (!same) {
        leaveAccount();
        // Keeps the queue that the reset clears.
        players_.music.setAccount({});
        reset();
    }
    account_ = std::move(account);
    bind();
}

void PlaybackCoordinator::leaveAccount(std::function<void()> done)
{
    parts_.parties.detach();
    parts_.session.leave(std::move(done));
}

void PlaybackCoordinator::bind()
{
    ApiClient *api = account_.api;
    parts_.commands.setLocalPlayback(account_.local);
    parts_.commands.setApiClient(api);
    players_.songs.setApiClient(api);
    players_.music.setLocalPlayback(account_.local);
    players_.music.setApiClient(api);
    players_.music.setReports(account_.reports);
    players_.radio.setApiClient(api);
    players_.spoken.setApiClient(api);
    players_.spoken.setReports(account_.reports);
    players_.video.setApiClient(api);
    players_.videoSession.setApiClient(api);
    if (!account_.local) return;
    players_.music.setAccount(account_.name);
    if (api == nullptr || account_.socket == nullptr) return;
    if (!account_.name.empty()) parts_.session.attach(*api, account_.name, *account_.socket);
    if (!account_.user.empty()) parts_.parties.attach(*api, account_.user, *account_.socket);
}

void PlaybackCoordinator::forgetClient()
{
    const Update update(*this);
    account_.api = nullptr;
    account_.socket = nullptr;
    account_.reports = nullptr;
    parts_.session.detach();
    parts_.parties.detach();
    bind();
}

void PlaybackCoordinator::handleSessionEnded()
{
    auto endParty = scope_.callback([this] { parts_.parties.handleSessionEnded(); });
    parts_.session.handleSessionEnded();
    endParty();
}

void PlaybackCoordinator::reset()
{
    parts_.commands.stop([](const PlaybackOutcome &) {});
    players_.music.stop();
    players_.videoSession.close();
    // What is left was watched by the account before.
    players_.progress.discardPending();
    players_.spoken.discardPending();
    players_.queue.clear();
    closeDisc();
    shown_ = {};
}

void PlaybackCoordinator::shutDown(std::function<void()> done)
{
    const Update update(*this);
    // The session's report carries the position the players are at.
    leaveAccount(std::move(done));
    players_.music.stop();
    players_.videoSession.close();
    closeDisc();
}

// What the listener starts

bool PlaybackCoordinator::isTaken(const VideoRequest &request, std::function<void()> start) const
{
    if (!account_.local) return false;
    PlaybackIntent intent;
    intent.action = PlaybackIntent::Action::Load;
    intent.media = videoMedia(request.videoId, request.titleKind, request.titleId);
    intent.value = request.startPosition;
    intent.title = request.title;
    intent.start = std::move(start);
    players_.authority.steer();
    return players_.authority.offer(intent);
}

void PlaybackCoordinator::playVideo(const VideoRequest &request)
{
    if (request.videoId.empty()) return;
    // What a disc plays and a downloaded file exist only on this device.
    std::function<void()> start;
    if (request.discTitle || !request.localFile.empty()) start = scope_.callback([this, request] { playVideo(request); });
    if (isTaken(request, std::move(start))) return;
    const Update update(*this);
    show(request.title);
    closeDisc();
    players_.videoSession.open(request);
}

void PlaybackCoordinator::openDiscMenu(const VideoRequest &film, std::map<std::string, std::string> extras, const std::string &discVideoId)
{
    if (film.videoId.empty() || isTaken(film, scope_.callback([this, film, extras, discVideoId] { openDiscMenu(film, extras, discVideoId); }))) return;
    const Update update(*this);
    show(film.title);
    players_.videoSession.close();
    disc_ = Disc{.film = film, .extras = std::move(extras)};
    discMenus_.open(discVideoId.empty() ? film.videoId : discVideoId, loop_.uuid());
}

void PlaybackCoordinator::show(const std::string &title)
{
    players_.music.stop();
    shown_ = {.open = true, .title = title, .error = {}};
}

void PlaybackCoordinator::playDiscTitle(const VideoRequest &title)
{
    const Update update(*this);
    VideoRequest request = disc_ ? disc_->film : VideoRequest();
    request.videoId = title.videoId;
    request.discTitle = true;
    request.discTracks = title.discTracks;
    request.requestId = title.requestId;
    request.startPosition = title.startPosition;
    request.startPaused = title.startPaused;
    if (!title.subtitle.key.empty()) request.subtitle.key = title.subtitle.key;
    if (title.frameRate > 0) request.frameRate = title.frameRate;
    if (disc_) {
        if (const auto extra = disc_->extras.find(title.videoId); extra != disc_->extras.end()) {
            request.titleKind = "extra";
            request.titleId = extra->second;
        }
    }
    if (request.titleId.empty()) request.titleId = request.videoId;
    if (request.title.empty()) request.title = request.titleId;
    shown_ = {.open = true, .title = request.title, .error = {}};
    if (!players_.videoSession.jumpWithinDiscTitle(request)) players_.videoSession.open(std::move(request));
}

void PlaybackCoordinator::playDiscFilm()
{
    if (!disc_) return;
    const Update update(*this);
    const VideoRequest film = disc_->film;
    closeDisc();
    shown_.title = film.title;
    shown_.error.clear();
    players_.videoSession.open(film);
}

void PlaybackCoordinator::play(const PlaybackIntent &intent)
{
    using Action = PlaybackIntent::Action;
    if (intent.start) return intent.start();
    const std::string kind = intent.media["kind"].string();
    if (intent.action == Action::Next) return players_.music.next();
    if (intent.action == Action::Previous) return players_.music.previous();
    if (intent.action != Action::Load) {
        if (kind == "video") players_.video.resume();
        else players_.music.play();
        return;
    }
    if (kind == "song") {
        players_.music.startQueue(intent.tracks, intent.index, intent.value, intent.paused);
        return;
    }
    if (kind == "spoken") return players_.spoken.start(intent.media["publicId"].string(), intent.value, intent.rate.value_or(1), intent.paused);
    const Json &viewing = intent.media["viewing"];
    playVideo(videoOf(intent.media["publicId"].string(), viewing["titleKind"].string(), viewing["titleId"].string(), intent.title, intent.value));
}

// The video player

void PlaybackCoordinator::leaveVideo()
{
    if (!shown_.open) return;
    const Update update(*this);
    if (!showsParty()) return closeVideo();
    parts_.party.stepOut();
    shown_.open = false;
}

void PlaybackCoordinator::closeVideo()
{
    const Update update(*this);
    // Closing the player is about this device, whoever has playback.
    const PlaybackAuthority::Driver driver(players_.authority);
    // The pause reports where the title was left.
    players_.video.pause();
    players_.videoSession.close();
    closeDisc();
    shown_.open = false;
    shown_.error.clear();
}

void PlaybackCoordinator::closeDisc()
{
    disc_.reset();
    discMenus_.close();
}

void PlaybackCoordinator::retryVideo()
{
    const Update update(*this);
    shown_.error.clear();
    if (showsParty()) parts_.party.retry();
    else players_.videoSession.retry();
}

} // namespace baander::client
