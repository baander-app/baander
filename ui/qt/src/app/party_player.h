#pragma once

#include "playback/party_sync.h"

#include <QObject>
#include <QString>

namespace baander::core {
class PlaybackAuthority;
class PlaybackSessionClient;
class SongLookup;
}

namespace baander::playback {
class MusicEngine;
class VideoPlaybackEngine;
class VideoPlayerSession;
}

namespace baander::app {

/**
 * The desktop's engines as the player of a party. A jam's songs play in the music engine beside the
 * listener's queue, whose own track comes back paused afterwards. A watch party's video plays in the
 * video player, and the listener's music stands paused behind it.
 */
class EnginePartyPlayer : public playback::PartyPlayer
{
    Q_OBJECT

public:
    EnginePartyPlayer(playback::MusicEngine *music, playback::VideoPlaybackEngine *video,
                      playback::VideoPlayerSession *videoSession, core::PlaybackAuthority *authority,
                      core::PlaybackSessionClient *session, core::SongLookup *songs, QObject *parent = nullptr);

    /** The video player belongs to a party now. */
    bool hasVideo() const { return !media_.party.isEmpty() && media_.kind == playback::PartyMediaKind::Video; }
    QString title() const { return media_.title; }

    void silence() override;
    void load(const playback::PartyMedia &media, double position) override;
    void play() override;
    void pause() override;
    void seek(double position) override;
    void setSpeed(double speed) override;
    void setVolume(double volume) override;
    void release() override;
    playback::PartyPlayerState state() const override;

signals:
    /** What the video player shows has to go: the listener's own video, or the party's. */
    void videoDismissed();

private:
    void loadSong(double position);
    void loadVideo(double position);
    bool hasSong() const { return !media_.party.isEmpty() && media_.kind == playback::PartyMediaKind::Song; }
    /** The engines moved; the first load that settles makes the media ready. */
    void update();

    playback::MusicEngine *music_;
    playback::VideoPlaybackEngine *video_;
    playback::VideoPlayerSession *videoSession_;
    core::PlaybackAuthority *authority_;
    core::PlaybackSessionClient *session_;
    core::SongLookup *songs_;

    /** Without a party ID there is none to play for. */
    playback::PartyMedia media_;
    /** Counts the loads, so details that arrive for an earlier one start nothing. */
    quint64 loads_ = 0;
    bool looksUp_ = false;
    bool ready_ = false;
    bool ended_ = false;
    /** play() came while the media loaded, which a video cannot take before it is ready. */
    bool playWhenReady_ = false;
};

} // namespace baander::app
