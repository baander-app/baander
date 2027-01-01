#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/time.h"
#include "baander/client/playback/device_players.h"
#include "baander/client/playback/playback_coordinator.h"
#include "baander/client/playback/spoken_controls.h"

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** What plays, here or on the device that holds the account's playback. */
struct PlayingItem
{
    enum class Kind { None, Song, Station, Video, Spoken };

    Kind kind = Kind::None;
    /** Tells one item from the next; that of a song is the song's own. */
    std::string id;
    std::string title;
    /** The artist, the country and genres of a station, `Video`, or the authors of a book or the show of an episode. */
    std::string subtitle;
    std::string album;
    /** What is spoken is an episode, and otherwise a book. */
    bool episode = false;
    /** The chapter of a book or an episode that plays: its name, empty without chapters, and its place in the item. */
    std::string chapter;
    int chapterIndex = 0;
    double chapterStart = 0;
    double chapterLength = 0;
    /** A path at the server or the address of a station's logo; empty until it is known and without one. */
    std::string artworkUrl;
    /** Another device plays it. */
    bool remote = false;
    /** A live stream, which has neither a length nor a place to go to. */
    bool live = false;
    /** Also while it loads. */
    bool playing = false;
    /** It should play and waits for data, or play was pressed and asks first where the member was. */
    bool waiting = false;
    /** On this device: it was interrupted and is being connected again. */
    bool reconnecting = false;
    /** The server gets the file of an episode, or copies or converts it for this device, which can take minutes. */
    bool preparing = false;
    /** Why the music or the radio of this device stopped or an episode does not come, or which songs before it were skipped and why. */
    std::string message;
    /** Seconds; 0 when unknown. */
    double duration = 0;
    double volume = 1;
    /** How fast it plays; 1 for all but books and episodes. */
    double rate = 1;
    /** next() and previous() go to another song, or to another chapter of a book. */
    bool canSkip = false;
    bool canSeek = false;

    /** Seconds of the item in a second of time; 0 while it stands still, as before the server has prepared it. */
    double pace() const { return playing && !preparing ? rate : 0; }

    friend bool operator==(const PlayingItem &, const PlayingItem &) = default;
};

/** `song`, `station`, `video`, `spoken` for a book or an episode, or empty for nothing. */
std::string_view nameOf(PlayingItem::Kind kind);
/** Its members, with the name of the kind. */
Json toJson(const PlayingItem &item);

/**
 * The one description of what plays, for every part of a screen and for the system's media controls: first a
 * party that plays here and a radio station, which no other device can take over, then another device that
 * holds the account's playback, then the video player, and last the music, whose queue is there also while
 * nothing plays. An episode whose file the server gets stands before all but a party. The controls go to that same player,
 * which asks the PlaybackAuthority.
 */
class NowPlaying
{
public:
    /** `coordinator` is the one of these players and parts. All of them have to outlive this object. */
    NowPlaying(Loop &loop, const DevicePlayers &players, const PlaybackCoordinator::Parts &parts, PlaybackCoordinator &coordinator);

    const PlayingItem &item() const { return item_; }
    double position() const;
    /** What a listener can do with a book or an episode besides. */
    SpokenControls &spoken() { return spoken_; }

    /** The item as the system's media controls show it: of a book with chapters, the chapter that plays. */
    PlayingItem controlsItem() const;
    double controlsPosition() const;
    /** Goes to a place in the controlsItem(). */
    void seekControls(double seconds);

    /** These three are for the book or the episode that was chosen last, also while its start waits for the server. */
    void play();
    void pause();
    void togglePause();
    void next();
    void previous();
    void seek(double seconds);
    void seekBy(double seconds);
    void setVolume(double volume);

    /** Empties the music queue on the device that plays it, which ends its music. */
    void clearQueue();
    /**
     * clearQueue() has emptied the queue, and undoClearQueue() can put it back. That stays so until there is another
     * queue or another account.
     */
    bool canUndoClear() const;
    /** The queue goes on where it was, or only comes back while something else plays. False when there is none. */
    bool undoClearQueue();

    /** The item or canUndoClear(), once for all that one step of the players changed. */
    Signal<> changed;
    Signal<> positionChanged;
    /** The position is another one than playing on from the last one gives. */
    Signal<> jumped;

private:
    struct ClearedQueue
    {
        QueueSnapshot before;
        PlaybackAccount account;
        /** Another device carries out a wish, or refuses it, some time after it was asked. */
        enum class Stage { Clearing, Empty, Undoing } stage = Stage::Clearing;
    };

    /** The item is on the screen of this device's video player. */
    bool isVideoHere() const;
    bool isRemote() const;
    /** The episode that the player shows while the server gets its file; null without one. */
    const AwaitedEpisode *awaited() const;
    /** Play and a pause are for a start that waits for the server. */
    bool steersStart() const;
    PlayingItem read() const;
    PlayingItem readAwaited(const AwaitedEpisode &episode) const;
    /** The song or the station of this device, and how it goes. */
    void readMusic(PlayingItem &item) const;
    void readSong(PlayingItem &item) const;
    void readStation(PlayingItem &item) const;
    void readVideo(PlayingItem &item) const;
    void readSpoken(PlayingItem &item) const;
    void readRemote(PlayingItem &item) const;
    /** Something else plays than music, so a queue that comes back only waits. */
    bool isMusicWaiting() const;
    void followQueue(const QueueChange &change);
    void followRefusal();
    void refreshSoon();
    void refresh();
    /** Asks for the picture of a title that the player has begun. */
    void askArtwork();
    /** Where playing on from the last known position leads by now. */
    double expectedPosition() const;
    void followPosition();

    Loop &loop_;
    const DevicePlayers players_;
    const PlaybackCoordinator::Parts parts_;
    PlaybackCoordinator &coordinator_;
    SpokenControls spoken_;
    PlayingItem item_;
    bool refreshing_ = false;
    std::optional<ClearedQueue> cleared_;
    /** canUndoClear() as `changed` told it last. */
    bool toldUndo_ = false;
    /** The video whose picture was asked for, and the answer. */
    std::string artworkVideo_;
    std::string videoArtwork_;
    double lastPosition_ = 0;
    MonotonicTime lastPositionAt_;
    /** The position has jumped into another chapter, which is told once the item has that chapter. */
    bool jumps_ = false;
    Scope artworkAnswer_;
    Scope scope_;
};

} // namespace baander::client
