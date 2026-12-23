#include "baander/client/playback/device_party_player.h"

#include "baander/client/playback/session_client.h"

#include <utility>

namespace baander::client {

DevicePartyPlayer::DevicePartyPlayer(const DevicePlayers &players, const PlaybackSessionClient &session)
    : players_(players)
    , session_(session)
{
    scope_.connect(players_.music.changed, [this](const MusicChange &change) {
        if (change.finished && hasSong()) ended_ = true;
        if (change.state || change.settled || change.finished) update();
    });
    scope_.connect(players_.video.changed, [this](const VideoChange &change) {
        if (change.state || change.waiting) update();
    });
    scope_.connect(players_.videoSession.changed, [this](const VideoSessionChange &change) {
        if (change.state) update();
    });
}

void DevicePartyPlayer::silence()
{
    if (session_.isRemote() && session_.isPlaying()) {
        PlaybackIntent pause;
        pause.action = PlaybackIntent::Action::Pause;
        players_.authority.offer(pause);
    }
    const PlaybackAuthority::Driver driver(players_.authority);
    if (players_.music.radio()) players_.music.stop();
    else players_.music.pause();
    videoDismissed();
}

void DevicePartyPlayer::load(const PartyMedia &media, double position)
{
    const PlaybackAuthority::Driver driver(players_.authority);
    media_ = media;
    lookup_.restart();
    looksUp_ = ready_ = ended_ = playWhenReady_ = false;
    if (hasSong()) loadSong(position);
    else loadVideo(position);
}

void DevicePartyPlayer::loadSong(double position)
{
    looksUp_ = true;
    startsAt_ = position;
    // The party has moved on from the song before this one.
    players_.music.pause();
    players_.songs.resolve({media_.mediaId}, lookup_.callback([this](bool) {
        looksUp_ = false;
        Json track = players_.songs.tracks({media_.mediaId}).front();
        // A party also plays songs that are in no library of the member; it names them itself.
        if (track.contains("unresolved") || !track["available"].boolean(true)) {
            track = Json::object({{"publicId", media_.mediaId}, {"title", media_.title}, {"artistName", media_.subtitle},
                                  {"subtitle", media_.subtitle}, {"length", media_.duration}});
        }
        players_.music.loadPartyTrack(media_.party, std::move(track), startsAt_);
    }));
}

void DevicePartyPlayer::loadVideo(double position)
{
    VideoRequest request;
    request.videoId = media_.mediaId;
    request.title = media_.title;
    request.party = media_.party;
    request.startPosition = position;
    request.startPaused = true;
    players_.videoSession.open(std::move(request));
    // The video before this one settled when open() stopped it.
    ready_ = false;
}

void DevicePartyPlayer::play()
{
    const PlaybackAuthority::Driver driver(players_.authority);
    if (!ready_) playWhenReady_ = true;
    else if (hasSong()) players_.music.resume();
    else players_.video.resume();
}

void DevicePartyPlayer::pause()
{
    const PlaybackAuthority::Driver driver(players_.authority);
    playWhenReady_ = false;
    if (hasSong()) players_.music.pause();
    else players_.video.pause();
}

void DevicePartyPlayer::seek(double position)
{
    if (looksUp_) {
        // The music player still has the song before this one, which may be the listener's own.
        startsAt_ = position;
        return;
    }
    if (state().ended) return load(PartyMedia(media_), position);
    const PlaybackAuthority::Driver driver(players_.authority);
    if (hasSong()) players_.music.seek(position);
    else players_.video.seek(position);
}

void DevicePartyPlayer::setSpeed(double speed)
{
    if (hasSong()) players_.music.setSpeed(speed);
    else players_.video.setSpeed(speed);
}

void DevicePartyPlayer::setVolume(double volume)
{
    const PlaybackAuthority::Driver driver(players_.authority);
    if (hasSong()) players_.music.setVolume(volume);
    else players_.video.setVolume(volume);
}

void DevicePartyPlayer::release()
{
    const PlaybackAuthority::Driver driver(players_.authority);
    const bool video = hasVideo();
    media_ = {};
    lookup_.restart();
    looksUp_ = false;
    // Another device plays the listener's own session, so their track here is no longer the current one.
    players_.music.endParty(!session_.isRemote());
    if (video) videoDismissed();
}

PartyPlayerState DevicePartyPlayer::state() const
{
    using Load = PartyPlayerState::Load;
    PartyPlayerState result;
    const auto setLoad = [&](bool failed, bool loads) {
        if (failed) result.load = Load::Failed;
        else if (ready_) result.load = Load::Loaded;
        else if (loads) result.load = Load::Loading;
    };
    if (hasSong()) {
        const MusicPlayback &music = players_.music;
        setLoad(!looksUp_ && music.state() == MusicState::Error, looksUp_ || music.playsForParty());
        result.refusal = music.errorReason();
        result.error = music.errorMessage();
        result.ended = ended_;
        result.paused = music.isPaused() || ended_;
        result.settling = music.isSettling();
        result.buffering = music.isBuffering();
        result.position = music.playhead();
    } else if (hasVideo()) {
        const VideoPlayback &video = players_.video;
        const VideoSession &session = players_.videoSession;
        const bool opens = session.state() == VideoSession::State::Loading;
        const bool refused = session.state() == VideoSession::State::Failed;
        setLoad(!opens && (video.state() == VideoState::Error || refused), opens || video.state() != VideoState::Idle);
        result.refusal = video.errorReason();
        result.error = refused ? session.errorMessage() : video.errorMessage();
        result.ended = video.state() == VideoState::Ended;
        result.paused = video.isPaused() || result.ended;
        result.settling = video.isSettling();
        result.buffering = video.isBuffering();
        result.position = video.playhead();
    }
    return result;
}

bool DevicePartyPlayer::isSettled() const
{
    if (hasSong()) {
        const MusicState state = players_.music.state();
        return players_.music.playsForParty() && !players_.music.isSettling() && (state == MusicState::Playing || state == MusicState::Paused);
    }
    const VideoState state = players_.video.state();
    return players_.videoSession.state() == VideoSession::State::Ready && !players_.video.isSettling()
           && (state == VideoState::Playing || state == VideoState::Paused);
}

void DevicePartyPlayer::update()
{
    if (media_.party.empty()) return;
    if (!ready_ && !looksUp_ && isSettled()) {
        ready_ = true;
        if (std::exchange(playWhenReady_, false)) play();
    }
    changed();
}

} // namespace baander::client
