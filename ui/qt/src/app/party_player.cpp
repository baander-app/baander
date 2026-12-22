#include "app/party_player.h"

#include "core/playback_authority.h"
#include "core/playback_session_client.h"
#include "core/song_lookup.h"
#include "playback/music_engine.h"
#include "playback/video_playback_engine.h"
#include "playback/video_player_session.h"

#include <QPointer>
#include <QVariantMap>

#include <utility>

namespace baander::app {

using core::PlaybackAuthority;
using playback::MusicEngine;
using playback::PartyMediaKind;
using playback::PartyPlayerState;
using playback::VideoPlaybackEngine;
using playback::VideoPlayerSession;

EnginePartyPlayer::EnginePartyPlayer(MusicEngine *music, VideoPlaybackEngine *video, VideoPlayerSession *videoSession,
                                     PlaybackAuthority *authority, core::PlaybackSessionClient *session,
                                     core::SongLookup *songs, QObject *parent)
    : PartyPlayer(parent)
    , music_(music)
    , video_(video)
    , videoSession_(videoSession)
    , authority_(authority)
    , session_(session)
    , songs_(songs)
{
    connect(music_, &MusicEngine::playbackFinished, this, [this] {
        if (hasSong()) ended_ = true;
    });
    for (const auto signal : {&MusicEngine::stateChanged, &MusicEngine::playbackSettled, &MusicEngine::playbackFinished}) {
        connect(music_, signal, this, &EnginePartyPlayer::update);
    }
    for (const auto signal : {&VideoPlaybackEngine::stateChanged, &VideoPlaybackEngine::waitingChanged}) {
        connect(video_, signal, this, &EnginePartyPlayer::update);
    }
    connect(videoSession_, &VideoPlayerSession::stateChanged, this, &EnginePartyPlayer::update);
}

void EnginePartyPlayer::silence()
{
    if (session_->isRemote() && session_->isPlaying()) {
        authority_->offer({.action = core::PlaybackIntent::Action::Pause});
    }
    const PlaybackAuthority::Driver driver(authority_);
    if (music_->isRadioActive()) music_->stop();
    else music_->pause();
    emit videoDismissed();
}

void EnginePartyPlayer::load(const playback::PartyMedia &media, double position)
{
    const PlaybackAuthority::Driver driver(authority_);
    media_ = media;
    ++loads_;
    ready_ = ended_ = playWhenReady_ = false;
    if (hasSong()) loadSong(position);
    else loadVideo(position);
}

void EnginePartyPlayer::loadSong(double position)
{
    looksUp_ = true;
    // The party has moved on from the song before this one.
    music_->pause();
    songs_->resolve({media_.mediaId}, [self = QPointer(this), load = loads_, position](bool) {
        if (!self || load != self->loads_) return;
        self->looksUp_ = false;
        QVariantMap track = self->songs_->tracks({self->media_.mediaId}).first().toMap();
        // A party also plays songs that are in no library of the member; it names them itself.
        if (track.contains(QStringLiteral("unresolved")) || !track.value(QStringLiteral("available"), true).toBool()) {
            track = {
                {QStringLiteral("publicId"), self->media_.mediaId},
                {QStringLiteral("title"), self->media_.title},
                {QStringLiteral("artistName"), self->media_.subtitle},
                {QStringLiteral("subtitle"), self->media_.subtitle},
                {QStringLiteral("length"), self->media_.duration},
            };
        }
        self->music_->loadPartyTrack(self->media_.party, track, position);
    });
}

void EnginePartyPlayer::loadVideo(double position)
{
    playback::VideoPlaybackRequest request;
    request.videoId = media_.mediaId;
    request.title = media_.title;
    request.party = media_.party;
    request.startPosition = position;
    request.startPaused = true;
    videoSession_->open(request);
    // The video before this one settled when open() stopped it.
    ready_ = false;
}

void EnginePartyPlayer::play()
{
    const PlaybackAuthority::Driver driver(authority_);
    if (!ready_) playWhenReady_ = true;
    else if (hasSong()) music_->resume();
    else video_->resume();
}

void EnginePartyPlayer::pause()
{
    const PlaybackAuthority::Driver driver(authority_);
    playWhenReady_ = false;
    if (hasSong()) music_->pause();
    else video_->pause();
}

void EnginePartyPlayer::seek(double position)
{
    if (state().ended) {
        load(playback::PartyMedia(media_), position);
        return;
    }
    const PlaybackAuthority::Driver driver(authority_);
    if (hasSong()) music_->seek(position);
    else video_->seek(position);
}

void EnginePartyPlayer::setSpeed(double speed)
{
    if (hasSong()) music_->setSpeed(speed);
    else video_->setSpeed(speed);
}

void EnginePartyPlayer::setVolume(double volume)
{
    const PlaybackAuthority::Driver driver(authority_);
    if (hasSong()) music_->setVolume(volume);
    else video_->setVolume(volume);
}

void EnginePartyPlayer::release()
{
    const PlaybackAuthority::Driver driver(authority_);
    const bool video = hasVideo();
    media_ = {};
    ++loads_;
    looksUp_ = false;
    // Another device plays the listener's own session, so their track here is no longer the current one.
    music_->endParty(!session_->isRemote());
    if (video) emit videoDismissed();
}

PartyPlayerState EnginePartyPlayer::state() const
{
    using Load = PartyPlayerState::Load;
    PartyPlayerState result;
    const auto load = [this, &result](bool failed, bool loads) {
        if (failed) result.load = Load::Failed;
        else if (ready_) result.load = Load::Loaded;
        else if (loads) result.load = Load::Loading;
    };
    if (hasSong()) {
        load(!looksUp_ && music_->state() == QStringLiteral("error"), looksUp_ || music_->playsForParty());
        result.error = music_->errorMessage();
        result.refusal = music_->errorReason();
        result.ended = ended_;
        result.paused = music_->paused() || ended_;
        result.settling = music_->isSettling();
        result.buffering = music_->isBuffering();
        result.position = music_->playhead();
    } else if (hasVideo()) {
        const bool opens = videoSession_->state() == QStringLiteral("loading");
        load(!opens && (video_->state() == QStringLiteral("error") || videoSession_->state() == QStringLiteral("error")),
             opens || video_->state() != QStringLiteral("idle"));
        result.error = video_->errorMessage();
        result.refusal = video_->errorReason();
        result.ended = video_->state() == QStringLiteral("ended");
        result.paused = video_->paused() || result.ended;
        result.settling = video_->isSettling();
        result.buffering = video_->isBuffering();
        result.position = video_->playhead();
    }
    return result;
}

void EnginePartyPlayer::update()
{
    if (media_.party.isEmpty()) return;
    const auto settled = [](const auto *engine) {
        return !engine->isSettling() && (engine->state() == QStringLiteral("playing") || engine->state() == QStringLiteral("paused"));
    };
    if (!ready_ && !looksUp_
        && (hasSong() ? music_->playsForParty() && settled(music_)
                      : videoSession_->state() == QStringLiteral("ready") && settled(video_))) {
        ready_ = true;
        if (std::exchange(playWhenReady_, false)) play();
    }
    emit changed();
}

} // namespace baander::app
