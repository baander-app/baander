#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/party/party_player.h"
#include "baander/client/playback/device_players.h"

#include <string>

namespace baander::client {

class PlaybackSessionClient;

/**
 * The players of this device as the player of a party. A jam's songs play beside the listener's queue,
 * whose own track comes back paused afterwards. A watch party's video plays in the video player, and the
 * listener's music stands paused behind it.
 */
class DevicePartyPlayer final : public PartyPlayer
{
public:
    DevicePartyPlayer(const DevicePlayers &players, const PlaybackSessionClient &session);

    /** The video player belongs to a party now. */
    bool hasVideo() const { return !media_.party.empty() && media_.kind == PartyMediaKind::Video; }
    const std::string &title() const { return media_.title; }

    void silence() override;
    void load(const PartyMedia &media, double position) override;
    void play() override;
    void pause() override;
    void seek(double position) override;
    void setSpeed(double speed) override;
    void setVolume(double volume) override;
    void release() override;
    PartyPlayerState state() const override;

    /** What the video player shows has to go: the listener's own video, or the party's. */
    Signal<> videoDismissed;

private:
    void loadSong(double position);
    void loadVideo(double position);
    bool hasSong() const { return !media_.party.empty() && media_.kind == PartyMediaKind::Song; }
    bool isSettled() const;
    /** The players moved; the first load that settles makes the media ready. */
    void update();

    const DevicePlayers players_;
    const PlaybackSessionClient &session_;

    /** Without a party ID there is none to play for. */
    PartyMedia media_;
    bool looksUp_ = false;
    /** Where the song that is looked up starts. */
    double startsAt_ = 0;
    bool ready_ = false;
    bool ended_ = false;
    /** play() came while the media loaded, which a video cannot take before it is ready. */
    bool playWhenReady_ = false;
    /** The song that is looked up. */
    Scope lookup_;
    Scope scope_;
};

} // namespace baander::client
