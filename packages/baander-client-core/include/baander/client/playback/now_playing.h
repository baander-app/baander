#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/time.h"
#include "baander/client/playback/device_players.h"
#include "baander/client/playback/playback_coordinator.h"

#include <string>
#include <string_view>

namespace baander::client {

/** What plays, here or on the device that holds the account's playback. */
struct PlayingItem
{
    enum class Kind { None, Song, Station, Video };

    Kind kind = Kind::None;
    /** Tells one item from the next; that of a song is the song's own. */
    std::string id;
    std::string title;
    /** The artist, the country and genres of a station, or `Video`. */
    std::string subtitle;
    std::string album;
    /** A path at the server or the address of a station's logo; empty until it is known and without one. */
    std::string artworkUrl;
    /** Another device plays it. */
    bool remote = false;
    /** A live stream, which has neither a length nor a place to go to. */
    bool live = false;
    /** Also while it loads. */
    bool playing = false;
    /** Seconds; 0 when unknown. */
    double duration = 0;
    double volume = 1;
    bool canSkip = false;
    bool canSeek = false;

    friend bool operator==(const PlayingItem &, const PlayingItem &) = default;
};

/** `song`, `station`, `video`, or empty for nothing. */
std::string_view nameOf(PlayingItem::Kind kind);
/** Its members, with the name of the kind. */
Json toJson(const PlayingItem &item);

/**
 * The one description of what plays, for every part of a screen and for the system's media controls: first a
 * party that plays here and a radio station, which no other device can take over, then another device that
 * holds the account's playback, then the video player, and last the music, whose queue is there also while
 * nothing plays. The controls go to that same player, which asks the PlaybackAuthority.
 */
class NowPlaying
{
public:
    /** `coordinator` is the one of these players and parts. All of them have to outlive this object. */
    NowPlaying(Loop &loop, const DevicePlayers &players, const PlaybackCoordinator::Parts &parts, PlaybackCoordinator &coordinator);

    const PlayingItem &item() const { return item_; }
    double position() const;

    void play();
    void pause();
    void togglePause();
    void next();
    void previous();
    void seek(double seconds);
    void setVolume(double volume);

    /** The item, once for all that one step of the players changed. */
    Signal<> changed;
    Signal<> positionChanged;
    /** The position is another one than playing on from the last one gives. */
    Signal<> jumped;

private:
    /** The item is on the screen of this device's video player. */
    bool isVideoHere() const;
    bool isRemote() const;
    PlayingItem read() const;
    void readSong(PlayingItem &item) const;
    void readStation(PlayingItem &item) const;
    void readVideo(PlayingItem &item) const;
    void readRemote(PlayingItem &item) const;
    void refreshSoon();
    void refresh();
    /** Asks for the picture of a title that the player has begun. */
    void askArtwork();
    void followPosition();

    Loop &loop_;
    const DevicePlayers players_;
    const PlaybackCoordinator::Parts parts_;
    PlaybackCoordinator &coordinator_;
    PlayingItem item_;
    bool refreshing_ = false;
    /** The video whose picture was asked for, and the answer. */
    std::string artworkVideo_;
    std::string videoArtwork_;
    double lastPosition_ = 0;
    MonotonicTime lastPositionAt_;
    Scope artworkAnswer_;
    Scope scope_;
};

} // namespace baander::client
